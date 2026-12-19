<?php

declare(strict_types=1);

namespace App;

use CURLStringFile;
use JsonException;
use RuntimeException;
use Throwable;

final class TelegramTool
{
    private const NAME = 'send_telegram';
    private const PENDING = 'Не удалось подтвердить отправку в Telegram.';

    public function __construct(
        private readonly HttpClient $client,
        private readonly string $botToken,
        private readonly string $chatId,
        private readonly string $historyDirectory,
    ) {}

    /**
     * @return array{type: 'function', function: array{name: string, description: string, parameters: array{type: string, properties: array{source: array{type: string, enum: list<string>, description: string}, text: array{type: string, description: string}}, required: list<string>, additionalProperties: bool}}}
     */
    public static function definition(bool $hasServerReport): array
    {
        $sources = ['text', 'last_reply', 'conversation'];
        if ($hasServerReport) {
            $sources[] = 'server_report';
        }

        return [
            'type' => 'function',
            'function' => [
                'name' => self::NAME,
                'description' => 'Отправляет сообщение в настроенный Telegram-чат. Вызывай один раз только по явной просьбе пользователя отправить данные в Telegram, в том числе при ссылке на предыдущий ответ. Можно отправить любой готовый текст.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'source' => [
                            'type' => 'string',
                            'enum' => $sources,
                            'description' => 'text — произвольный готовый текст; last_reply — предыдущий ответ целиком; conversation — весь сохранённый диалог; server_report — текущий отчёт мониторинга, если доступен.',
                        ],
                        'text' => [
                            'type' => 'string',
                            'description' => 'Полный текст для отправки, когда source=text. Для остальных источников передай пустую строку или не указывай поле.',
                        ],
                    ],
                    'required' => ['source'],
                    'additionalProperties' => false,
                ],
            ],
        ];
    }

    public static function mentionsTelegram(string $message): bool
    {
        return preg_match('/telegram|телеграм|телегу|телеге|(?:^|\W)тг(?:$|\W)/iu', $message) === 1;
    }

    /**
     * @param array<array-key, array{type?: string, function?: array{name?: string, arguments?: string}}> $calls
     * @param list<array{role: string, content: string}> $history
     * @param array{session_id?: string, skill_id?: string, message_id?: int} $session
     */
    public function execute(array $calls, array $history, ?string $serverReport, array $session, float $deadline): string
    {
        if (count($calls) !== 1 || !isset($calls[0]) || !is_array($calls[0])) {
            return 'Не удалось подготовить сообщение для Telegram.';
        }

        $call = $calls[0];
        $function = $call['function'] ?? null;
        if (($call['type'] ?? null) !== 'function' || !is_array($function)
            || ($function['name'] ?? null) !== self::NAME || !is_string($function['arguments'] ?? null)) {
            return 'Не удалось распознать команду отправки в Telegram.';
        }

        try {
            $arguments = json_decode($function['arguments'], true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return 'Не удалось прочитать сообщение для Telegram.';
        }

        if (!is_array($arguments) || !is_string($arguments['source'] ?? null)) {
            return 'Не удалось подготовить сообщение для Telegram.';
        }

        $message = match ($arguments['source']) {
            'text' => is_string($arguments['text'] ?? null) ? $arguments['text'] : '',
            'last_reply' => $this->lastReply($history),
            'conversation' => $this->formatConversation($history),
            'server_report' => $serverReport ?? '',
            default => '',
        };

        if (trim($message) === '') {
            return 'Нет текста для отправки в Telegram. Уточните, что нужно отправить.';
        }

        try {
            return $this->sendOnce($message, $session, $deadline);
        } catch (Throwable $e) {
            // URL из исключения HTTP-клиента может содержать токен бота.
            error_log('Telegram delivery failed: ' . get_class($e) . ' (' . $e->getCode() . ')');
            return self::PENDING;
        }
    }

    /** @param list<array{role: string, content: string}> $history */
    private function lastReply(array $history): string
    {
        foreach (array_reverse($history) as $message) {
            if ($message['role'] === 'assistant') {
                return $message['content'];
            }
        }
        return '';
    }

    /** @param list<array{role: string, content: string}> $history */
    private function formatConversation(array $history): string
    {
        $parts = [];
        foreach ($history as $message) {
            $speaker = $message['role'] === 'user' ? 'Вы' : 'Алиса';
            $parts[] = $speaker . ":\n" . $message['content'];
        }
        return implode("\n\n", $parts);
    }

    /** @param array{session_id?: string, skill_id?: string, message_id?: int} $session */
    private function sendOnce(string $message, array $session, float $deadline): string
    {
        $sessionId = $session['session_id'] ?? null;
        $messageId = $session['message_id'] ?? null;
        if (!is_string($sessionId) || $sessionId === '' || !is_int($messageId)) {
            return 'Не удалось определить идентификатор запроса для отправки в Telegram.';
        }

        if (!is_dir($this->historyDirectory) && !mkdir($this->historyDirectory, 0700, true) && !is_dir($this->historyDirectory)) {
            throw new RuntimeException('Cannot create Telegram delivery storage.');
        }

        $skillId = is_string($session['skill_id'] ?? null) ? $session['skill_id'] : '';
        $key = hash('sha256', json_encode([$skillId, $sessionId, $messageId], JSON_THROW_ON_ERROR));
        $path = rtrim($this->historyDirectory, '/\\') . DIRECTORY_SEPARATOR . $key . '-telegram.json';
        $lock = fopen($path . '.lock', 'c');
        if ($lock === false) {
            throw new RuntimeException('Cannot open Telegram delivery lock.');
        }

        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                return 'Отправка в Telegram уже выполняется.';
            }

            clearstatcache(true, $path);
            if (is_file($path)) {
                $stored = file_get_contents($path);
                $result = is_string($stored) ? json_decode($stored, true) : null;
                return is_string($result) ? $result : self::PENDING;
            }

            if ($deadline - microtime(true) < 0.2) {
                return 'Не хватило времени для отправки в Telegram. Попробуйте ещё раз.';
            }

            // После неопределённого сетевого сбоя повторный запрос нельзя отправлять автоматически.
            $this->saveResult($path, self::PENDING);
            $result = $this->send($message, $deadline);
            $this->saveResult($path, $result);

            return $result;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function saveResult(string $path, string $result): void
    {
        $json = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if (file_put_contents($path, $json) !== strlen($json)) {
            throw new RuntimeException('Cannot save Telegram delivery result.');
        }
    }

    private function send(string $message, float $deadline): string
    {
        $timeoutMs = (int)(($deadline - microtime(true)) * 1000);
        if ($timeoutMs <= 0) {
            return 'Не хватило времени для отправки в Telegram. Попробуйте ещё раз.';
        }

        $options = [
            'timeout_ms' => $timeoutMs,
            'connect_timeout_ms' => min(1000, $timeoutMs),
        ];
        $isDocument = mb_strlen($message, 'UTF-8') > 4096;
        if ($isDocument) {
            $options['multipart'] = [
                'chat_id' => $this->chatId,
                'document' => new CURLStringFile($message, 'alice-message.txt', 'text/plain'),
            ];
        } else {
            $options['json'] = ['chat_id' => $this->chatId, 'text' => $message];
        }

        $method = $isDocument ? 'sendDocument' : 'sendMessage';
        $response = $this->client->post('/bot' . $this->botToken . '/' . $method, $options);
        $body = $response->json();
        if ($response->isSuccessful() && is_array($body) && ($body['ok'] ?? null) === true) {
            return $isDocument ? 'Отправила текст в Telegram файлом.' : 'Отправила в Telegram.';
        }

        error_log('Telegram API returned HTTP ' . $response->getStatusCode());
        return 'Telegram не подтвердил отправку сообщения. Попробуйте позже.';
    }
}
