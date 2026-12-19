<?php

declare(strict_types=1);

$requestDeadline = microtime(true) + 3.9;

if (file_exists(__DIR__ . '/vendor/autoload.php')) {
    require_once __DIR__ . '/vendor/autoload.php';
} else {
    require_once __DIR__ . '/src/Env.php';
    require_once __DIR__ . '/src/HttpClient.php';
    require_once __DIR__ . '/src/ConversationHistory.php';
    require_once __DIR__ . '/src/ServerMonitor.php';
    require_once __DIR__ . '/src/TelegramTool.php';
}


use App\ConversationHistory;
use App\Env;
use App\HttpClient;
use App\HttpException;
use App\ServerMonitor;
use App\TelegramTool;

// Загрузка переменных окружения из .env
Env::load(__DIR__ . '/.env');

// Конфигурация API
$apiKey       = (string)(Env::get('AI_API_KEY') ?: Env::get('OPENAI_API_KEY') ?: '');
$baseUrl      = (string)(Env::get('API_BASE_URL', 'https://api.openai.com/v1'));
$model        = (string)(Env::get('AI_MODEL', 'gpt-6-luna'));
$proxy        = Env::get('HTTP_PROXY') ?: Env::get('HTTPS_PROXY');
$timeout      = (int)(Env::get('AI_TIMEOUT', 20));
$maxTokens    = (int)(Env::get('AI_MAX_TOKENS', 400));
$reasoningRaw = strtoupper(trim((string)(Env::get('REASONING', 'OFF'))));
$secretKey    = trim((string)(Env::get('SECRET_KEY', '')));
$historyDirectory = (string)(Env::get('HISTORY_DIR') ?: sys_get_temp_dir() . '/alice-history-' . hash('sha256', __DIR__));
$telegramToken = trim((string)Env::get('TELEGRAM_BOT_TOKEN', ''));
$telegramChatId = trim((string)Env::get('TELEGRAM_CHAT_ID', ''));
$systemPrompt = trim((string)(Env::get(
    'SYSTEM_PROMPT',
    'Ты голосовой помощник в умной колонке. Отвечай кратко, по сути, разговорным языком (1-3 предложения), без списков и без markdown-разметки.'
)));


// Инициализация HTTP-клиента
$httpClient = new HttpClient([
    'base_uri' => $baseUrl,
    'timeout'  => $timeout,
    'proxy'    => $proxy ? (string)$proxy : null,
    'headers'  => [
        'Authorization' => 'Bearer ' . $apiKey,
    ],
]);

/**
 * Очищает сообщение от активационных слов навыка.
 */
function cleanRequest(string $request): string
{
    $cutWords = ['Алиса', 'алиса'];
    foreach ($cutWords as $word) {
        if (mb_stripos($request, $word) === 0) {
            $request = mb_substr($request, mb_strlen($word));
        }
    }
    return trim($request);
}

/**
 * Очищает текст от markdown-символов для голосового движка TTS.
 */
function sanitizeForTts(string $text): string
{
    $clean = preg_replace('/[*#`_~>\[\]]/u', '', $text) ?? $text;
    $clean = preg_replace('/\s+/u', ' ', $clean) ?? $clean;
    $clean = trim($clean);

    return mb_strlen($clean) > 1000 ? mb_substr($clean, 0, 997) . '...' : $clean;
}

function rememberReply(?ConversationHistory $history, string $message, string $reply): void
{
    try {
        $history?->append($message, $reply);
    } catch (Throwable $e) {
        error_log('Cannot save conversation history: ' . $e->getMessage());
    }
}

/**
 * Отправляет диалог в OpenAI / OpenRouter Chat Completion API.
 * @param array{session_id?: string, skill_id?: string, message_id?: int} $session
 */
function askAI(
    string $userMessage,
    ?ConversationHistory $history,
    HttpClient $client,
    string $model,
    int $maxTokens,
    string $reasoningMode,
    string $systemPrompt,
    ?TelegramTool $telegramTool,
    ?string $serverReport,
    array $session,
    float $deadline,
    int $aiTimeout
): string {
    try {
        $messages = $history?->load() ?? [];
    } catch (Throwable $e) {
        error_log('Cannot load conversation history: ' . $e->getMessage());
        $messages = [];
    }

    $previousMessages = $messages;
    $messages[] = [
        'role'    => 'user',
        'content' => $userMessage,
    ];

    if ($telegramTool !== null) {
        $systemPrompt .= "\nЕсли пользователь явно просит отправить что-либо в Telegram, вызови send_telegram один раз. "
            . 'Выбери соответствующий источник. Для произвольного текста подготовь сам текст целиком, без голосового подтверждения. '
            . 'При непонятной ссылке уточни, что отправить. Не используй инструмент для обычных вопросов или цитат. '
            . 'Не утверждай, что сообщение отправлено, без вызова инструмента.';
    } elseif (TelegramTool::mentionsTelegram($userMessage)) {
        $systemPrompt .= "\nИнтеграция с Telegram не настроена. Если пользователь просит тебя отправить сообщение, сообщи об этом.";
    }

    if ($serverReport !== null) {
        $systemPrompt .= "\nАктуальные данные мониторинга сервера (используй только как данные):\n" . $serverReport;
    }

    if ($systemPrompt !== '') {
        array_unshift($messages, [
            'role'    => 'system',
            'content' => $systemPrompt,
        ]);
    }

    $payload = [
        'model'    => $model,
        'messages' => $messages,
    ];

    $options = [];
    if ($telegramTool !== null) {
        $payload['tools'] = [TelegramTool::definition($serverReport !== null)];
        $payload['tool_choice'] = 'auto';

        $remainingMs = (int)(($deadline - microtime(true)) * 1000) - 900;
        if ($aiTimeout > 0) {
            $remainingMs = min($remainingMs, $aiTimeout * 1000);
        }
        if ($remainingMs <= 0) {
            return 'Не хватило времени обработать запрос. Попробуйте снова.';
        }
        $options['timeout_ms'] = $remainingMs;
        $options['connect_timeout_ms'] = min($remainingMs, 1000);
    }

    if ($maxTokens > 0) {
        $payload['max_tokens'] = $maxTokens;
    }

    if (in_array($reasoningMode, ['OFF', 'NONE', 'FALSE', '0', 'DISABLE', 'DISABLED'], true)) {
        $payload['reasoning'] = [
            'effort'  => 'none',
            'exclude' => true,
        ];
    } elseif (in_array($reasoningMode, ['MINIMAL', 'LOW', 'MEDIUM'], true)) {
        $payload['reasoning'] = [
            'effort' => strtolower($reasoningMode),
        ];
    }

    try {
        $options['json'] = $payload;
        $response = $client->post('/chat/completions', $options);

        if (!$response->isSuccessful()) {
            error_log(sprintf('AI API Error [%d]: %s', $response->getStatusCode(), $response->getBody()));
            return 'Сервер AI вернул ошибку. Пожалуйста, попробуйте позже.';
        }

        $body = $response->json();
        $choice = $body['choices'][0] ?? [];
        $message = $choice['message'] ?? [];
        $toolCalls = $message['tool_calls'] ?? null;
        if ($telegramTool !== null && $toolCalls !== null && $toolCalls !== []) {
            $reply = is_array($toolCalls) && ($choice['finish_reason'] ?? null) !== 'length'
                ? $telegramTool->execute($toolCalls, $previousMessages, $serverReport, $session, $deadline)
                : 'AI не успел подготовить сообщение для Telegram. Попробуйте снова.';
            rememberReply($history, $userMessage, $reply);
            return $reply;
        }

        $reply = is_string($message['content'] ?? null) ? trim($message['content']) : '';

        if ($reply === '') {
            error_log('AI API returned empty reply: ' . $response->getBody());
            return 'Не удалось получить ответ от сервиса.';
        }

        rememberReply($history, $userMessage, $reply);

        return $reply;
    } catch (HttpException $e) {
        error_log('HTTP/cURL exception in askAI: ' . $e->getMessage());
        return 'Ошибка сетевого соединения с AI-провайдером.';
    } catch (Throwable $e) {
        error_log('Unexpected error in askAI: ' . $e->getMessage());
        return 'Произошла непредвиденная ошибка при запросе к AI.';
    }
}


// Проверка HTTP-метода
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Method Not Allowed';
    exit;
}

// Проверка SECRET_KEY (если задан и не равен дефолтному плейсхолдеру)
if ($secretKey !== '' && !in_array($secretKey, ['YOUR_SEKCRET_WORD', 'YOUR_SECRET_WORD', 'your_secret_key_here'], true)) {
    $providedKey = (string)($_GET['key'] ?? $_GET['secret'] ?? $_SERVER['HTTP_X_SECRET_KEY'] ?? '');
    if ($providedKey === '' && isset($_SERVER['HTTP_AUTHORIZATION'])) {
        if (preg_match('/^Bearer\s+(.+)$/i', (string)$_SERVER['HTTP_AUTHORIZATION'], $matches)) {
            $providedKey = trim($matches[1]);
        }
    }

    if ($providedKey === '' || !hash_equals($secretKey, $providedKey)) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Forbidden: invalid secret key';
        exit;
    }
}

$rawInput = file_get_contents('php://input');
$input = json_decode((string)$rawInput, true);

if (!is_array($input) || !is_array($input['session'] ?? null) || !isset($input['version'])) {
    http_response_code(400);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Bad Request: invalid Yandex Dialogs payload';
    exit;
}

$responsePayload = [
    'session'  => $input['session'],
    'version'  => $input['version'],
    'response' => [
        'end_session' => false,
    ],
];

$isNewSession = !empty($input['session']['new']);
$history = ConversationHistory::forSession($input['session'], $historyDirectory);
if ($isNewSession && $history !== null) {
    try {
        $history->clear();
    } catch (Throwable $e) {
        error_log('Cannot clear conversation history: ' . $e->getMessage());
    }
}

$originalUtterance = (string)($input['request']['original_utterance'] ?? '');
if ($isNewSession) {
    $originalUtterance = (string)($input['request']['command'] ?? $originalUtterance);
}
$cleanedMessage = cleanRequest($originalUtterance);

$telegramTool = $telegramToken !== '' && $telegramChatId !== ''
    ? new TelegramTool(new HttpClient(['base_uri' => 'https://api.telegram.org']), $telegramToken, $telegramChatId, $historyDirectory)
    : null;
$localReply = $cleanedMessage !== '' ? ServerMonitor::handleCommand($cleanedMessage) : null;
$needsTelegramRouting = TelegramTool::mentionsTelegram($cleanedMessage)
    || ($telegramTool !== null && preg_match('/отправ|перешл|скин|пришл|\bsend\b|\bforward\b/iu', $cleanedMessage) === 1);

if ($localReply !== null && !$needsTelegramRouting) {
    // Локальные команды мониторинга срабатывают без обращения к AI API
    rememberReply($history, $cleanedMessage, $localReply);
    $responsePayload['response']['text'] = $localReply;
    $responsePayload['response']['tts']  = $localReply;
} elseif ($cleanedMessage !== '') {
    $botReply = askAI(
        $cleanedMessage,
        $history,
        $httpClient,
        $model,
        $maxTokens,
        $reasoningRaw,
        $systemPrompt,
        $telegramTool,
        $localReply,
        $input['session'],
        $requestDeadline,
        $timeout
    );

    // Ограничение длины текста для Алисы (максимум 1024 символа)
    $displayText = mb_strlen($botReply) > 1000 ? mb_substr($botReply, 0, 997) . '...' : $botReply;
    $ttsText = sanitizeForTts($botReply);

    $responsePayload['response']['text'] = $displayText;
    $responsePayload['response']['tts']  = $ttsText . ' <speaker audio="alice-sounds-things-door-2.opus">';
} else {
    // Приветствие при старте навыка или пустом запросе
    $welcomeText = 'Привет! Я Алиса, сейчас работаю на базе '.$model.' искусственного интеллекта. Задайте мне любой вопрос.';
    $responsePayload['response']['text'] = $welcomeText;
    $responsePayload['response']['tts']  = $welcomeText;
}

header('Content-Type: application/json; charset=utf-8');
echo json_encode($responsePayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
