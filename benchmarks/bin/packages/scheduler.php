<?php

declare(strict_types=1);

use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Redis\RedisClient;
use Renesans\Redis\RedisOptions;
use Renesans\Scheduler\CronExpression;
use Renesans\Scheduler\InMemorySchedulerStore;
use Renesans\Scheduler\RedisSchedulerStore;
use Renesans\Scheduler\Scheduler;
use Renesans\Scheduler\SchedulerOptions;
use Time\Duration;

use function Renesans\Coroutine\async;

ini_set('display_errors', '0');
error_reporting(E_ALL);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 3) . '/vendor/autoload.php';

$quick = in_array('--quick', $argv, true);
$budget = $quick ? 0.12 : 0.4;
$warmup = 100;

$emit = static function (array $record): void {
    echo json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
};

$runBench = static function (string $name, string $package, string $notes, callable $operation) use ($budget, $warmup, $emit): void {
    try {
        for ($i = 0; $i < $warmup; $i++) {
            $operation();
        }

        $ops = 0;
        $elapsedNs = 0;
        $chunk = 32;

        while ($elapsedNs < (int) ($budget * 1_000_000_000)) {
            $start = hrtime(true);

            for ($i = 0; $i < $chunk; $i++) {
                $operation();
            }

            $elapsedNs += hrtime(true) - $start;
            $ops += $chunk;
            $chunk = min($chunk * 2, 8192);
        }

        $seconds = $elapsedNs / 1_000_000_000;
        $emit([
            'benchmark' => $name,
            'package' => $package,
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
            'package' => $package,
            'skipped' => true,
            'reason' => $error::class . ': ' . $error->getMessage(),
            'notes' => $notes,
        ]);
    }
};

$expressions = ['* * * * *', '*/5 * * * *', '0 9 * * 1-5'];
$timestamp = (new DateTimeImmutable('2025-06-16 09:00:00', new DateTimeZone('UTC')))->getTimestamp();

$runBench('cron_parse_and_matches', 'scheduler', 'CronExpression::parse + matches for * * * * *, */5 * * * * and 0 9 * * 1-5', static function () use ($expressions, $timestamp): void {
    foreach ($expressions as $expression) {
        CronExpression::parse($expression)->matches($timestamp);
    }
});

$parsed = [];

foreach ($expressions as $expression) {
    $parsed[] = CronExpression::parse($expression);
}

$runBench('cron_matches', 'scheduler', 'CronExpression::matches repeated for typical expressions', static function () use ($parsed, $timestamp): void {
    foreach ($parsed as $expression) {
        $expression->matches($timestamp);
    }
});

$nextRunExpression = $parsed[1];

$runBench('cron_next_run_after', 'scheduler', 'CronExpression::nextRunAfter for */5 * * * *', static function () use ($nextRunExpression, $timestamp): void {
    $nextRunExpression->nextRunAfter($timestamp);
});

$buildScheduler = static function (int $count, bool $overlapping): array {
    $store = new InMemorySchedulerStore();
    $loop = new EventLoop();
    $scheduler = new Scheduler($store, $loop);
    $dueCount = intdiv($count, 2);

    for ($index = 0; $index < $count; $index++) {
        $due = $index < $dueCount;
        $scheduler->add(
            'task-' . $index,
            $due ? '* * * * *' : '0 0 1 1 *',
            static function (): void {
            },
            null,
            $overlapping && $due,
        );
    }

    return [$scheduler, $dueCount];
};

[$runDueScheduler, $dueTaskCount] = $buildScheduler(100, false);
$runDueCounter = 0;

$runBench('scheduler_run_due_100_tasks', 'scheduler', 'Scheduler::runDue with 100 tasks, 50 due and 50 not due, InMemory store', static function () use ($runDueScheduler, $dueTaskCount, $timestamp, &$runDueCounter): void {
    $runDueCounter++;
    $results = $runDueScheduler->runDue($timestamp + $runDueCounter * 60);

    if (count($results) !== $dueTaskCount) {
        throw new RuntimeException('Unexpected due task count');
    }
});

[$overlapScheduler] = $buildScheduler(20, true);
$overlapCounter = 0;

$runBench('scheduler_run_due_with_overlap_locks', 'scheduler', 'Scheduler::runDue with due tasks using withoutOverlapping locks in InMemory store', static function () use ($overlapScheduler, $timestamp, &$overlapCounter): void {
    $overlapCounter++;
    $overlapScheduler->runDue($timestamp + $overlapCounter * 60);
});

$runBench('scheduler_daemon_single_iteration', 'scheduler', 'Scheduler::daemon single immediate tick with short interval and stop', static function (): void {
    $loop = new EventLoop();
    Loop::set($loop);

    try {
        $scheduler = new Scheduler(new InMemorySchedulerStore(), $loop, null, static fn (): int => 1_750_000_000);
        $scheduler->everyMinute('daemon', static function (): void {
        });
        $scheduler->daemon(new SchedulerOptions(
            tickIntervalSeconds: 0.001,
            maxIterations: 1,
            runImmediately: true,
        ));
    } finally {
        Loop::reset();
    }
});

$redisHost = getenv('REDIS_HOST') ?: 'redis';
$redisPassword = getenv('REDIS_PASSWORD');
$redisSkipReason = !is_string($redisHost) || $redisHost === ''
    ? 'REDIS_HOST is not configured; RedisSchedulerStore is network-bound'
    : (!is_string($redisPassword) || $redisPassword === ''
        ? 'REDIS_PASSWORD is not configured; Redis requires AUTH (set it in .env)'
        : null);

if ($redisSkipReason !== null) {
    $emit([
        'benchmark' => 'redis_scheduler_claim_lock_unlock',
        'package' => 'scheduler',
        'skipped' => true,
        'reason' => $redisSkipReason,
        'notes' => 'Run inside compose network to measure real Redis round-trips',
    ]);
} else {
    $loop = new EventLoop();
    Loop::set($loop);
    $prefix = 'renesans:bench:scheduler:' . bin2hex(random_bytes(4)) . ':';
    $client = new RedisClient(new RedisOptions(
        host: $redisHost,
        port: (int) (getenv('REDIS_PORT') ?: 6379),
        password: (string) $redisPassword,
        database: (int) (getenv('REDIS_DB') ?: 15),
        clientName: 'renesans-scheduler-bench',
        tls: false,
    ), null, $loop);

    $runRedisBench = static function (string $name, string $notes, callable $operation) use ($loop, $budget, $emit): void {
        $redisBudget = min(0.06, $budget);
        $ops = 0;
        $future = async(static function () use ($operation, $redisBudget, &$ops): void {
            $deadline = hrtime(true) + (int) ($redisBudget * 1_000_000_000);

            do {
                $operation();
                $ops++;
            } while (hrtime(true) < $deadline);
        });

        try {
            $deadline = hrtime(true) + (int) (5.0 * 1_000_000_000);

            while (!$future->isSettled()) {
                $remaining = $deadline - hrtime(true);

                if ($remaining <= 0) {
                    throw new RuntimeException('Redis benchmark timed out');
                }

                $loop->runOnce(Duration::fromNanoseconds(max(1, min(10_000_000, $remaining))));
            }

            $future->await();
            $emit([
                'benchmark' => $name,
                'package' => 'scheduler',
                'ops' => $ops,
                'seconds' => $redisBudget,
                'ops_per_sec' => $redisBudget > 0.0 ? $ops / $redisBudget : 0.0,
                'rtt_avg_ms' => null,
                'rtt_p99_ms' => null,
                'memory_peak_bytes' => memory_get_peak_usage(true),
                'notes' => $notes,
            ]);
        } catch (Throwable $error) {
            $emit([
                'benchmark' => $name,
                'package' => 'scheduler',
                'skipped' => true,
                'reason' => $error::class . ': ' . $error->getMessage(),
                'notes' => $notes,
            ]);
        }
    };

    try {
        $store = new RedisSchedulerStore($client, $prefix);
        $claimCounter = 0;
        $baseTimestamp = 1_750_000_000;

        $runRedisBench(
            'redis_scheduler_claim_run',
            'RedisSchedulerStore::claimRun over real Redis (atomic Lua preserved)',
            static function () use ($store, $baseTimestamp, &$claimCounter): void {
                $claimCounter++;
                $store->claimRun('task-' . ($claimCounter & 63), $baseTimestamp + $claimCounter * 60);
            },
        );

        $runRedisBench(
            'redis_scheduler_lock_unlock',
            'RedisSchedulerStore::acquireLock + releaseLock over real Redis (TTL and owner preserved)',
            static function () use ($store): void {
                $store->acquireLock('lock-task', 'owner-bench', 5);
                $store->releaseLock('lock-task', 'owner-bench');
            },
        );
    } catch (Throwable $error) {
        $emit([
            'benchmark' => 'redis_scheduler_setup',
            'package' => 'scheduler',
            'skipped' => true,
            'reason' => $error::class . ': ' . $error->getMessage(),
            'notes' => 'Redis scheduler benchmark setup',
        ]);
    } finally {
        try {
            $cleanup = async(static function () use ($client, $prefix): void {
                $keys = $client->command('KEYS', $prefix . '*');

                if (is_array($keys) && $keys !== []) {
                    $normalized = [];

                    foreach ($keys as $key) {
                        if (is_string($key) && $key !== '') {
                            $normalized[] = $key;
                        }
                    }

                    if ($normalized !== []) {
                        $client->del(...$normalized);
                    }
                }
            });
            $deadline = hrtime(true) + (int) (5.0 * 1_000_000_000);

            while (!$cleanup->isSettled()) {
                $remaining = $deadline - hrtime(true);

                if ($remaining <= 0) {
                    break;
                }

                $loop->runOnce(Duration::fromNanoseconds(max(1, min(10_000_000, $remaining))));
            }

            if ($cleanup->isSettled()) {
                $cleanup->await();
            }
        } catch (Throwable) {
        }

        try {
            $client->close();
        } catch (Throwable) {
        }

        Loop::reset();
    }
}
