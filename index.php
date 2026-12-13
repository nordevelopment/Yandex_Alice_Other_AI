<?php

declare(strict_types=1);

if (file_exists(__DIR__ . '/vendor/autoload.php')) {
    require_once __DIR__ . '/vendor/autoload.php';
} else {
    require_once __DIR__ . '/src/Env.php';
    require_once __DIR__ . '/src/HttpClient.php';
    require_once __DIR__ . '/src/ConversationHistory.php';
}


use App\ConversationHistory;
use App\Env;
use App\HttpClient;
use App\HttpException;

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

/**
 * Отправляет диалог в OpenAI / OpenRouter Chat Completion API.
 *
 */
function askAI(
    string $userMessage,
    ?ConversationHistory $history,
    HttpClient $client,
    string $model,
    int $maxTokens,
    string $reasoningMode,
    string $systemPrompt
): string {
    try {
        $messages = $history?->load() ?? [];
    } catch (Throwable $e) {
        error_log('Cannot load conversation history: ' . $e->getMessage());
        $messages = [];
    }

    $messages[] = [
        'role'    => 'user',
        'content' => $userMessage,
    ];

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
        $response = $client->post('/chat/completions', [
            'json' => $payload,
        ]);

        if (!$response->isSuccessful()) {
            error_log(sprintf('AI API Error [%d]: %s', $response->getStatusCode(), $response->getBody()));
            return 'Сервер AI вернул ошибку. Пожалуйста, попробуйте позже.';
        }

        $body = $response->json();
        $reply = trim((string)($body['choices'][0]['message']['content'] ?? ''));

        if ($reply === '') {
            error_log('AI API returned empty reply: ' . $response->getBody());
            return 'Не удалось получить ответ от сервиса.';
        }

        try {
            $history?->append($userMessage, $reply);
        } catch (Throwable $e) {
            error_log('Cannot save conversation history: ' . $e->getMessage());
        }

        return $reply;
    } catch (HttpException $e) {
        error_log('HTTP/cURL exception in askAI: ' . $e->getMessage());
        return 'Ошибка сетевого соединения с AI-провайдером.';
    } catch (Throwable $e) {
        error_log('Unexpected error in askAI: ' . $e->getMessage());
        return 'Произошла непредвиденная ошибка при запросе к AI.';
    }
}


/**
 * Склоняет русские существительные по числительному для естественного TTS.
 */
function pluralizeRu(int $number, string $one, string $few, string $many): string
{
    $n = abs($number) % 100;
    if ($n >= 11 && $n <= 19) {
        return "{$number} {$many}";
    }

    return match ($n % 10) {
        1 => "{$number} {$one}",
        2, 3, 4 => "{$number} {$few}",
        default => "{$number} {$many}",
    };
}

/**
 * Проверяет, является ли фраза запросом состояния сервера.
 */
function isServerStatusCommand(string $text): bool
{
    $normalized = mb_strtolower(trim($text));
    if ($normalized === '') {
        return false;
    }

    $triggers = [
        'статус сервера',
        'состояние сервера',
        'инфо о сервере',
        'информация о сервере',
        'как там сервер',
        'как там мой сервер',
        'проверь сервер',
    ];

    foreach ($triggers as $trigger) {
        if (str_contains($normalized, $trigger)) {
            return true;
        }
    }

    return false;
}

/**
 * Собирает краткую сводку о состоянии сервера для голосового ответа.
 */
function getServerStatusText(): string
{
    // 1. Аптайм системы (из /proc/uptime на Linux)
    $uptimeText = 'неизвестен';
    if (is_readable('/proc/uptime')) {
        $uptimeRaw = file_get_contents('/proc/uptime');
        if ($uptimeRaw !== false) {
            $uptimeParts = explode(' ', trim($uptimeRaw));
            $uptimeSeconds = (int)($uptimeParts[0] ?? 0);
            $days = intdiv($uptimeSeconds, 86400);
            $hours = intdiv($uptimeSeconds % 86400, 3600);
            $minutes = intdiv($uptimeSeconds % 3600, 60);

            $parts = [];
            if ($days > 0) {
                $parts[] = pluralizeRu($days, 'день', 'дня', 'дней');
            }
            if ($hours > 0) {
                $parts[] = pluralizeRu($hours, 'час', 'часа', 'часов');
            }
            $parts[] = pluralizeRu($minutes, 'минута', 'минуты', 'минут');
            $uptimeText = implode(' ', $parts);
        }
    }

    // 2. Средняя нагрузка CPU за 1 минуту
    $load = function_exists('sys_getloadavg') ? sys_getloadavg() : false;
    $cpuLoad = is_array($load) && isset($load[0])
        ? number_format((float)$load[0], 2, ',', '')
        : 'неизвестна';

    // 3. Оперативная память (из /proc/meminfo)
    $ramText = '';
    if (is_readable('/proc/meminfo')) {
        $meminfo = file_get_contents('/proc/meminfo');
        if ($meminfo !== false) {
            preg_match('/MemTotal:\s+(\d+)/', $meminfo, $totalMatch);
            preg_match('/MemAvailable:\s+(\d+)/', $meminfo, $availMatch);

            if (isset($totalMatch[1], $availMatch[1])) {
                $totalKb = (int)$totalMatch[1];
                $availKb = (int)$availMatch[1];
                $totalGb = number_format($totalKb / 1024 / 1024, 1, ',', '');
                $usedGb = number_format(max(0, $totalKb - $availKb) / 1024 / 1024, 1, ',', '');
                $ramText = " Память: занято {$usedGb} из {$totalGb} гигабайт.";
            }
        }
    }

    // 4. Свободное место на основном диске
    $diskPath = DIRECTORY_SEPARATOR === '/' ? '/' : __DIR__;
    $diskText = '';
    if (is_dir($diskPath)) {
        $freeDisk = disk_free_space($diskPath);
        $totalDisk = disk_total_space($diskPath);
        if ($freeDisk !== false && $totalDisk !== false) {
            $freeGb = number_format($freeDisk / 1024 / 1024 / 1024, 1, ',', '');
            $totalGb = number_format($totalDisk / 1024 / 1024 / 1024, 1, ',', '');
            $diskText = " На диске свободно {$freeGb} из {$totalGb} гигабайт.";
        }
    }

    return "Сервер в норме. Аптайм: {$uptimeText}. Нагрузка процессора: {$cpuLoad}.{$ramText}{$diskText}";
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

if ($cleanedMessage !== '' && isServerStatusCommand($cleanedMessage)) {
    // Команда статуса сервера срабатывает локально, без обращения к AI API
    $statusReply = getServerStatusText();
    $responsePayload['response']['text'] = $statusReply;
    $responsePayload['response']['tts']  = $statusReply;
} elseif ($cleanedMessage !== '') {
    $botReply = askAI(
        $cleanedMessage,
        $history,
        $httpClient,
        $model,
        $maxTokens,
        $reasoningRaw,
        $systemPrompt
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
