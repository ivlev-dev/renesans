<?php

declare(strict_types=1);

namespace Renesans\Benchmarks;

final class BenchmarkRunner
{
    public const DEFAULT_QUICK_ROUNDS = 3;

    public const DEFAULT_FULL_ROUNDS = 5;

    public const DEFAULT_QUICK_BUDGET = 0.12;

    public const DEFAULT_FULL_BUDGET = 0.4;

    public static function modeFromQuick(bool $quick): string
    {
        return $quick ? 'quick' : 'full';
    }

    public static function roundsForMode(string $mode, ?int $rounds = null): int
    {
        if ($rounds !== null) {
            return max(1, $rounds);
        }

        return $mode === 'quick' ? self::DEFAULT_QUICK_ROUNDS : self::DEFAULT_FULL_ROUNDS;
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public static function measure(callable $operation, array $options = []): array
    {
        $mode = (string) ($options['mode'] ?? 'full');
        if ($mode !== 'quick' && $mode !== 'full') {
            $mode = 'full';
        }

        $rounds = self::roundsForMode($mode, isset($options['rounds']) ? (int) $options['rounds'] : null);
        $totalBudget = (float) ($options['budget'] ?? ($mode === 'quick' ? self::DEFAULT_QUICK_BUDGET : self::DEFAULT_FULL_BUDGET));
        $budgetPerRound = max(1.0e-6, $totalBudget / $rounds);
        $warmup = max(0, (int) ($options['warmup'] ?? 100));
        $opsPerIteration = max(1, (int) ($options['ops_per_iteration'] ?? 1));
        $baseChunk = max(1, (int) ($options['chunk'] ?? 16));
        $maxChunk = max($baseChunk, (int) ($options['max_chunk'] ?? 8192));
        $useFactory = (bool) ($options['factory'] ?? false);
        $captureLatency = (bool) ($options['capture_latency'] ?? false);

        $target = $operation;
        if ($useFactory) {
            $resolved = $operation();

            if (!is_callable($resolved)) {
                throw new \RuntimeException('Benchmark factory did not return a callable');
            }

            $target = $resolved;
        }

        $warmupStarted = hrtime(true);
        for ($i = 0; $i < $warmup; $i++) {
            $target($i);
        }
        $warmupSeconds = (hrtime(true) - $warmupStarted) / 1_000_000_000;

        if (function_exists('memory_reset_peak_usage')) {
            memory_reset_peak_usage();
        }
        $memoryBaseline = memory_get_usage();
        $index = 0;
        $roundsOps = [];
        $roundsSeconds = [];
        $latencies = [];
        $totalOps = 0;
        $totalSeconds = 0.0;
        $targetNs = (int) ($budgetPerRound * 1_000_000_000);

        for ($round = 0; $round < $rounds; $round++) {
            $ops = 0;
            $elapsedNs = 0;
            $chunk = $baseChunk;

            while ($elapsedNs < $targetNs) {
                $start = hrtime(true);

                for ($i = 0; $i < $chunk; $i++) {
                    if ($captureLatency) {
                        $opStart = hrtime(true);
                        $target($index++);
                        $latencies[] = (hrtime(true) - $opStart) / 1_000_000;
                    } else {
                        $target($index++);
                    }
                }

                $chunkNs = hrtime(true) - $start;
                $elapsedNs += $chunkNs;
                $ops += $chunk;

                if ($captureLatency) {
                    $chunk = max(1, min($maxChunk, $chunk));
                } else {
                    $perOpNs = max(1, intdiv($chunkNs, $chunk));
                    $chunk = max(1, min($maxChunk, intdiv((int) min(20_000_000, max(2_000_000, $chunkNs)), $perOpNs)));
                }
            }

            $seconds = $elapsedNs / 1_000_000_000;
            $roundsSeconds[] = $seconds;
            $roundsOps[] = $ops * $opsPerIteration;
            $totalOps += $ops * $opsPerIteration;
            $totalSeconds += $seconds;
        }

        $opsPerSecRounds = [];
        for ($i = 0; $i < $rounds; $i++) {
            $opsPerSecRounds[] = $roundsSeconds[$i] > 0.0 ? $roundsOps[$i] / $roundsSeconds[$i] : 0.0;
        }

        $summary = Stats::summary($opsPerSecRounds);
        $memoryPeak = memory_get_peak_usage();
        $rttAvg = $totalOps > 0 ? ($totalSeconds * 1000.0) / $totalOps : null;
        $rttP50 = $captureLatency && $latencies !== [] ? Stats::percentile($latencies, 0.50) : null;
        $rttP99 = $captureLatency && $latencies !== [] ? Stats::percentile($latencies, 0.99) : null;

        return [
            'ops' => $totalOps,
            'seconds' => round($totalSeconds, 6),
            'ops_per_sec' => round($summary['median'], 2),
            'rtt_avg_ms' => $rttAvg === null ? null : round($rttAvg, 6),
            'rtt_p50_ms' => $rttP50 === null ? null : round($rttP50, 4),
            'rtt_p99_ms' => $rttP99 === null ? null : round($rttP99, 4),
            'memory_peak_bytes' => $memoryPeak,
            'baseline_mb' => round($memoryBaseline / 1048576, 2),
            'peak_delta_mb' => round(max(0, $memoryPeak - $memoryBaseline) / 1048576, 2),
            'peak_delta_bytes' => max(0, $memoryPeak - $memoryBaseline),
            'rounds' => $rounds,
            'repeats' => $rounds,
            'stdev_percent' => round($summary['stdev_percent'], 3),
            'min_ops_per_sec' => round($summary['min'], 2),
            'max_ops_per_sec' => round($summary['max'], 2),
            'round_ops_per_sec' => array_map(static fn (float $value): float => round($value, 2), $opsPerSecRounds),
            'warmup_iterations' => $warmup,
            'warmup_seconds' => round($warmupSeconds, 6),
            'mode' => $mode,
            'quick' => $mode === 'quick',
            'budget_seconds' => $totalBudget,
        ];
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public static function packageRecord(
        string $benchmark,
        string $package,
        string $notes,
        callable $operation,
        array $options = [],
    ): array {
        $options['mode'] = $options['mode'] ?? 'full';
        $measured = self::measure($operation, $options);

        return [
            'benchmark' => $benchmark,
            'package' => $package,
            'notes' => $notes,
        ] + $measured;
    }

    /**
     * @param list<array<string, mixed>> $records
     * @return array<string, mixed>
     */
    public static function aggregate(array $records, string $benchmark, string $runtime, string $mode): array
    {
        $complete = array_values(array_filter(
            $records,
            static fn (array $record): bool => ($record['skipped'] ?? false) !== true,
        ));

        if ($complete === []) {
            return ['benchmark' => $benchmark, 'runtime' => $runtime, 'skipped' => true, 'reason' => 'no successful rounds'];
        }

        $values = array_map(static fn (array $record): float => (float) ($record['ops_per_sec'] ?? 0.0), $complete);
        $summary = Stats::summary($values);
        $totalOps = 0;
        $totalSeconds = 0.0;

        foreach ($complete as $record) {
            $totalOps += (int) ($record['ops'] ?? 0);
            $totalSeconds += (float) ($record['seconds'] ?? 0.0);
        }

        $medianIndex = (int) floor((count($complete) - 1) * 0.5);
        $sortedRecords = $complete;
        usort($sortedRecords, static fn (array $a, array $b): int => ((float) ($a['ops_per_sec'] ?? 0.0)) <=> ((float) ($b['ops_per_sec'] ?? 0.0)));
        $base = $sortedRecords[$medianIndex];

        $count = count($complete);

        return [
            'benchmark' => $benchmark,
            'runtime' => $runtime,
            'ops' => $totalOps,
            'seconds' => round($totalSeconds, 6),
            'ops_per_sec' => round($summary['median'], 2),
            'rounds' => $count,
            'repeats' => $count,
            'stdev_percent' => $count >= 2 ? round($summary['stdev_percent'], 3) : null,
            'min_ops_per_sec' => round($summary['min'], 2),
            'max_ops_per_sec' => round($summary['max'], 2),
            'round_ops_per_sec' => array_map(static fn (float $value): float => round($value, 2), $values),
            'mode' => $mode,
            'quick' => $mode === 'quick',
            'repeatable' => $count >= 2,
            'single_run' => $count < 2,
            'synthetic_rounds' => false,
        ] + $base;
    }

    private static function isNumber(mixed $value): bool
    {
        return is_int($value) || is_float($value);
    }

    /**
     * @param array<string, mixed> $record
     * @param list<float> $latenciesMs
     * @param list<float> $measuredRoundsOpsPerSec
     * @return array<string, mixed>
     */
    public static function adapterRecord(
        array $record,
        string $mode,
        array $latenciesMs = [],
        ?int $warmupIterations = null,
        ?float $warmupSeconds = null,
        array $measuredRoundsOpsPerSec = [],
    ): array {
        $mode = $mode === 'quick' ? 'quick' : 'full';
        $values = [];

        foreach ($measuredRoundsOpsPerSec as $value) {
            if (self::isNumber($value)) {
                $float = (float) $value;
                if (is_finite($float) && $float >= 0.0) {
                    $values[] = $float;
                }
            }
        }

        if ($values === []) {
            $opsPerSec = (float) ($record['ops_per_sec'] ?? 0.0);
            if (!is_finite($opsPerSec) || $opsPerSec < 0.0) {
                $opsPerSec = 0.0;
            }

            return $record + [
                'rounds' => 1,
                'repeats' => 1,
                'stdev_percent' => null,
                'min_ops_per_sec' => round($opsPerSec, 2),
                'max_ops_per_sec' => round($opsPerSec, 2),
                'round_ops_per_sec' => [round($opsPerSec, 2)],
                'warmup_iterations' => $warmupIterations ?? 0,
                'warmup_seconds' => $warmupSeconds ?? 0.0,
                'mode' => $mode,
                'quick' => $mode === 'quick',
                'repeatable' => false,
                'single_run' => true,
                'synthetic_rounds' => false,
            ];
        }

        $summary = Stats::summary($values);
        $record['ops_per_sec'] = round($summary['median'], 2);
        $count = count($values);

        return $record + [
            'rounds' => $count,
            'repeats' => $count,
            'stdev_percent' => $count >= 2 ? round($summary['stdev_percent'], 3) : null,
            'min_ops_per_sec' => round($summary['min'], 2),
            'max_ops_per_sec' => round($summary['max'], 2),
            'round_ops_per_sec' => array_map(static fn (float $value): float => round($value, 2), $values),
            'warmup_iterations' => $warmupIterations ?? 0,
            'warmup_seconds' => $warmupSeconds ?? 0.0,
            'mode' => $mode,
            'quick' => $mode === 'quick',
            'repeatable' => $count >= 2,
            'single_run' => $count < 2,
            'synthetic_rounds' => false,
        ];
    }

    /**
     * @param list<float> $latenciesMs
     * @return array{rtt_avg_ms: float|null, rtt_p50_ms: float|null, rtt_p99_ms: float|null}
     */
    public static function latencySummary(array $latenciesMs): array
    {
        if ($latenciesMs === []) {
            return ['rtt_avg_ms' => null, 'rtt_p50_ms' => null, 'rtt_p99_ms' => null];
        }

        return [
            'rtt_avg_ms' => round(Stats::mean($latenciesMs), 4),
            'rtt_p50_ms' => round(Stats::percentile($latenciesMs, 0.50), 4),
            'rtt_p99_ms' => round(Stats::percentile($latenciesMs, 0.99), 4),
        ];
    }
}
