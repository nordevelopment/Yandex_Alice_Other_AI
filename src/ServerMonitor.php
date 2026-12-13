<?php

declare(strict_types=1);

namespace App;

final class ServerMonitor
{
    private const PAGE_SIZE_KB = 4;

    private const INTERPRETER_PATTERN = '/^(?:python(?:\d+(?:\.\d+)?)?|node|nodejs|php(?:\d+(?:\.\d+)?)?|ruby|perl|bash|sh|zsh|java)$/i';

    private const INLINE_CODE_FLAGS = ['-c', '-e', '--eval', '-r', '-E'];

    private const GENERIC_SCRIPT_NAMES = [
        'index',
        'main',
        'app',
        'server',
        'start',
        'run',
        'bot',
        'worker',
        'cli',
        'manage',
        'wsgi',
        'asgi',
        'entry',
        'artisan',
        'www',
    ];

    private const GENERIC_DIR_NAMES = [
        'dist',
        'build',
        'src',
        'lib',
        'bin',
        'app',
        'public',
        'current',
        'release',
        'releases',
        'www',
        'var',
        'opt',
        'srv',
        'home',
        'root',
        'usr',
        'local',
        'node_modules',
    ];

    private const PROCESS_ALIASES = [
        'mysqld'            => 'mysql',
        'mariadbd'          => 'mysql',
        'mariadb'           => 'mysql',
        'postgres'          => 'postgresql',
        'postmaster'        => 'postgresql',
        'redis-server'      => 'redis',
        'mongod'            => 'mongodb',
        'apache2'           => 'apache',
        'httpd'             => 'apache',
        'dockerd'           => 'docker',
        'containerd'        => 'docker',
        'clickhouse-server' => 'clickhouse',
        'supervisord'       => 'supervisor',
        'nodejs'            => 'node',
    ];

    private const STATUS_TRIGGERS = [
        'статус сервера',
        'состояние сервера',
        'что с сервером',
        'инфо о сервере',
        'информация о сервере',
        'как там сервер',
        'как там мой сервер',
        'проверь сервер',
    ];

    private const RAM_PROCESSES_TRIGGERS = [
        'нагрузка на память',
        'нагружает память',  
        'состояние памяти',
        'потребление памяти',
    ];

    private const CPU_PROCESSES_TRIGGERS = [
        'нагрузка процессора',
        'нагрузка на процессор',
        'нагружает процессор',
        'нагружает процессора',
    ];

    private const TOP_PROCESSES_TRIGGERS = [
        'нагрузка сервера',
        'нагрузка системы',
        'нагрузка процессов',
        'нагружает сервер',
        'нагружает систему',
        'нагружает процессы',
        'топ процессов',
        'какие процессы грузят',
    ];

    /**
     * Проверяет фразу на локальные команды мониторинга сервера.
     * Возвращает готовый текст ответа или null, если команда не распознана.
     */
    public static function handleCommand(string $text): ?string
    {
        $normalized = mb_strtolower(trim($text));
        if ($normalized === '') {
            return null;
        }

        if (self::matchesAny($normalized, self::RAM_PROCESSES_TRIGGERS)) {
            return self::getTopProcessesText(includeCpu: false, includeRam: true);
        }

        if (self::matchesAny($normalized, self::CPU_PROCESSES_TRIGGERS)) {
            return self::getTopProcessesText(includeCpu: true, includeRam: false);
        }

        if (self::matchesAny($normalized, self::TOP_PROCESSES_TRIGGERS)) {
            return self::getTopProcessesText(includeCpu: true, includeRam: true);
        }

        if (self::matchesAny($normalized, self::STATUS_TRIGGERS)) {
            return self::getServerStatusText();
        }

        return null;
    }

    /**
     * Собирает краткую сводку о состоянии сервера для голосового ответа.
     */
    public static function getServerStatusText(): string
    {
        // 1. Аптайм системы (из /proc/uptime на Linux)
        $uptimeText = 'неизвестен';
        $uptimeRaw = self::readProcFile('/proc/uptime');
        if ($uptimeRaw !== null) {
            $uptimeParts = explode(' ', trim($uptimeRaw));
            $uptimeSeconds = (int)($uptimeParts[0] ?? 0);
            $days = intdiv($uptimeSeconds, 86400);
            $hours = intdiv($uptimeSeconds % 86400, 3600);
            $minutes = intdiv($uptimeSeconds % 3600, 60);

            $parts = [];
            if ($days > 0) {
                $parts[] = self::pluralizeRu($days, 'день', 'дня', 'дней');
            }
            if ($hours > 0) {
                $parts[] = self::pluralizeRu($hours, 'час', 'часа', 'часов');
            }
            $parts[] = self::pluralizeRu($minutes, 'минута', 'минуты', 'минут');
            $uptimeText = implode(' ', $parts);
        }

        $warnings = [];

        // 2. Средняя нагрузка CPU за 1 минуту
        $load = function_exists('sys_getloadavg') ? sys_getloadavg() : false;
        $cpuLoad = 'неизвестна';
        if (is_array($load) && isset($load[0])) {
            $load1 = (float)$load[0];
            $cpuLoad = number_format($load1, 2, ',', '');
            $cores = self::readCpuCoreCount();
            $cpuThreshold = $cores !== null ? max(2.0, $cores * 1.5) : 4.0;
            if ($load1 >= $cpuThreshold) {
                $warnings[] = 'высокая нагрузка на процессор';
            }
        }

        // 3. Оперативная память (из /proc/meminfo)
        $ramText = '';
        $meminfo = self::readProcFile('/proc/meminfo');
        if ($meminfo !== null) {
            preg_match('/MemTotal:\s+(\d+)/', $meminfo, $totalMatch);
            preg_match('/MemAvailable:\s+(\d+)/', $meminfo, $availMatch);

            if (isset($totalMatch[1], $availMatch[1])) {
                $totalKb = (int)$totalMatch[1];
                $availKb = (int)$availMatch[1];
                $usedKb = max(0, $totalKb - $availKb);
                $totalGb = number_format($totalKb / 1024 / 1024, 1, ',', '');
                $usedGb = number_format($usedKb / 1024 / 1024, 1, ',', '');
                $ramText = " Память: занято {$usedGb} из {$totalGb} гигабайт.";

                if ($totalKb > 0 && ($usedKb / $totalKb) >= 0.90) {
                    $warnings[] = 'мало свободной оперативной памяти';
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

                if ($totalDisk > 0 && (($freeDisk / $totalDisk) <= 0.10 || $freeDisk < 1073741824)) {
                    $warnings[] = 'мало свободного места на диске';
                }
            }
        }

        $headline = $warnings === []
            ? 'Сервер в норме.'
            : 'Внимание: ' . implode(', ', $warnings) . '.';

        return "{$headline} Аптайм: {$uptimeText}. Нагрузка процессора: {$cpuLoad}.{$ramText}{$diskText}";
    }

    /**
     * Определяет процессы с максимальной текущей нагрузкой CPU и/или потреблением RAM.
     * Работает напрямую через /proc без вызова shell_exec/exec.
     */
    public static function getTopProcessesText(
        int $limit = 3,
        int $sampleMs = 200,
        bool $includeCpu = true,
        bool $includeRam = true
    ): string {
        if (!is_dir('/proc') || ($includeCpu && !is_readable('/proc/stat'))) {
            return 'Не удалось получить список процессов на этом сервере.';
        }

        $selfPid = getmypid();
        $excludePid = $selfPid !== false ? $selfPid : -1;
        $deltaTotal = 0;
        $snapshotStart = [];

        if ($includeCpu) {
            $totalStart = self::readTotalCpuJiffies();
            $snapshotStart = self::readProcessCpuSnapshot($excludePid);

            if ($totalStart === null || $snapshotStart === []) {
                return 'Не удалось прочитать данные о процессах.';
            }

            usleep(max(50, $sampleMs) * 1000);

            $totalEnd = self::readTotalCpuJiffies();
            $snapshotEnd = self::readProcessCpuSnapshot($excludePid);

            if ($totalEnd === null || $snapshotEnd === []) {
                return 'Не удалось измерить текущую нагрузку процессов.';
            }

            $deltaTotal = $totalEnd - $totalStart;
        } else {
            $snapshotEnd = self::readProcessCpuSnapshot($excludePid);
            if ($snapshotEnd === []) {
                return 'Не удалось прочитать данные о процессах.';
            }
        }

        /** @var array<string, array{cpu: float, ramKb: int}> $byName */
        $byName = [];

        foreach ($snapshotEnd as $pid => $endInfo) {
            $name = self::resolveProcessLabel($pid, $endInfo['name'], $snapshotEnd);
            if (!isset($byName[$name])) {
                $byName[$name] = ['cpu' => 0.0, 'ramKb' => 0];
            }

            if ($includeCpu && $deltaTotal > 0 && isset($snapshotStart[$pid])) {
                $deltaProc = $endInfo['jiffies'] - $snapshotStart[$pid]['jiffies'];
                if ($deltaProc > 0) {
                    $byName[$name]['cpu'] += ($deltaProc / $deltaTotal) * 100.0;
                }
            }

            if ($includeRam && $endInfo['rssKb'] > 0) {
                $byName[$name]['ramKb'] += $endInfo['rssKb'];
            }
        }

        $sections = [];

        if ($includeCpu) {
            // Топ по CPU (только процессы с заметной нагрузкой >= 1%)
            $cpuList = array_filter(
                $byName,
                static fn(array $stats): bool => $stats['cpu'] >= 1.0
            );
            uasort($cpuList, static fn(array $a, array $b): int => $b['cpu'] <=> $a['cpu']);
            $topCpu = array_slice($cpuList, 0, $limit, true);

            if ($topCpu === []) {
                $sections[] = 'Сейчас процессор почти не нагружен.';
            } else {
                $cpuParts = [];
                foreach ($topCpu as $name => $stats) {
                    $percent = (int)round($stats['cpu']);
                    $cpuParts[] = "{$name} — " . self::pluralizeRu($percent, 'процент', 'процента', 'процентов');
                }
                $cpuPrefix = count($topCpu) === 1
                    ? 'По процессору больше всего нагружает: '
                    : 'По процессору больше всего нагружают: ';
                $sections[] = $cpuPrefix . implode(', ', $cpuParts) . '.';
            }
        }

        if ($includeRam) {
            // Топ по RAM
            $ramList = array_filter(
                $byName,
                static fn(array $stats): bool => $stats['ramKb'] > 0
            );
            uasort($ramList, static fn(array $a, array $b): int => $b['ramKb'] <=> $a['ramKb']);
            $topRam = array_slice($ramList, 0, $limit, true);

            if ($topRam !== []) {
                $ramParts = [];
                foreach ($topRam as $name => $stats) {
                    $ramParts[] = "{$name} — " . self::formatMemoryKb($stats['ramKb']);
                }
                $ramPrefix = count($topRam) === 1
                    ? 'Больше всего памяти занимает: '
                    : 'Больше всего памяти занимают: ';
                $sections[] = $ramPrefix . implode(', ', $ramParts) . '.';
            } elseif (!$includeCpu) {
                $sections[] = 'Не удалось определить потребление памяти процессами.';
            }
        }

        return implode(' ', $sections);
    }

    /**
     * @param list<string> $triggers
     */
    private static function matchesAny(string $normalizedText, array $triggers): bool
    {
        foreach ($triggers as $trigger) {
            if (str_contains($normalizedText, $trigger)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Суммирует все тики CPU из первой строки /proc/stat.
     */
    private static function readTotalCpuJiffies(): ?int
    {
        $content = self::readProcFile('/proc/stat');
        if ($content === null) {
            return null;
        }

        $firstLine = strtok($content, "\n");
        if ($firstLine === false || !str_starts_with($firstLine, 'cpu ')) {
            return null;
        }

        $parts = preg_split('/\s+/', trim($firstLine));
        if (!is_array($parts) || count($parts) < 5) {
            return null;
        }

        $total = 0;
        for ($i = 1, $count = count($parts); $i < $count; $i++) {
            $total += (int)$parts[$i];
        }

        return $total;
    }

    /**
     * Снимает срез (имя процесса + ppid + utime + stime + RSS) по всем доступным PID в /proc.
     * RSS берётся напрямую из /proc/[pid]/stat (24-е поле), чтобы не делать лишних чтений /status.
     *
     * @return array<int, array{name: string, ppid: int, jiffies: int, rssKb: int}>
     */
    private static function readProcessCpuSnapshot(int $excludePid): array
    {
        $entries = scandir('/proc');
        if ($entries === false) {
            return [];
        }

        $snapshot = [];
        foreach ($entries as $entry) {
            if (!ctype_digit($entry)) {
                continue;
            }

            $pid = (int)$entry;
            if ($pid === $excludePid) {
                continue;
            }

            $stat = self::readProcFile("/proc/{$pid}/stat");
            if ($stat === null) {
                continue;
            }

            // Имя процесса заключено в скобки и может содержать пробелы/скобки
            $openParen = strpos($stat, '(');
            $closeParen = strrpos($stat, ')');
            if ($openParen === false || $closeParen === false || $closeParen <= $openParen) {
                continue;
            }

            $name = substr($stat, $openParen + 1, $closeParen - $openParen - 1);
            $rest = trim(substr($stat, $closeParen + 1));
            $fields = explode(' ', $rest);

            // Поля после ')': 1 = ppid (4-е поле), 11 = utime (14-е), 12 = stime (15-е), 21 = rss в страницах (24-е)
            if (!isset($fields[1], $fields[11], $fields[12])) {
                continue;
            }

            $rssPages = isset($fields[21]) ? max(0, (int)$fields[21]) : 0;

            $snapshot[$pid] = [
                'name'    => $name,
                'ppid'    => (int)$fields[1],
                'jiffies' => (int)$fields[11] + (int)$fields[12],
                'rssKb'   => $rssPages * self::PAGE_SIZE_KB,
            ];
        }

        return $snapshot;
    }

    /**
     * Возвращает понятное имя процесса для голосового ответа:
     * - применяет читаемые алиасы (mysqld -> mysql, php-fpm8.3 -> php-fpm);
     * - для интерпретаторов (python, node, php и т.п.) и обрезанных process.title (`node /var/www/t`)
     *   извлекает чистое имя проекта/скрипта из /proc/[pid]/cmdline без путей;
     * - игнорирует inline-код (-c, -e, -r), а дочерние воркеры Python multiprocessing
     *   привязывает к родительскому процессу.
     *
     * @param array<int, array{name: string, ppid: int, jiffies: int, rssKb: int}> $snapshot
     */
    private static function resolveProcessLabel(
        int $pid,
        string $comm,
        array $snapshot = [],
        int $depth = 0
    ): string {
        $baseCommand = self::extractBaseCommand($comm);
        $needsCmdline = preg_match(self::INTERPRETER_PATTERN, $baseCommand) === 1
            || str_contains($comm, ' ')
            || str_contains($comm, '/');

        if (!$needsCmdline) {
            return self::normalizeProcessName($comm);
        }

        $cmdline = self::readProcFile("/proc/{$pid}/cmdline");
        if ($cmdline === null || $cmdline === '') {
            return self::normalizeProcessName($baseCommand);
        }

        return self::resolveLabelFromCmdline($pid, $baseCommand, $cmdline, $snapshot, $depth);
    }

    /**
     * Извлекает понятное имя приложения из содержимого /proc/[pid]/cmdline.
     *
     * @param array<int, array{name: string, ppid: int, jiffies: int, rssKb: int}> $snapshot
     */
    public static function resolveLabelFromCmdline(
        int $pid,
        string $fallbackCommand,
        string $cmdline,
        array $snapshot = [],
        int $depth = 0
    ): string {
        $args = self::parseCmdlineArgs($cmdline);
        if ($args === []) {
            return self::normalizeProcessName($fallbackCommand);
        }

        $cmd0 = self::extractBaseCommand($args[0]);
        if (stripos($args[0], 'PM2') === 0) {
            return 'pm2';
        }

        // Если это не интерпретатор (например, демон с перезаписанным argv[0]), возвращаем нормализованную команду
        if (preg_match(self::INTERPRETER_PATTERN, $cmd0) !== 1) {
            return self::normalizeProcessName($cmd0);
        }

        $argCount = count($args);
        for ($i = 1; $i < $argCount; $i++) {
            $arg = $args[$i];

            // Inline-код (`python -c "..."`, `node -e "..."`, `php -r "..."`) никогда не озвучиваем
            if (in_array($arg, self::INLINE_CODE_FLAGS, true)) {
                $inlineCode = $args[$i + 1] ?? '';
                if ($depth < 2 && str_contains($inlineCode, 'multiprocessing')) {
                    $ppid = $snapshot[$pid]['ppid'] ?? 0;
                    if ($ppid > 1 && isset($snapshot[$ppid])) {
                        return self::resolveProcessLabel($ppid, $snapshot[$ppid]['name'], $snapshot, $depth + 1);
                    }
                }
                $i++;
                continue;
            }

            // Для `python -m module` или `java -jar app.jar` берём следующий аргумент
            if (($arg === '-m' || $arg === '-jar') && isset($args[$i + 1])) {
                $target = self::extractFriendlyScriptName($args[$i + 1]);
                return $target !== null
                    ? self::normalizeProcessName($target)
                    : self::normalizeProcessName($cmd0);
            }

            if (str_starts_with($arg, '-')) {
                continue;
            }

            $friendly = self::extractFriendlyScriptName($arg);
            if ($friendly !== null) {
                return self::normalizeProcessName($friendly);
            }
        }

        return self::normalizeProcessName($cmd0);
    }

    /**
     * Разбирает /proc/[pid]/cmdline на аргументы (учитывает перезаписанный process.title в argv[0]).
     *
     * @return list<string>
     */
    private static function parseCmdlineArgs(string $cmdline): array
    {
        $args = array_values(array_filter(
            explode("\0", $cmdline),
            static fn(string $arg): bool => trim($arg) !== ''
        ));

        if (count($args) === 1 && str_contains($args[0], ' ')) {
            $split = preg_split('/\s+/', trim($args[0]));
            if (is_array($split) && $split !== []) {
                return $split;
            }
        }

        return $args;
    }

    /**
     * Берёт первое слово команды и отбрасывает путь (`/usr/bin/python3` -> `python3`, `node /var/www/t` -> `node`).
     */
    private static function extractBaseCommand(string $raw): string
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return '';
        }

        $firstToken = preg_split('/\s+/', $trimmed, 2)[0] ?? $trimmed;
        $base = basename($firstToken);

        return $base !== '' ? $base : $firstToken;
    }

    /**
     * Из пути к скрипту или имени модуля извлекает короткое понятное имя без путей и расширений.
     * Для типовых точек входа (`index.js`, `main.py`, `server.js`) берёт имя папки проекта.
     */
    private static function extractFriendlyScriptName(string $rawArg): ?string
    {
        $arg = trim($rawArg);
        if ($arg === '' || preg_match('/[;()=]/', $arg) === 1) {
            return null;
        }

        $normalizedPath = str_replace('\\', '/', $arg);
        $segments = array_values(array_filter(
            explode('/', $normalizedPath),
            static fn(string $part): bool => $part !== '' && $part !== '.' && $part !== '..'
        ));

        if ($segments === []) {
            return null;
        }

        $last = array_pop($segments);
        $nameWithoutExt = (string)preg_replace('/\.(?:js|mjs|cjs|ts|py|php|rb|pl|sh|jar)$/i', '', $last);
        $candidate = $nameWithoutExt !== '' ? $nameWithoutExt : $last;

        if (!in_array(strtolower($candidate), self::GENERIC_SCRIPT_NAMES, true) && strlen($candidate) > 1) {
            return $candidate;
        }

        // Ищем значимую родительскую папку проекта (пропуская dist, src, www, var и т.п.)
        for ($i = count($segments) - 1; $i >= 0; $i--) {
            $dir = $segments[$i];
            if (!in_array(strtolower($dir), self::GENERIC_DIR_NAMES, true) && strlen($dir) > 1) {
                return $dir;
            }
        }

        return strlen($candidate) > 1 ? $candidate : null;
    }

    /**
     * Приводит имя процесса к короткому и понятному виду для голосового ответа.
     */
    private static function normalizeProcessName(string $name): string
    {
        $clean = trim($name);
        if ($clean === '') {
            return 'процесс';
        }

        if (stripos($clean, 'PM2') === 0) {
            return 'pm2';
        }

        // Убираем суффикс вида `: master process` у nginx / php-fpm
        if (str_contains($clean, ':')) {
            $clean = trim(explode(':', $clean, 2)[0]);
        }

        $lower = strtolower($clean);

        if (isset(self::PROCESS_ALIASES[$lower])) {
            return self::PROCESS_ALIASES[$lower];
        }

        if (preg_match('/^python(?:\d+(?:\.\d+)?)?$/', $lower) === 1) {
            return 'python';
        }

        if (preg_match('/^php(?:\d+(?:\.\d+)?)?-fpm(?:\d+(?:\.\d+)?)?$/', $lower) === 1) {
            return 'php-fpm';
        }

        if (preg_match('/^php\d+(?:\.\d+)?$/', $lower) === 1) {
            return 'php';
        }

        if (str_starts_with($lower, 'containerd')) {
            return 'docker';
        }

        // Защита от длинных/мусорных строк с кодом или параметрами
        if (strlen($clean) > 32 || preg_match('/[;()=]/', $clean) === 1) {
            $base = self::extractBaseCommand($clean);
            if ($base !== '' && $base !== $clean) {
                return self::normalizeProcessName($base);
            }
        }

        return $clean;
    }

    /**
     * Подсчитывает количество логических ядер CPU из /proc/cpuinfo.
     */
    private static function readCpuCoreCount(): ?int
    {
        $cpuinfo = self::readProcFile('/proc/cpuinfo');
        if ($cpuinfo === null) {
            return null;
        }

        $count = preg_match_all('/^processor\s*:/m', $cpuinfo);
        return $count > 0 ? $count : null;
    }

    /**
     * Безопасно читает файл из /proc, где процессы могут завершаться в момент чтения.
     */
    private static function readProcFile(string $path): ?string
    {
        if (!is_readable($path)) {
            return null;
        }

        set_error_handler(static fn(): bool => true);
        try {
            $content = file_get_contents($path);
        } finally {
            restore_error_handler();
        }

        return is_string($content) ? $content : null;
    }

    /**
     * Форматирует объём памяти из килобайт для естественного озвучивания.
     */
    private static function formatMemoryKb(int $kb): string
    {
        if ($kb >= 1024 * 1024) {
            $gbFloat = round($kb / 1024 / 1024, 1);
            if (fmod($gbFloat, 1.0) === 0.0) {
                return self::pluralizeRu((int)$gbFloat, 'гигабайт', 'гигабайта', 'гигабайт');
            }
            $gb = number_format($gbFloat, 1, ',', '');
            return "{$gb} гигабайта";
        }

        $mb = max(1, (int)round($kb / 1024));
        return self::pluralizeRu($mb, 'мегабайт', 'мегабайта', 'мегабайт');
    }

    /**
     * Склоняет русские существительные по числительному для естественного TTS.
     */
    private static function pluralizeRu(int $number, string $one, string $few, string $many): string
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
}
