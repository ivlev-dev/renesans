<?php

declare(strict_types=1);

use Renesans\Coroutine\Channel;
use Renesans\Coroutine\Coroutine;
use Renesans\Coroutine\Deferred;
use Renesans\Coroutine\Future;
use Renesans\Coroutine\Mutex;
use Renesans\Database\ConnectionInterface;
use Renesans\Database\ConnectionOptions;
use Renesans\Database\ConnectionPool;
use Renesans\Database\DriverInterface;
use Renesans\Database\PoolOptions;
use Renesans\Database\Result;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Http\Client\HttpClientOptions;
use Renesans\Http\Client\Internal\Connection as HttpClientConnection;
use Renesans\Http\Client\Internal\ConnectionPool as HttpClientConnectionPool;
use Renesans\Http\Client\Internal\Origin;
use Renesans\Http\Client\Internal\TimeoutManager;
use Renesans\Redis\RedisOptions;
use Renesans\Redis\RedisPool;
use Renesans\Redis\RedisPoolOptions;
use Time\Duration;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

final class BenchFakeConnection implements ConnectionInterface
{
    private bool $closed = false;

    private int $depth = 0;

    public function __construct(
        private readonly int $id,
        private readonly bool $yieldOnQuery = false,
    ) {
    }

    public function query(string $sql, array $params = []): Result
    {
        if ($this->yieldOnQuery) {
            Coroutine::yieldCurrent();
        }

        return new Result([['connection' => $this->id, 'sql' => $sql]], 1, 'id-' . $this->id);
    }

    public function execute(string $sql, array $params = []): Result
    {
        return new Result([], 1, 'id-' . $this->id);
    }

    public function transaction(callable $callback): mixed
    {
        $this->beginTransaction();

        try {
            $result = $callback($this);
            $this->commit();
            return $result;
        } catch (\Throwable $error) {
            $this->rollBack();
            throw $error;
        }
    }

    public function beginTransaction(): void
    {
        $this->depth++;
    }

    public function commit(): void
    {
        $this->depth = max(0, $this->depth - 1);
    }

    public function rollBack(): void
    {
        $this->depth = max(0, $this->depth - 1);
    }

    public function inTransaction(): bool
    {
        return $this->depth > 0;
    }

    public function lastInsertId(): ?string
    {
        return 'id-' . $this->id;
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    public function close(): void
    {
        $this->closed = true;
    }

    public function getDriverName(): string
    {
        return 'bench';
    }
}

final class BenchFakeDriver implements DriverInterface
{
    public int $connectCalls = 0;

    public bool $yieldOnQuery = false;

    private int $nextId = 0;

    public function connect(ConnectionOptions $options, ?EventLoop $loop = null): ConnectionInterface
    {
        $this->connectCalls++;

        return new BenchFakeConnection(++$this->nextId, $this->yieldOnQuery);
    }

    public function getName(): string
    {
        return 'bench';
    }
}

$quick = in_array('--quick', $argv, true);
$filter = null;

foreach ($argv as $argument) {
    if (str_starts_with($argument, '--case=')) {
        $filter = substr($argument, 7);
    }
}

$scale = $quick ? 0.25 : 1.0;
$emit = static function (array $record): void {
    echo json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    flush();
};
$nowNs = static fn(): int => hrtime(true);

function benchDrive(EventLoop $loop, Future $future): mixed
{
    $deadline = hrtime(true) + 30_000_000_000;

    while (!$future->isSettled()) {
        if (hrtime(true) >= $deadline) {
            throw new RuntimeException('Benchmark timed out');
        }

        $loop->runOnce(Duration::fromNanoseconds(1_000_000));
    }

    return $future->await();
}

/**
 * @param array<int, Future<mixed>> $futures
 * @return list<mixed>
 */
function benchDriveAll(EventLoop $loop, array $futures): array
{
    $results = [];

    foreach ($futures as $future) {
        $results[] = benchDrive($loop, $future);
    }

    return $results;
}

$percentile = static function (array $sorted, float $p): float {
    $count = count($sorted);

    if ($count === 0) {
        return 0.0;
    }

    $index = (int) ceil($p * $count) - 1;
    $index = max(0, min($count - 1, $index));

    return $sorted[$index];
};

$gcSnapshot = static function (): array {
    $status = gc_status();

    return [
        'runs' => $status['runs'] ?? 0,
        'collected' => $status['collected'] ?? 0,
        'threshold' => $status['threshold'] ?? 0,
        'roots' => $status['roots'] ?? 0,
    ];
};

$runCase = static function (string $name, callable $operation) use ($emit, $filter, $gcSnapshot, $percentile): void {
    if ($filter !== null && !str_contains($name, $filter)) {
        return;
    }

    gc_collect_cycles();
    $gcBefore = $gcSnapshot();
    $memoryBefore = memory_get_usage(false);
    $memoryRealBefore = memory_get_usage(true);
    memory_reset_peak_usage();
    $wallStart = hrtime(true);

    try {
        $result = $operation();
    } catch (\Throwable $error) {
        $emit([
            'case' => $name,
            'skipped' => true,
            'reason' => $error::class . ': ' . $error->getMessage(),
        ]);

        return;
    }

    $wallNs = hrtime(true) - $wallStart;
    $peak = memory_get_peak_usage(true);
    $samples = $result['samplesNs'] ?? [];
    unset($result['samplesNs']);
    $ops = (int) ($result['ops'] ?? 0);

    if ($samples !== []) {
        sort($samples, SORT_NUMERIC);
    }

    $percentiles = [
        $percentile($samples, 0.5),
        $percentile($samples, 0.95),
        $percentile($samples, 0.99),
        $percentile($samples, 0.999),
        $percentile($samples, 1.0),
    ];
    unset($samples);
    $memoryAfter = memory_get_usage(false);
    gc_collect_cycles();
    $memorySettled = memory_get_usage(false);
    $gcAfter = $gcSnapshot();

    $toMs = static fn(float|int $value): float => round($value / 1_000_000, 4);

    $record = [
        'case' => $name,
        'ops' => $ops,
        'wall_ms' => $toMs($wallNs),
        'ops_per_sec' => $wallNs > 0 ? round($ops / ($wallNs / 1_000_000_000), 1) : 0.0,
        'avg_ms' => $ops > 0 ? $toMs($wallNs / $ops) : 0.0,
        'p50_ms' => $toMs($percentiles[0]),
        'p95_ms' => $toMs($percentiles[1]),
        'p99_ms' => $toMs($percentiles[2]),
        'p999_ms' => $toMs($percentiles[3]),
        'max_ms' => $toMs($percentiles[4]),
        'memory_delta_bytes' => $memoryAfter - $memoryBefore,
        'memory_peak_delta_bytes' => $peak - $memoryRealBefore,
        'memory_settled_delta_bytes' => $memorySettled - $memoryBefore,
        'gc_runs_delta' => $gcAfter['runs'] - $gcBefore['runs'],
        'gc_collected_delta' => $gcAfter['collected'] - $gcBefore['collected'],
        'extra' => $result['extra'] ?? [],
    ];

    $emit($record);
};

$makeEventLoop = static function (): EventLoop {
    $loop = new EventLoop();
    Loop::set($loop);

    return $loop;
};

$runCase('eventloop_queue', static function () use ($makeEventLoop, $nowNs, $scale): array {
    $n = (int) (100_000 * $scale);
    $loop = $makeEventLoop();
    $samples = [];
    $prev = 0;
    $count = 0;

    for ($i = 0; $i < $n; $i++) {
        $loop->queue(static function () use (&$samples, &$prev, &$count, $nowNs): void {
            $now = $nowNs();

            if ($prev !== 0) {
                $samples[] = $now - $prev;
            }

            $prev = $now;
            $count++;
        });
    }

    $loop->run();
    Loop::reset();

    return ['ops' => $count, 'samplesNs' => $samples, 'extra' => ['idle' => $loop->isIdle()]];
});

$runCase('eventloop_defer', static function () use ($makeEventLoop, $nowNs, $scale): array {
    $n = (int) (100_000 * $scale);
    $loop = $makeEventLoop();
    $samples = [];
    $prev = 0;
    $count = 0;

    for ($i = 0; $i < $n; $i++) {
        $loop->defer(static function () use (&$samples, &$prev, &$count, $nowNs): void {
            $now = $nowNs();

            if ($prev !== 0) {
                $samples[] = $now - $prev;
            }

            $prev = $now;
            $count++;
        });
    }

    $loop->run();
    Loop::reset();

    return ['ops' => $count, 'samplesNs' => $samples, 'extra' => ['idle' => $loop->isIdle()]];
});

$runCase('eventloop_defer_with_args', static function () use ($makeEventLoop, $nowNs, $scale): array {
    $n = (int) (100_000 * $scale);
    $loop = $makeEventLoop();
    $samples = [];
    $prev = 0;
    $count = 0;
    $callback = static function (int $value) use (&$samples, &$prev, &$count, $nowNs): void {
        $now = $nowNs();

        if ($prev !== 0) {
            $samples[] = $now - $prev;
        }

        $prev = $now;
        $count += $value > 0 ? 1 : 0;
    };

    for ($i = 1; $i <= $n; $i++) {
        $loop->defer($callback, $i);
    }

    $loop->run();
    Loop::reset();

    return ['ops' => $count, 'samplesNs' => $samples, 'extra' => ['idle' => $loop->isIdle()]];
});

$runCase('eventloop_timers', static function () use ($makeEventLoop, $nowNs, $scale): array {
    $n = (int) (50_000 * $scale);
    $loop = $makeEventLoop();
    $samples = [];
    $scheduled = [];
    $prev = 0;
    $count = 0;

    for ($i = 0; $i < $n; $i++) {
        $scheduled[] = $nowNs();
    }

    for ($i = 0; $i < $n; $i++) {
        $at = $scheduled[$i];
        $scheduled[$i] = 0;
        $loop->delay(0, static function () use (&$samples, &$prev, &$count, $nowNs, $at): void {
            $now = $nowNs();
            $samples[] = $now - $at;

            if ($prev !== 0) {
                $prev = $now;
            }

            $prev = $now;
            $count++;
        });
    }

    unset($scheduled);
    $loop->run();
    Loop::reset();

    return ['ops' => $count, 'samplesNs' => $samples, 'extra' => ['idle' => $loop->isIdle()]];
});

$runCase('eventloop_timers_latency', static function () use ($makeEventLoop, $nowNs, $scale): array {
    $n = (int) (2_000 * $scale);
    $loop = $makeEventLoop();
    $samples = [];
    $now = $nowNs();
    $target = $now + 2_000_000;
    $delay = max(0.0, ($target - $now) / 1_000_000_000);

    for ($i = 0; $i < $n; $i++) {
        $loop->delay($delay, static function () use (&$samples, $target, $nowNs): void {
            $samples[] = max(0, $nowNs() - $target);
        });
    }

    $loop->run();
    Loop::reset();

    return ['ops' => $n, 'samplesNs' => $samples, 'extra' => ['idle' => $loop->isIdle()]];
});

$runCase('eventloop_repeat_interval', static function () use ($makeEventLoop, $nowNs, $scale): array {
    $n = (int) (5_000 * $scale);
    $loop = $makeEventLoop();
    $samples = [];
    $prev = 0;
    $count = 0;
    $timer = null;
    $timer = $loop->repeat(0.0001, static function () use (&$samples, &$prev, &$count, &$timer, $nowNs, $n): void {
        $now = $nowNs();

        if ($prev !== 0) {
            $samples[] = $now - $prev;
        }

        $prev = $now;
        $count++;

        if ($count >= $n) {
            $timer?->cancel();
        }
    });

    $loop->run();
    Loop::reset();

    return ['ops' => $count, 'samplesNs' => $samples];
});

$runCase('eventloop_streams', static function () use ($makeEventLoop, $nowNs, $scale): array {
    $n = (int) (20_000 * $scale);
    $loop = $makeEventLoop();
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

    if ($pair === false) {
        throw new RuntimeException('Failed to create socket pair');
    }

    stream_set_blocking($pair[1], false);
    $payload = str_repeat('x', $n);
    $offset = 0;

    while ($offset < $n) {
        $written = fwrite($pair[1], substr($payload, $offset, 65536));

        if ($written === false || $written === 0) {
            break;
        }

        $offset += $written;
    }

    $samples = [];
    $prev = 0;
    $count = 0;
    $watcher = null;
    $watcher = $loop->onReadable($pair[0], static function () use ($loop, $pair, &$watcher, &$samples, &$prev, &$count, $nowNs, $n): void {
        $chunk = fread($pair[0], 1);

        if ($chunk === '' || $chunk === false) {
            $watcher?->cancel();
            return;
        }

        $now = $nowNs();

        if ($prev !== 0) {
            $samples[] = $now - $prev;
        }

        $prev = $now;
        $count++;

        if ($count >= $n) {
            $watcher?->cancel();
        }
    });

    $loop->run();
    $watcher?->cancel();
    fclose($pair[0]);
    fclose($pair[1]);
    Loop::reset();

    return ['ops' => $count, 'samplesNs' => $samples, 'extra' => ['idle' => $loop->isIdle()]];
});

$runCase('eventloop_signals', static function () use ($makeEventLoop, $nowNs, $scale): array {
    $n = (int) (20_000 * $scale);
    $loop = $makeEventLoop();
    $samples = [];
    $prev = 0;
    $count = 0;
    $watcher = null;
    $watcher = $loop->onSignal(SIGUSR1, static function (int $signal, $w) use (&$samples, &$prev, &$count, &$watcher, $nowNs, $n, $loop): void {
        $now = $nowNs();

        if ($prev !== 0) {
            $samples[] = $now - $prev;
        }

        $prev = $now;
        $count++;

        if ($count >= $n) {
            $watcher?->cancel();
            $loop->stop();
        }
    });
    $pid = getmypid();

    for ($i = 0; $i < $n; $i++) {
        posix_kill($pid, SIGUSR1);
    }

    $loop->run();
    $watcher?->cancel();
    Loop::reset();

    return ['ops' => $count, 'samplesNs' => $samples];
});

$runCase('coroutine_create_complete', static function () use ($makeEventLoop, $nowNs, $scale): array {
    $n = (int) (30_000 * $scale);
    $loop = $makeEventLoop();
    $samples = [];
    $futures = [];

    for ($i = 0; $i < $n; $i++) {
        $at = $nowNs();
        $futures[] = Coroutine::createOn($loop, static function () use (&$samples, $at, $nowNs): int {
            $samples[] = $nowNs() - $at;

            return 1;
        })->getFuture();
    }

    $loop->run();
    $count = count($futures);
    unset($futures);
    Loop::reset();

    return ['ops' => $count, 'samplesNs' => $samples, 'extra' => ['idle' => $loop->isIdle()]];
});

$runCase('coroutine_async_await', static function () use ($makeEventLoop, $nowNs, $scale): array {
    $n = (int) (20_000 * $scale);
    $loop = $makeEventLoop();
    $futures = [];
    $startedAt = $nowNs();
    $samples = [];

    for ($i = 0; $i < $n; $i++) {
        $at = $nowNs();
        $futures[] = Coroutine::createOn($loop, static function () use (&$samples, $at, $nowNs): int {
            $samples[] = $nowNs() - $at;

            return 1;
        })->getFuture();
    }

    $loop->run();
    $sum = 0;

    foreach ($futures as $future) {
        $sum += (int) $future->await();
    }

    unset($futures);
    Loop::reset();

    return ['ops' => $sum, 'samplesNs' => $samples, 'extra' => ['idle' => $loop->isIdle(), 'creation_to_run_ms' => round(($nowNs() - $startedAt) / 1_000_000, 3)]];
});

$runCase('coroutine_yield', static function () use ($makeEventLoop, $nowNs, $scale): array {
    $n = (int) (30_000 * $scale);
    $loop = $makeEventLoop();
    $samples = [];

    $coroutine = Coroutine::createOn($loop, static function () use (&$samples, $nowNs, $n): int {
        $prev = 0;

        for ($i = 0; $i < $n; $i++) {
            Coroutine::yieldCurrent();
            $now = $nowNs();

            if ($prev !== 0) {
                $samples[] = $now - $prev;
            }

            $prev = $now;
        }

        return $n;
    });

    $loop->run();
    $result = $coroutine->getFuture()->await();
    Loop::reset();

    return ['ops' => (int) $result, 'samplesNs' => $samples, 'extra' => ['idle' => $loop->isIdle()]];
});

$runCase('coroutine_future_then', static function () use ($makeEventLoop, $nowNs, $scale): array {
    $n = (int) (10_000 * $scale);
    $loop = $makeEventLoop();
    $samples = [];

    $coroutine = Coroutine::createOn($loop, static function () use (&$samples, $nowNs, $n): int {
        for ($i = 0; $i < $n; $i++) {
            $start = $nowNs();
            $deferred = new Deferred();
            $future = $deferred->getFuture();
            $mapped = $future->map(static fn(int $value): int => $value + 1);
            $deferred->resolve($i);
            $result = $mapped->await();
            $samples[] = $nowNs() - $start;

            if ($result !== $i + 1) {
                return -1;
            }
        }

        return $n;
    });

    $loop->run();
    $result = $coroutine->getFuture()->await();
    Loop::reset();

    return ['ops' => (int) $result, 'samplesNs' => $samples, 'extra' => ['idle' => $loop->isIdle()]];
});

$runCase('coroutine_channel_pingpong', static function () use ($makeEventLoop, $nowNs, $scale): array {
    $n = (int) (10_000 * $scale);
    $loop = $makeEventLoop();
    $requests = new Channel(1);
    $responses = new Channel(1);
    $samples = [];

    $echo = Coroutine::createOn($loop, static function () use ($requests, $responses, $n): int {
        for ($i = 0; $i < $n; $i++) {
            $responses->send($requests->receive());
        }

        return $n;
    });

    $client = Coroutine::createOn($loop, static function () use ($requests, $responses, $n, &$samples, $nowNs): int {
        $matched = 0;
        $prev = 0;

        for ($i = 0; $i < $n; $i++) {
            $requests->send($i);
            $responses->receive();
            $now = $nowNs();

            if ($prev !== 0) {
                $samples[] = $now - $prev;
            }

            $prev = $now;
            $matched++;
        }

        return $matched;
    });

    $loop->run();
    $result = $client->getFuture()->await();
    $echo->getFuture()->await();
    Loop::reset();

    return ['ops' => (int) $result, 'samplesNs' => $samples, 'extra' => ['idle' => $loop->isIdle()]];
});

$runCase('coroutine_mutex_contended', static function () use ($makeEventLoop, $nowNs, $scale): array {
    $workers = 8;
    $iterations = (int) (2_000 * $scale);
    $loop = $makeEventLoop();
    $mutex = new Mutex();
    $samples = [];
    $futures = [];

    for ($w = 0; $w < $workers; $w++) {
        $futures[] = Coroutine::createOn($loop, static function () use ($mutex, $iterations, &$samples, $nowNs): int {
            for ($i = 0; $i < $iterations; $i++) {
                $start = $nowNs();
                $mutex->synchronized(static function () use ($start, &$samples, $nowNs): void {
                    $samples[] = $nowNs() - $start;
                });
            }

            return $iterations;
        })->getFuture();
    }

    $loop->run();
    $total = 0;

    foreach ($futures as $future) {
        $total += (int) $future->await();
    }

    Loop::reset();

    return ['ops' => $total, 'samplesNs' => $samples, 'extra' => ['idle' => $loop->isIdle(), 'workers' => $workers]];
});

$runCase('coroutine_deep_nesting', static function () use ($makeEventLoop, $scale): array {
    $depth = max(100, (int) (1_000 * $scale));
    $loop = $makeEventLoop();
    $builder = null;
    $builder = static function (int $remaining) use (&$builder, $loop): Future {
        return Coroutine::createOn($loop, static function () use (&$builder, $remaining): int {
            if ($remaining <= 0) {
                return 1;
            }

            return (int) $builder($remaining - 1)->await() + 1;
        })->getFuture();
    };

    $root = $builder($depth);
    $loop->run();
    $result = (int) $root->await();
    Loop::reset();

    return ['ops' => $result, 'samplesNs' => [], 'extra' => ['depth' => $depth, 'idle' => $loop->isIdle()]];
});

$runCase('coroutine_gc_cycle_probe', static function () use ($makeEventLoop, $scale): array {
    $n = (int) (10_000 * $scale);
    $loop = $makeEventLoop();
    gc_collect_cycles();

    for ($i = 0; $i < $n; $i++) {
        Coroutine::createOn($loop, static fn(): int => $i);
    }

    $loop->run();
    $memoryAfterRun = memory_get_usage(false);
    $collectableBefore = gc_collect_cycles();
    $memoryAfterCollect = memory_get_usage(false);
    Loop::reset();

    return [
        'ops' => $n,
        'samplesNs' => [],
        'extra' => [
            'collectable_cycles' => $collectableBefore,
            'memory_after_run_bytes' => $memoryAfterRun,
            'memory_after_collect_bytes' => $memoryAfterCollect,
            'released_by_gc_bytes' => $memoryAfterRun - $memoryAfterCollect,
        ],
    ];
});

$runCase('database_pool_query_churn', static function () use ($makeEventLoop, $nowNs, $scale): array {
    $n = (int) (30_000 * $scale);
    $loop = $makeEventLoop();
    $driver = new BenchFakeDriver();
    $pool = new ConnectionPool($driver, new ConnectionOptions('bench', database: 'bench'), new PoolOptions(maxConnections: 4, maxIdle: 4), $loop);
    $samples = [];
    $coroutine = Coroutine::createOn($loop, static function () use ($pool, $n, &$samples, $nowNs): int {
        for ($i = 0; $i < $n; $i++) {
            $start = $nowNs();
            $pool->query('select 1')->scalar();
            $samples[] = $nowNs() - $start;
        }

        return $n;
    });
    $loop->run();
    $result = (int) $coroutine->getFuture()->await();
    $stats = $pool->stats();
    $pool->close();
    Loop::reset();

    return ['ops' => $result, 'samplesNs' => $samples, 'extra' => ['connectCalls' => $driver->connectCalls, 'stats' => $stats, 'idle' => $loop->isIdle()]];
});

$runCase('database_pool_contention', static function () use ($makeEventLoop, $nowNs, $scale): array {
    $workers = 8;
    $iterations = (int) (1_000 * $scale);
    $loop = $makeEventLoop();
    $driver = new BenchFakeDriver();
    $pool = new ConnectionPool($driver, new ConnectionOptions('bench', database: 'bench'), new PoolOptions(maxConnections: 2, maxIdle: 2), $loop);
    $samples = [];
    $futures = [];

    for ($w = 0; $w < $workers; $w++) {
        $futures[] = Coroutine::createOn($loop, static function () use ($pool, $iterations, &$samples, $nowNs): int {
            for ($i = 0; $i < $iterations; $i++) {
                $start = $nowNs();
                $pool->query('select 1')->scalar();
                $samples[] = $nowNs() - $start;
            }

            return $iterations;
        })->getFuture();
    }

    $loop->run();
    $total = 0;

    foreach ($futures as $future) {
        $total += (int) $future->await();
    }

    $stats = $pool->stats();
    $pool->close();
    Loop::reset();

    return ['ops' => $total, 'samplesNs' => $samples, 'extra' => ['connectCalls' => $driver->connectCalls, 'stats' => $stats, 'idle' => $loop->isIdle()]];
});

$runCase('database_pool_suspending_contention', static function () use ($makeEventLoop, $nowNs, $scale): array {
    $workers = 8;
    $iterations = max(20, (int) (400 * $scale));
    $loop = $makeEventLoop();
    $driver = new BenchFakeDriver();
    $driver->yieldOnQuery = true;
    $pool = new ConnectionPool($driver, new ConnectionOptions('bench', database: 'bench'), new PoolOptions(maxConnections: 2, maxIdle: 2), $loop);
    $samples = [];
    $futures = [];

    for ($w = 0; $w < $workers; $w++) {
        $futures[] = Coroutine::createOn($loop, static function () use ($pool, $iterations, &$samples, $nowNs): int {
            for ($i = 0; $i < $iterations; $i++) {
                $start = $nowNs();
                $pool->query('select 1')->scalar();
                $samples[] = $nowNs() - $start;
            }

            return $iterations;
        })->getFuture();
    }

    $loop->run();
    $total = 0;

    foreach ($futures as $future) {
        $total += (int) $future->await();
    }

    $stats = $pool->stats();
    $pool->close();
    Loop::reset();

    return ['ops' => $total, 'samplesNs' => $samples, 'extra' => ['connectCalls' => $driver->connectCalls, 'stats' => $stats, 'idle' => $loop->isIdle()]];
});

$runCase('database_pool_idle_expiry', static function () use ($makeEventLoop, $scale): array {
    $cycles = max(50, (int) (500 * $scale));
    $loop = $makeEventLoop();
    $driver = new BenchFakeDriver();
    $pool = new ConnectionPool($driver, new ConnectionOptions('bench', database: 'bench'), new PoolOptions(maxConnections: 4, maxIdle: 4, idleTimeout: 0.001), $loop);
    $coroutine = Coroutine::createOn($loop, static function () use ($pool, $cycles): int {
        for ($i = 0; $i < $cycles; $i++) {
            $pool->query('select 1')->scalar();
            usleep(2000);
        }

        return $cycles;
    });
    $loop->run();
    $result = (int) $coroutine->getFuture()->await();
    $stats = $pool->stats();
    $pool->close();
    Loop::reset();

    return ['ops' => $result, 'samplesNs' => [], 'extra' => ['connectCalls' => $driver->connectCalls, 'stats' => $stats, 'idle' => $loop->isIdle()]];
});

$runCase('redis_pool_acquire_release_churn', static function () use ($makeEventLoop, $nowNs, $scale): array {
    $n = (int) (20_000 * $scale);
    $loop = $makeEventLoop();
    $pool = new RedisPool(
        RedisOptions::fromArray([
            'host' => getenv('REDIS_HOST') ?: 'redis',
            'port' => (int) (getenv('REDIS_PORT') ?: 6379),
            'password' => getenv('REDIS_PASSWORD') ?: '',
            'database' => (int) (getenv('REDIS_DB') ?: 15),
            'client_name' => 'renesans-jitter-bench',
        ]),
        new RedisPoolOptions(maxConnections: 4, maxIdle: 3, idleTimeout: 60.0),
        $loop,
    );
    $samples = [];
    $coroutine = Coroutine::createOn($loop, static function () use ($pool, $n, &$samples, $nowNs): int {
        $warm = [];

        for ($i = 0; $i < 4; $i++) {
            $warm[] = $pool->acquire();
        }

        foreach ($warm as $connection) {
            $pool->release($connection);
        }

        for ($i = 0; $i < $n; $i++) {
            $start = $nowNs();
            $connection = $pool->acquire();
            $pool->release($connection);
            $samples[] = $nowNs() - $start;
        }

        return $n;
    });
    $result = (int) benchDrive($loop, $coroutine->getFuture());
    $stats = $pool->stats();
    $pool->close();
    Loop::reset();

    return ['ops' => $result, 'samplesNs' => $samples, 'extra' => ['stats' => $stats, 'idle' => $loop->isIdle()]];
});

$runCase('redis_real_ping_sequential', static function () use ($makeEventLoop, $nowNs, $scale): array {
    $n = (int) (300 * $scale);
    $loop = $makeEventLoop();
    $pool = new RedisPool(
        RedisOptions::fromArray([
            'host' => getenv('REDIS_HOST') ?: 'redis',
            'port' => (int) (getenv('REDIS_PORT') ?: 6379),
            'password' => getenv('REDIS_PASSWORD') ?: '',
            'database' => (int) (getenv('REDIS_DB') ?: 15),
            'client_name' => 'renesans-jitter-bench',
        ]),
        new RedisPoolOptions(maxConnections: 2, maxIdle: 2),
        $loop,
    );
    $samples = [];
    $coroutine = Coroutine::createOn($loop, static function () use ($pool, $n, &$samples, $nowNs): int {
        for ($i = 0; $i < $n; $i++) {
            $start = $nowNs();
            $pool->withConnection(static function ($connection): void {
                $connection->command('PING');
            });
            $samples[] = $nowNs() - $start;
        }

        return $n;
    });
    $result = (int) benchDrive($loop, $coroutine->getFuture());
    $pool->close();
    Loop::reset();

    return ['ops' => $result, 'samplesNs' => $samples, 'extra' => ['idle' => $loop->isIdle()]];
});

$runCase('redis_real_ping_concurrent', static function () use ($makeEventLoop, $nowNs, $scale): array {
    $workers = 16;
    $iterations = max(5, (int) (25 * $scale));
    $loop = $makeEventLoop();
    $pool = new RedisPool(
        RedisOptions::fromArray([
            'host' => getenv('REDIS_HOST') ?: 'redis',
            'port' => (int) (getenv('REDIS_PORT') ?: 6379),
            'password' => getenv('REDIS_PASSWORD') ?: '',
            'database' => (int) (getenv('REDIS_DB') ?: 15),
            'client_name' => 'renesans-jitter-bench',
        ]),
        new RedisPoolOptions(maxConnections: 4, maxIdle: 4),
        $loop,
    );
    $samples = [];
    $futures = [];

    for ($w = 0; $w < $workers; $w++) {
        $futures[] = Coroutine::createOn($loop, static function () use ($pool, $iterations, &$samples, $nowNs): int {
            for ($i = 0; $i < $iterations; $i++) {
                $start = $nowNs();
                $pool->withConnection(static function ($connection): void {
                    $connection->command('PING');
                });
                $samples[] = $nowNs() - $start;
            }

            return $iterations;
        })->getFuture();
    }

    $total = 0;

    foreach (benchDriveAll($loop, $futures) as $value) {
        $total += (int) $value;
    }

    $stats = $pool->stats();
    $pool->close();
    Loop::reset();

    return ['ops' => $total, 'samplesNs' => $samples, 'extra' => ['workers' => $workers, 'stats' => $stats, 'idle' => $loop->isIdle()]];
});

$runCase('http_pool_churn', static function () use ($makeEventLoop, $scale): array {
    $n = (int) (20_000 * $scale);
    $loop = $makeEventLoop();
    $options = new HttpClientOptions();
    $pool = new HttpClientConnectionPool($options);
    $origin = new Origin('http', '127.0.0.1', 8080);
    $timeouts = new TimeoutManager($loop);
    $connections = [];
    $builder = new ReflectionMethod(HttpClientConnection::class, '__construct');
    $streams = [];

    for ($i = 0; $i < 8; $i++) {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

        if ($pair === false) {
            throw new RuntimeException('Failed to create socket pair');
        }

        $streams[] = $pair;
        $connection = (new ReflectionClass(HttpClientConnection::class))->newInstanceWithoutConstructor();
        $builder->invoke($connection, $pair[0], $loop, $timeouts);
        $pool->track($connection);
        $connections[] = $connection;
        $pool->release($origin, $connection);
    }

    $samples = [];
    $coroutine = Coroutine::createOn($loop, static function () use ($pool, $origin, $n, &$samples): int {
        for ($i = 0; $i < $n; $i++) {
            $start = hrtime(true);
            $connection = $pool->acquire($origin);

            if ($connection === null) {
                throw new RuntimeException('Expected idle HTTP connection');
            }

            $pool->release($origin, $connection);
            $samples[] = hrtime(true) - $start;
        }

        return $n;
    });
    $result = (int) benchDrive($loop, $coroutine->getFuture());
    $pool->close();
    Loop::reset();

    foreach ($streams as $pair) {
        if (is_resource($pair[0])) {
            fclose($pair[0]);
        }

        if (is_resource($pair[1])) {
            fclose($pair[1]);
        }
    }

    return ['ops' => $result, 'samplesNs' => $samples, 'extra' => ['idle' => $loop->isIdle()]];
});

$runCase('http_pool_max_idle_eviction', static function () use ($makeEventLoop, $scale): array {
    $cycles = max(20, (int) (300 * $scale));
    $loop = $makeEventLoop();
    $options = new HttpClientOptions(maxIdleConnectionsPerOrigin: 8, keepAlive: true);
    $pool = new HttpClientConnectionPool($options);
    $origin = new Origin('http', '127.0.0.1', 8080);
    $timeouts = new TimeoutManager($loop);
    $builder = new ReflectionMethod(HttpClientConnection::class, '__construct');
    $streams = [];
    $samples = [];
    $coroutine = Coroutine::createOn($loop, static function () use ($loop, $pool, $origin, $timeouts, $builder, $cycles, &$streams, &$samples): int {
        for ($i = 0; $i < $cycles; $i++) {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

            if ($pair === false) {
                throw new RuntimeException('Failed to create socket pair');
            }

            $connection = (new ReflectionClass(HttpClientConnection::class))->newInstanceWithoutConstructor();
            $builder->invoke($connection, $pair[0], $loop, $timeouts);
            $pool->track($connection);
            $start = hrtime(true);

            for ($j = 0; $j < 200; $j++) {
                $pool->release($origin, $connection);
                $acquired = $pool->acquire($origin);

                if ($acquired === null) {
                    throw new RuntimeException('Expected HTTP connection');
                }
            }

            $samples[] = hrtime(true) - $start;
            $pool->discard($origin, $connection);

            if (is_resource($pair[0])) {
                fclose($pair[0]);
            }

            if (is_resource($pair[1])) {
                fclose($pair[1]);
            }
        }

        return $cycles;
    });
    $result = (int) benchDrive($loop, $coroutine->getFuture());
    $pool->close();
    Loop::reset();

    return ['ops' => $result, 'samplesNs' => $samples, 'extra' => ['idle' => $loop->isIdle()]];
});
