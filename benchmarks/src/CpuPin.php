<?php

declare(strict_types=1);

namespace Renesans\Benchmarks;

final class CpuPin
{
    /** @var list<int>|null */
    private static ?array $allowed = null;

    /**
     * @return list<int>
     */
    public static function allowedCpus(): array
    {
        if (self::$allowed !== null) {
            return self::$allowed;
        }

        if (getenv('BENCH_DISABLE_PINNING') === '1') {
            return self::$allowed = [];
        }

        $taskset = trim((string) @shell_exec('command -v taskset 2>/dev/null'));

        if ($taskset === '') {
            return self::$allowed = [];
        }

        $output = @shell_exec('taskset -pc ' . (int) getmypid() . ' 2>/dev/null');

        if (is_string($output) && preg_match('/:\s*([\d,\-]+)/', $output, $matches) === 1) {
            $cpus = [];
            foreach (explode(',', $matches[1]) as $part) {
                if (str_contains($part, '-')) {
                    [$from, $to] = array_map('intval', explode('-', $part, 2));
                    for ($cpu = $from; $cpu <= $to; $cpu++) {
                        $cpus[] = $cpu;
                    }
                } elseif ($part !== '') {
                    $cpus[] = (int) $part;
                }
            }
            sort($cpus, SORT_NUMERIC);

            return self::$allowed = array_values(array_unique($cpus));
        }

        return self::$allowed = [];
    }

    public static function cpuForSlot(int $slot): ?int
    {
        $cpus = self::allowedCpus();

        if ($cpus === []) {
            return null;
        }

        return $cpus[$slot % count($cpus)];
    }

    /**
     * @param list<string> $command
     * @return list<string>
     */
    public static function wrap(array $command, int $slot = 0): array
    {
        $cpu = self::cpuForSlot($slot);

        if ($cpu === null) {
            return $command;
        }

        $taskset = trim((string) @shell_exec('command -v taskset 2>/dev/null'));

        if ($taskset === '') {
            return $command;
        }

        return array_merge([$taskset, '-c', (string) $cpu], $command);
    }
}
