<?php

declare(strict_types=1);

namespace App;

final class ConversationHistory
{
    private const DEFAULT_MAX_PAIRS = 24;
    private const SESSION_TTL_SECONDS = 86400;
    private const GC_INTERVAL_SECONDS = 3600;

    private int $maxMessages;
    private int $sessionTtlSeconds;
    private int $gcIntervalSeconds;

    private function __construct(
        private string $path,
        int $maxPairs = self::DEFAULT_MAX_PAIRS,
        int $sessionTtlSeconds = self::SESSION_TTL_SECONDS,
        int $gcIntervalSeconds = self::GC_INTERVAL_SECONDS,
    ) {
        if ($maxPairs < 1) {
            throw new \InvalidArgumentException('Max pairs must be at least 1.');
        }

        $this->maxMessages = $maxPairs * 2;
        $this->sessionTtlSeconds = max(60, $sessionTtlSeconds);
        $this->gcIntervalSeconds = max(0, $gcIntervalSeconds);
    }

    /**
     * Создаёт хранилище истории, привязанное к конкретной сессии Яндекс.Диалогов.
     * Каждый новый запуск навыка получает новый session_id, поэтому новая сессия
     * всегда стартует с чистой историей и не пересекается с другими устройствами.
     *
     * @param array<string, mixed> $session
     */
    public static function forSession(
        array $session,
        string $directory,
        int $maxPairs = self::DEFAULT_MAX_PAIRS,
        int $sessionTtlSeconds = self::SESSION_TTL_SECONDS,
        int $gcIntervalSeconds = self::GC_INTERVAL_SECONDS,
    ): ?self {
        $sessionId = $session['session_id'] ?? null;
        if (!is_string($sessionId) || $sessionId === '') {
            return null;
        }

        $skillId = is_string($session['skill_id'] ?? null) ? $session['skill_id'] : '';
        $key = hash('sha256', json_encode([$skillId, 'session', $sessionId], JSON_THROW_ON_ERROR));

        return new self(
            rtrim($directory, '/\\') . DIRECTORY_SEPARATOR . $key . '.json',
            $maxPairs,
            $sessionTtlSeconds,
            $gcIntervalSeconds,
        );
    }

    /**
     * @return list<array{role: string, content: string}>
     */
    public function load(): array
    {
        clearstatcache(true, $this->path);
        if (!is_file($this->path)) {
            return [];
        }

        $json = file_get_contents($this->path);
        if ($json === false) {
            throw new \RuntimeException('Cannot read conversation history.');
        }

        if (trim($json) === '') {
            return [];
        }

        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            return [];
        }

        $messages = [];
        foreach ($decoded as $item) {
            if (
                is_array($item)
                && isset($item['role'], $item['content'])
                && is_string($item['role'])
                && is_string($item['content'])
                && in_array($item['role'], ['user', 'assistant'], true)
            ) {
                $messages[] = [
                    'role'    => $item['role'],
                    'content' => $item['content'],
                ];
            }
        }

        return array_slice($messages, -$this->maxMessages);
    }

    /**
     * Удаляет историю текущей сессии (например, при повторном использовании session_id с флагом session.new).
     */
    public function clear(): void
    {
        clearstatcache(true, $this->path);
        if (!is_file($this->path)) {
            return;
        }

        $lock = fopen($this->path . '.lock', 'c');
        if ($lock === false) {
            throw new \RuntimeException('Cannot open conversation history lock.');
        }

        try {
            if (!flock($lock, LOCK_EX)) {
                throw new \RuntimeException('Cannot lock conversation history.');
            }

            clearstatcache(true, $this->path);
            if (is_file($this->path) && !unlink($this->path)) {
                throw new \RuntimeException('Cannot clear conversation history.');
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function append(string $message, string $reply): void
    {
        $directory = dirname($this->path);
        $this->ensureDirectoryExists($directory);

        $lock = fopen($this->path . '.lock', 'c');
        if ($lock === false) {
            throw new \RuntimeException('Cannot open conversation history lock.');
        }

        try {
            if (!flock($lock, LOCK_EX)) {
                throw new \RuntimeException('Cannot lock conversation history.');
            }

            try {
                $messages = $this->load();
            } catch (\JsonException) {
                $messages = [];
            }

            $messages[] = ['role' => 'user', 'content' => $message];
            $messages[] = ['role' => 'assistant', 'content' => $reply];
            $trimmed = array_slice($messages, -$this->maxMessages);
            $json = json_encode($trimmed, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

            $temporaryPath = tempnam($directory, 'history-');
            if ($temporaryPath === false) {
                throw new \RuntimeException('Cannot create temporary history file.');
            }

            try {
                if (file_put_contents($temporaryPath, $json) !== strlen($json) || !rename($temporaryPath, $this->path)) {
                    throw new \RuntimeException('Cannot save conversation history.');
                }
            } finally {
                if (is_file($temporaryPath)) {
                    unlink($temporaryPath);
                }
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        $this->pruneExpiredSessions($directory);
    }

    private function ensureDirectoryExists(string $directory): void
    {
        if (is_dir($directory)) {
            return;
        }

        $mkdirError = null;
        set_error_handler(static function (int $severity, string $message) use (&$mkdirError): bool {
            $mkdirError = $message;
            return true;
        });

        try {
            $created = mkdir($directory, 0700, true);
        } finally {
            restore_error_handler();
        }

        if (!$created && !is_dir($directory)) {
            throw new \RuntimeException(
                'Cannot create conversation history directory' . ($mkdirError !== null ? ': ' . $mkdirError : '.')
            );
        }
    }

    /**
     * Удаляет устаревшие файлы завершённых сессий не чаще раза в GC_INTERVAL_SECONDS,
     * чтобы не накапливать мусор на диске и не тормозить каждый запрос.
     */
    private function pruneExpiredSessions(string $directory): void
    {
        $gcMarkerPath = $directory . DIRECTORY_SEPARATOR . '.gc.lock';
        $now = time();

        clearstatcache(true, $gcMarkerPath);
        if (is_file($gcMarkerPath)) {
            $lastRun = filemtime($gcMarkerPath);
            if ($lastRun !== false && ($now - $lastRun) < $this->gcIntervalSeconds) {
                return;
            }
        }

        $gcLock = fopen($gcMarkerPath, 'c');
        if ($gcLock === false) {
            return;
        }

        try {
            if (!flock($gcLock, LOCK_EX | LOCK_NB)) {
                return;
            }

            clearstatcache(true, $gcMarkerPath);
            $lastRun = filemtime($gcMarkerPath);
            if (
                $this->gcIntervalSeconds > 0
                && $lastRun !== false
                && filesize($gcMarkerPath) > 0
                && ($now - $lastRun) < $this->gcIntervalSeconds
            ) {
                return;
            }

            ftruncate($gcLock, 0);
            rewind($gcLock);
            fwrite($gcLock, (string)$now);
            fflush($gcLock);

            $entries = scandir($directory);
            if ($entries === false) {
                return;
            }

            $activeJson = basename($this->path);
            $activeLock = $activeJson . '.lock';
            $cutoff = $now - $this->sessionTtlSeconds;

            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..' || $entry === '.gc.lock' || $entry === $activeJson || $entry === $activeLock) {
                    continue;
                }

                $fullPath = $directory . DIRECTORY_SEPARATOR . $entry;
                clearstatcache(true, $fullPath);

                if (str_ends_with($entry, '.json')) {
                    if (!is_file($fullPath)) {
                        continue;
                    }
                    $mtime = filemtime($fullPath);
                    if ($mtime !== false && $mtime < $cutoff) {
                        $this->safeUnlink($fullPath);
                        $this->safeUnlink($fullPath . '.lock');
                    }
                    continue;
                }

                // Осиротевшие .lock-файлы без парного .json
                if (str_ends_with($entry, '.json.lock')) {
                    $pairedJson = substr($fullPath, 0, -5);
                    if (!is_file($pairedJson) && is_file($fullPath)) {
                        $mtime = filemtime($fullPath);
                        if ($mtime !== false && $mtime < $cutoff) {
                            $this->safeUnlink($fullPath);
                        }
                    }
                }
            }
        } finally {
            flock($gcLock, LOCK_UN);
            fclose($gcLock);
        }
    }

    private function safeUnlink(string $path): void
    {
        if (!is_file($path)) {
            return;
        }

        set_error_handler(static fn (): bool => true);
        try {
            unlink($path);
        } finally {
            restore_error_handler();
        }
    }
}
