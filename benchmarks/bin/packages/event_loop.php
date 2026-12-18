<?php

declare(strict_types=1);

use Renesans\EventLoop\Internal\TimerQueue;

ini_set('display_errors', '0');
error_reporting(E_ALL);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 3) . '/vendor/autoload.php';

$quick = in_array('--quick', $argv, true);
$budget = $quick ? 0.12 : 0.4;
$warmup = 10;

$emit = static function (array $record): void {
    echo json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
};

$runBench = static function (string $name, string $notes, callable $operation, int $opsPerIteration) use ($budget, $warmup, $emit): void {
    try {
        for ($i = 0; $i < $warmup; $i++) {
            $operation();
        }

        $iterations = 0;
        $elapsedNs = 0;
        $chunk = 1;

        while ($elapsedNs < (int) ($budget * 1_000_000_000)) {
            $start = hrtime(true);

            for ($i = 0; $i < $chunk; $i++) {
                $operation();
            }

            $elapsedNs += hrtime(true) - $start;
            $iterations += $chunk;
            $chunk = min($chunk * 2, 64);
        }

        $seconds = $elapsedNs / 1_000_000_000;
        $ops = $iterations * $opsPerIteration;
        $emit([
            'benchmark' => $name,
            'package' => 'event-loop',
            'ops' => $ops,
            'seconds' => $seconds,
            'ops_per_sec' => $seconds > 0.0 ? $ops / $seconds : 0.0,
            'rtt_avg_ms' => null,
            'rtt_p99_ms' => null,
            'memory_peak_bytes' => memory_get_peak_usage(true),
            'notes' => $notes,
        ]);
    } catch (Throwable $error) {
        $emit([
            'benchmark' => $name,
            'package' => 'event-loop',
            'skipped' => true,
            'reason' => $error::class . ': ' . $error->getMessage(),
            'notes' => $notes,
        ]);
    }
};

$n = 50_000;
$callback = static function (): void {};
$delays = [];

for ($i = 0; $i < $n; $i++) {
    $delays[] = 1_000_000 + (($i * 2654435761) & 0x7FFFFFFF);
}

$runBench(
    'event_loop_timer_schedule_cancel_drain',
    'TimerQueue schedule 50k + cancel 20% + drainDueBatches',
    static function () use ($n, $delays, $callback): void {
        $queue = new TimerQueue();
        $ids = [];

        for ($i = 0; $i < $n; $i++) {
            $ids[] = [$queue->schedule(0, $delays[$i], $callback), $delays[$i]];
        }

        $cancel = intdiv($n, 5);

        for ($i = 0; $i < $cancel; $i++) {
            $queue->cancel($ids[$i][0]);
        }

        $queue->drainDueBatches(PHP_INT_MAX);
    },
    $n * 3,
);
