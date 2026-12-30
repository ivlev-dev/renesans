<?php

declare(strict_types=1);

namespace Renesans\Benchmarks;

final class WrkBenchmark
{
    private static ?string $luaScript = null;

    public static function luaScript(): string
    {
        if (self::$luaScript !== null) {
            return self::$luaScript;
        }

        return self::$luaScript = dirname(__DIR__) . '/bin/wrk-validate.lua';
    }

    public static function parseDurationSeconds(string $duration): float
    {
        if (preg_match('/^(\d+(?:\.\d+)?)(ms|s|m|h)?$/', trim($duration), $matches) !== 1) {
            throw new \InvalidArgumentException("Duration must look like 1500ms, 10s, 2m or 1h, got: {$duration}");
        }

        return (float) $matches[1] * match ($matches[2] ?? 's') {
            'ms' => 0.001,
            'h' => 3600.0,
            'm' => 60.0,
            default => 1.0,
        };
    }

    private static function parseLatencyMs(string $value): ?float
    {
        if (preg_match('/^([\d.]+)(us|ms|s)$/', $value, $matches) !== 1) {
            return null;
        }

        $number = (float) $matches[1];

        return match ($matches[2]) {
            'us' => $number / 1000.0,
            'ms' => $number,
            default => $number * 1000.0,
        };
    }

    /**
     * @return array{fields: array<string, mixed>, warnings: list<string>}
     */
    public static function parse(string $output): array
    {
        $fields = [];
        $warnings = [];

        if (preg_match('/Requests\/sec:\s+([\d.]+)/', $output, $matches) === 1) {
            $fields['requests_per_sec'] = (float) $matches[1];
        }
        if (preg_match('/(\d+) requests in/', $output, $matches) === 1) {
            $fields['requests_completed'] = (int) $matches[1];
        }
        if (preg_match('/^\s*Latency\s+([\d.]+\w+)/m', $output, $matches) === 1) {
            $fields['latency_avg_ms'] = self::parseLatencyMs($matches[1]);
        }
        if (preg_match('/^\s*Latency\s+[\d.]+\w+\s+[\d.]+\w+\s+([\d.]+\w+)/m', $output, $matches) === 1) {
            $fields['latency_max_ms'] = self::parseLatencyMs($matches[1]);
        }
        if (preg_match_all('/^\s+([\d.]+)%\s+([\d.]+\w+)$/m', $output, $percentiles, PREG_SET_ORDER) > 0) {
            foreach ($percentiles as $match) {
                $fields['latency_p' . $match[1] . '_ms'] = self::parseLatencyMs($match[2]);
            }
        }

        $non2xx = 0;
        $socketErrors = 0;

        if (preg_match('/Non-2xx or 3xx responses:\s+(\d+)/', $output, $matches) === 1 && (int) $matches[1] > 0) {
            $non2xx = (int) $matches[1];
            $warnings[] = "non-2xx responses: {$matches[1]}";
            $fields['non_2xx'] = $non2xx;
        }

        if (preg_match('/Socket errors:([^\n]+)/', $output, $matches) === 1) {
            $errors = trim($matches[1]);
            preg_match_all('/(\w+)\s+(\d+)/', $errors, $socketMatches, PREG_SET_ORDER);

            foreach ($socketMatches as $match) {
                $socketErrors += (int) $match[2];
            }

            if ($socketErrors > 0) {
                $warnings[] = "socket errors: {$errors}";
                $fields['socket_errors'] = $errors;
            }
        }

        if (preg_match('/VALIDATION_ERRORS\s+(\d+)/', $output, $matches) === 1 && (int) $matches[1] > 0) {
            $warnings[] = 'response validation errors: ' . $matches[1];
            $fields['validation_errors'] = (int) $matches[1];
        }

        $fields['errors'] = $non2xx + $socketErrors + (int) ($fields['validation_errors'] ?? 0);

        return ['fields' => $fields, 'warnings' => $warnings];
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public static function run(string $url, array $options = []): array
    {
        $mode = (string) ($options['mode'] ?? 'full');
        $mode = $mode === 'quick' ? 'quick' : 'full';
        $roundsOption = $options['rounds'] ?? $options['repeats'] ?? null;
        $rounds = BenchmarkRunner::roundsForMode($mode, $roundsOption !== null ? (int) $roundsOption : null);
        $duration = (string) ($options['duration'] ?? ($mode === 'quick' ? '2s' : '10s'));
        $durationSeconds = self::parseDurationSeconds($duration);
        $defaultWarmup = $mode === 'quick' ? '2s' : '3s';
        $warmup = (string) ($options['warmup'] ?? $defaultWarmup);
        $warmupSeconds = in_array($warmup, ['0', '0s'], true) ? 0.0 : self::parseDurationSeconds($warmup);
        $threads = max(1, (int) ($options['threads'] ?? 2));
        $connections = max(1, (int) ($options['connections'] ?? ($mode === 'quick' ? 50 : 100)));
        $cwd = (string) ($options['cwd'] ?? dirname(__DIR__));
        $expectedBody = (string) ($options['expected_body'] ?? '');
        $beforeRound = $options['before_round'] ?? null;
        $env = ['WRK_EXPECT_BODY' => $expectedBody];
        $warnings = [];
        $lastRaw = null;

        if ($warmupSeconds > 0.0) {
            $warmupCommand = CpuPin::wrap([
                'wrk',
                '-t' . $threads,
                '-c' . $connections,
                '-d' . $warmup,
                '-s' . self::luaScript(),
                $url,
            ], 1);
            $warm = ProcessRunner::run($warmupCommand, $cwd, $warmupSeconds + 30.0, $env);

            if ($warm['exit'] !== 0 && !$warm['timed_out']) {
                $warnings[] = 'warmup: ' . (trim($warm['stderr']) ?: "wrk exited with code {$warm['exit']}");
            }
            $warmParsed = self::parse($warm['stdout']);

            foreach ($warmParsed['warnings'] as $warning) {
                $warnings[] = 'warmup ' . $warning;
            }
        }

        $roundRecords = [];

        for ($round = 0; $round < $rounds; $round++) {
            if (is_callable($beforeRound)) {
                $beforeRound($round);
            }

            $command = CpuPin::wrap([
                'wrk',
                '-t' . $threads,
                '-c' . $connections,
                '-d' . $duration,
                '--latency',
                '-s' . self::luaScript(),
                $url,
            ], 1);
            $result = ProcessRunner::run($command, $cwd, $durationSeconds + 30.0, $env);

            if ($result['exit'] !== 0) {
                throw new \RuntimeException(trim($result['stderr']) ?: "wrk exited with code {$result['exit']}");
            }

            $parsed = self::parse($result['stdout']);
            $lastRaw = $result['stdout'];

            if (($parsed['fields']['requests_per_sec'] ?? null) === null) {
                throw new \RuntimeException('failed to parse wrk output: ' . trim($result['stdout']));
            }

            foreach ($parsed['warnings'] as $warning) {
                $warnings[] = $warning;
            }

            $roundRecords[] = $parsed['fields'];
        }

        $opsValues = array_map(static fn (array $record): float => (float) $record['requests_per_sec'], $roundRecords);
        $summary = Stats::summary($opsValues);
        $medianIndex = (int) floor((count($roundRecords) - 1) * 0.5);
        $sortedRecords = $roundRecords;
        usort($sortedRecords, static fn (array $a, array $b): int => ((float) $a['requests_per_sec']) <=> ((float) $b['requests_per_sec']));
        $medianRecord = $sortedRecords[$medianIndex];
        $fields = [
            'requests_per_sec' => round($summary['median'], 2),
            'ops_per_sec' => round($summary['median'], 2),
            'rounds' => $rounds,
            'repeats' => $rounds,
            'stdev_percent' => round($summary['stdev_percent'], 3),
            'min_ops_per_sec' => round($summary['min'], 2),
            'max_ops_per_sec' => round($summary['max'], 2),
            'round_ops_per_sec' => array_map(static fn (float $value): float => round($value, 2), $opsValues),
            'seconds' => round($durationSeconds * $rounds, 6),
            'requests_completed' => array_sum(array_map(static fn (array $record): int => (int) ($record['requests_completed'] ?? 0), $roundRecords)),
            'errors' => array_sum(array_map(static fn (array $record): int => (int) ($record['errors'] ?? 0), $roundRecords)),
            'non_2xx' => array_sum(array_map(static fn (array $record): int => (int) ($record['non_2xx'] ?? 0), $roundRecords)),
            'validation_errors' => array_sum(array_map(static fn (array $record): int => (int) ($record['validation_errors'] ?? 0), $roundRecords)),
            'warmup' => $warmup,
            'warmup_seconds' => $warmupSeconds,
            'mode' => $mode,
            'quick' => $mode === 'quick',
        ];

        foreach (['latency_avg_ms', 'latency_max_ms', 'latency_p50_ms', 'latency_p75_ms', 'latency_p90_ms', 'latency_p99_ms'] as $field) {
            $values = [];
            foreach ($roundRecords as $record) {
                if (isset($record[$field]) && is_numeric($record[$field])) {
                    $values[] = (float) $record[$field];
                }
            }
            if ($values !== []) {
                $fields[$field] = round(Stats::median($values), 4);
                $fields[$field . '_max'] = round(max($values), 4);
            } elseif (isset($medianRecord[$field])) {
                $fields[$field] = $medianRecord[$field];
            }
        }

        if ($fields['non_2xx'] > 0) {
            $fields['non_2xx'] = max(1, (int) $fields['non_2xx']);
        }
        if ($fields['validation_errors'] > 0) {
            $fields['warnings'] = array_values(array_unique($warnings));
        }
        if ($warnings !== []) {
            $fields['warnings'] = array_values(array_unique($warnings));
        }
        if ($lastRaw !== null) {
            $fields['raw'] = $lastRaw;
        }

        return $fields;
    }
}
