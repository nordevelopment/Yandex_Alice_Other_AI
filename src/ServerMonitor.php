<?php

declare(strict_types=1);

namespace App;

final class ServerMonitor
{
    private const PAGE_SIZE_KB = 4;

    private const INTERPRETER_PATTERN = '/^(?:python(?:\d+(?:\.\d+)?)?|node|nodejs|php(?:\d+(?:\.\d+)?)?|ruby|perl|bash|sh|java)$/i';

    private const STATUS_TRIGGERS = [
        'статус сервера',
        'состояние сервера',
        'инфо о сервере',
        'информация о сервере',
        'как там сервер',
        'как там мой сервер',
        'проверь сервер',
    ];

    private const TOP_PROCESSES_TRIGGERS = [
        'грузит сервер',
        'нагрузка серверa',
        'нагрузка системы',
        'нагружает сервер',
        'нагружает процессор',
        'нагружает память',
        'нагружает систему',
        'нагружает процессы',
        'нагрузка процессов',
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

        if (self::matchesAny($normalized, self::TOP_PROCESSES_TRIGGERS)) {
            return self::getTopProcessesText();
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
     * Определяет процессы с максимальной текущей нагрузкой CPU и потреблением RAM.
     * Работает напрямую через /proc без вызова shell_exec/exec.
     */
    public static function getTopProcessesText(int $limit = 3, int $sampleMs = 200): string
    {
        if (!is_dir('/proc') || !is_readable('/proc/stat')) {
            return 'Не удалось получить список процессов на этом сервере.';
        }

        $selfPid = getmypid();
        $totalStart = self::readTotalCpuJiffies();
        $snapshotStart = self::readProcessCpuSnapshot($selfPid !== false ? $selfPid : -1);

        if ($totalStart === null || $snapshotStart === []) {
            return 'Не удалось прочитать данные о процессах.';
        }

        usleep(max(50, $sampleMs) * 1000);

        $totalEnd = self::readTotalCpuJiffies();
        $snapshotEnd = self::readProcessCpuSnapshot($selfPid !== false ? $selfPid : -1);

        if ($totalEnd === null || $snapshotEnd === []) {
            return 'Не удалось измерить текущую нагрузку процессов.';
        }

        $deltaTotal = $totalEnd - $totalStart;

        /** @var array<string, array{cpu: float, ramKb: int}> $byName */
        $byName = [];

        foreach ($snapshotEnd as $pid => $endInfo) {
            $name = self::resolveProcessLabel($pid, $endInfo['name']);
            if (!isset($byName[$name])) {
                $byName[$name] = ['cpu' => 0.0, 'ramKb' => 0];
            }

            if ($deltaTotal > 0 && isset($snapshotStart[$pid])) {
                $deltaProc = $endInfo['jiffies'] - $snapshotStart[$pid]['jiffies'];
                if ($deltaProc > 0) {
                    $byName[$name]['cpu'] += ($deltaProc / $deltaTotal) * 100.0;
                }
            }

            if ($endInfo['rssKb'] > 0) {
                $byName[$name]['ramKb'] += $endInfo['rssKb'];
            }
        }

        // Топ по CPU (только процессы с заметной нагрузкой >= 1%)
        $cpuList = array_filter(
            $byName,
            static fn(array $stats): bool => $stats['cpu'] >= 1.0
        );
        uasort($cpuList, static fn(array $a, array $b): int => $b['cpu'] <=> $a['cpu']);
        $topCpu = array_slice($cpuList, 0, $limit, true);

        // Топ по RAM
        $ramList = array_filter(
            $byName,
            static fn(array $stats): bool => $stats['ramKb'] > 0
        );
        uasort($ramList, static fn(array $a, array $b): int => $b['ramKb'] <=> $a['ramKb']);
        $topRam = array_slice($ramList, 0, $limit, true);

        $sections = [];

        if ($topCpu === []) {
            $sections[] = 'Сейчас процессор почти не нагружен.';
        } else {
            $cpuParts = [];
            foreach ($topCpu as $name => $stats) {
                $percent = (int)round($stats['cpu']);
                $cpuParts[] = "{$name} — " . self::pluralizeRu($percent, 'процент', 'процента', 'процентов');
            }
            $sections[] = 'По процессору больше всего грузят: ' . implode(', ', $cpuParts) . '.';
        }

        if ($topRam !== []) {
            $ramParts = [];
            foreach ($topRam as $name => $stats) {
                $ramParts[] = "{$name} — " . self::formatMemoryKb($stats['ramKb']);
            }
            $sections[] = 'По памяти: ' . implode(', ', $ramParts) . '.';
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
     * Снимает срез (имя процесса + utime + stime + RSS) по всем доступным PID в /proc.
     * RSS берётся напрямую из /proc/[pid]/stat (24-е поле), чтобы не делать лишних чтений /status.
     *
     * @return array<int, array{name: string, jiffies: int, rssKb: int}>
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

            // Поля после ')': индекс 11 = utime (14-е поле), 12 = stime (15-е), 21 = rss в страницах (24-е)
            if (!isset($fields[11], $fields[12])) {
                continue;
            }

            $rssPages = isset($fields[21]) ? max(0, (int)$fields[21]) : 0;

            $snapshot[$pid] = [
                'name'    => $name,
                'jiffies' => (int)$fields[11] + (int)$fields[12],
                'rssKb'   => $rssPages * self::PAGE_SIZE_KB,
            ];
        }

        return $snapshot;
    }

    /**
     * Для интерпретаторов (python3, node, php и т.п.) уточняет имя скрипта из /proc/[pid]/cmdline,
     * чтобы различать разные боты и воркеры.
     */
    private static function resolveProcessLabel(int $pid, string $comm): string
    {
        if (preg_match(self::INTERPRETER_PATTERN, $comm) !== 1) {
            return $comm;
        }

        $cmdline = self::readProcFile("/proc/{$pid}/cmdline");
        if ($cmdline === null || $cmdline === '') {
            return $comm;
        }

        $args = array_values(array_filter(
            explode("\0", $cmdline),
            static fn(string $arg): bool => $arg !== ''
        ));

        $argCount = count($args);
        for ($i = 1; $i < $argCount; $i++) {
            $arg = $args[$i];

            // Для `python -m module` или `java -jar app.jar` берём следующий аргумент
            if (($arg === '-m' || $arg === '-jar') && isset($args[$i + 1])) {
                $target = basename($args[$i + 1]);
                return $target !== '' ? $target : $comm;
            }

            if (str_starts_with($arg, '-')) {
                continue;
            }

            $script = basename($arg);
            if ($script !== '' && $script !== '.' && $script !== '..') {
                return $script;
            }
        }

        return $comm;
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
            $gb = number_format($kb / 1024 / 1024, 1, ',', '');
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
