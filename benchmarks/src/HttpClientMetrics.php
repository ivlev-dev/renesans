<?php

declare(strict_types=1);

namespace Renesans\Benchmarks;

final class HttpClientMetrics
{
    /**
     * @param list<float> $successfulRtts
     * @return array<string, mixed>
     */
    public static function summarize(array $successfulRtts, float $seconds, int $attempts, int $errors): array
    {
        sort($successfulRtts, SORT_NUMERIC);
        $count = count($successfulRtts);
        $avg = $count > 0 ? array_sum($successfulRtts) / $count : 0.0;
        $p50 = $count > 0 ? $successfulRtts[(int) floor(($count - 1) * 0.50)] : 0.0;
        $p99 = $count > 0 ? $successfulRtts[(int) floor(($count - 1) * 0.99)] : 0.0;

        return [
            'seconds' => round(max($seconds, PHP_FLOAT_EPSILON), 6),
            'ops_per_sec' => round($count / max($seconds, PHP_FLOAT_EPSILON), 2),
            'rtt_avg_ms' => round($avg, 4),
            'rtt_p50_ms' => round($p50, 4),
            'rtt_p99_ms' => round($p99, 4),
            'attempts' => $attempts,
            'successful' => $count,
            'total' => $attempts,
            'errors' => $errors,
        ];
    }

    /**
     * @param list<array<string, mixed>> $records
     * @return array<string, mixed>
     */
    public static function aggregate(array $records, string $mode): array
    {
        if ($records === []) {
            return self::summarize([], 0.0, 0, 1);
        }

        $opsValues = array_map(static fn (array $record): float => (float) ($record['ops_per_sec'] ?? 0.0), $records);
        $summary = Stats::summary($opsValues);
        $totalSeconds = 0.0;
        $attempts = 0;
        $successful = 0;
        $errors = 0;
        $avgValues = [];
        $p50Values = [];
        $p99Values = [];

        foreach ($records as $record) {
            $totalSeconds += (float) ($record['seconds'] ?? 0.0);
            $attempts += (int) ($record['attempts'] ?? $record['total'] ?? 0);
            $successful += (int) ($record['successful'] ?? $record['total'] ?? 0);
            $errors += (int) ($record['errors'] ?? 0);

            if (isset($record['rtt_avg_ms']) && is_numeric($record['rtt_avg_ms'])) {
                $avgValues[] = (float) $record['rtt_avg_ms'];
            }
            if (isset($record['rtt_p50_ms']) && is_numeric($record['rtt_p50_ms'])) {
                $p50Values[] = (float) $record['rtt_p50_ms'];
            }
            if (isset($record['rtt_p99_ms']) && is_numeric($record['rtt_p99_ms'])) {
                $p99Values[] = (float) $record['rtt_p99_ms'];
            }
        }

        $extra = [];

        foreach ($records as $record) {
            foreach ($record as $key => $value) {
                if (
                    in_array($key, ['seconds', 'ops_per_sec', 'attempts', 'successful', 'total', 'errors', 'rtt_avg_ms', 'rtt_p50_ms', 'rtt_p99_ms'], true)
                    || array_key_exists($key, $extra)
                ) {
                    continue;
                }

                if (is_scalar($value) || $value === null) {
                    $extra[$key] = $value;
                }
            }
        }

        return $extra + [
            'seconds' => round($totalSeconds, 6),
            'ops_per_sec' => round($summary['median'], 2),
            'rtt_avg_ms' => round(Stats::median($avgValues), 4),
            'rtt_p50_ms' => round(Stats::median($p50Values), 4),
            'rtt_p99_ms' => round(Stats::median($p99Values), 4),
            'attempts' => $attempts,
            'successful' => $successful,
            'total' => $attempts,
            'errors' => $errors,
            'rounds' => count($records),
            'repeats' => count($records),
            'stdev_percent' => round($summary['stdev_percent'], 3),
            'min_ops_per_sec' => round($summary['min'], 2),
            'max_ops_per_sec' => round($summary['max'], 2),
            'round_ops_per_sec' => array_map(static fn (float $value): float => round($value, 2), $opsValues),
            'mode' => $mode,
            'quick' => $mode === 'quick',
        ];
    }
}
