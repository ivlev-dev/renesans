<?php

declare(strict_types=1);

use Renesans\Database\ConnectionInterface;
use Renesans\Database\ConnectionOptions;
use Renesans\Database\CoroutineRunner;
use Renesans\Database\Mysql\MysqlDriver;
use Renesans\Database\Postgres\PostgresDriver;
use Renesans\Database\Sqlite\SqliteDriver;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Queue\DatabaseQueueDriver;
use Renesans\Queue\DefaultJobSerializer;
use Renesans\Queue\HandlerRegistry;
use Renesans\Queue\InMemoryQueueDriver;
use Renesans\Queue\JobInterface;
use Renesans\Queue\Queue;
use Renesans\Queue\QueueManager;
use Renesans\Queue\QueueMessage;
use Renesans\Queue\QueueOptions;
use Renesans\Queue\QueueSchema;
use Renesans\Queue\RedisQueueDriver;
use Renesans\Queue\Worker;
use Renesans\Redis\RedisClient;
use Renesans\Redis\RedisOptions;
use Renesans\Redis\RedisPoolOptions;

ini_set('display_errors', '0');
error_reporting(E_ALL);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 3) . '/vendor/autoload.php';

function benchmarkRequiredEnv(string $name): string
{
    $value = getenv($name);

    if (!is_string($value) || $value === '') {
        throw new RuntimeException($name . ' is not configured; set it in .env (openssl rand -hex 32)');
    }

    return $value;
}

$quick = in_array('--quick', $argv, true);
$budget = $quick ? 0.12 : 0.4;
$warmup = 100;

$emit = static function (array $record): void {
    echo json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
};

$emitSkipped = static function (string $name, string $package, string $notes, string $reason) use ($emit): void {
    $emit([
        'benchmark' => $name,
        'package' => $package,
        'skipped' => true,
        'reason' => $reason,
        'notes' => $notes,
    ]);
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
        $emitSkipped($name, $package, $notes, $error::class . ': ' . $error->getMessage());
    }
};

final class BenchQueueJob implements JobInterface
{
    private readonly array $payload;

    public function __construct(array $payload = ['value' => 1])
    {
        $this->payload = $payload;
    }

    public function payload(): array
    {
        return $this->payload;
    }

    public function handle(): mixed
    {
        return null;
    }
}

$message = static fn (string $id, int $availableAt = 1000): QueueMessage => new QueueMessage(
    id: $id,
    queue: 'bench',
    jobClass: 'bench.job',
    payload: ['value' => 1, 'name' => 'benchmark'],
    availableAt: $availableAt,
    createdAt: 1000,
);

$inMemory = new InMemoryQueueDriver();
$memorySeq = 0;

$runBench('queue_inmemory_push_reserve_ack', 'queue', 'ops=jobs; push+reserve+ack cycle, FIFO queue with unique ids', static function () use ($inMemory, $message, &$memorySeq): void {
    $id = 'mem-' . (++$memorySeq);
    $inMemory->push($message($id));
    $reserved = $inMemory->reserve('bench', 1000, 30);

    if ($reserved === null) {
        throw new RuntimeException('InMemory reserve failed');
    }

    $inMemory->ack($reserved->message);
});

$runBench('queue_inmemory_release_retry', 'queue', 'ops=jobs; push+reserve+release(delay 5)+reserve at available+ack', static function () use ($inMemory, $message, &$memorySeq): void {
    $id = 'mem-' . (++$memorySeq);
    $inMemory->push($message($id));
    $first = $inMemory->reserve('bench', 1000, 30);

    if ($first === null) {
        throw new RuntimeException('InMemory reserve failed');
    }

    $inMemory->release($first->message, 5, 1000);
    $second = $inMemory->reserve('bench', 1005, 30);

    if ($second === null) {
        throw new RuntimeException('InMemory delayed reserve failed');
    }

    $inMemory->ack($second->message);
});

$serializer = new DefaultJobSerializer();
$serializerMessage = $message('serializer-job', 1010);

$runBench('queue_serializer_roundtrip', 'queue', 'ops=messages; DefaultJobSerializer encode+decode', static function () use ($serializer, $serializerMessage): void {
    $encoded = $serializer->encode($serializerMessage);
    $serializer->decode($encoded);
});

$runBench('queue_serializer_payload_roundtrip', 'queue', 'ops=payloads; DefaultJobSerializer encodePayload+decodePayload', static function () use ($serializer): void {
    $encoded = $serializer->encodePayload(['to' => 'user@example.com', 'nested' => ['a' => 1, 'b' => [1, 2, 3]]]);
    $serializer->decodePayload($encoded);
});

$schema = new QueueSchema();

$runBench('queue_schema_to_sql', 'queue', 'ops=driver builds; toSql+statements for sqlite, pgsql, mysql', static function () use ($schema): void {
    $schema->toSql('sqlite');
    $schema->statements('pgsql');
    $schema->toSql('mysql');
});

$registry = new HandlerRegistry();
$registry->register('bench.job', static function (array $payload, QueueMessage $message): void {
});
$manager = new QueueManager(
    drivers: ['memory' => new InMemoryQueueDriver()],
    resolver: $registry,
    defaultDriver: 'memory',
);
$managerSeq = 0;

$runBench('queue_manager_dispatch', 'queue', 'ops=dispatches; QueueManager::dispatch JobInterface via memory driver + clear', static function () use ($manager, &$managerSeq): void {
    $manager->dispatch(new BenchQueueJob(['value' => ++$managerSeq]));
    $manager->clear('default');
});

$workerMemory = new InMemoryQueueDriver();
$workerMemoryRegistry = new HandlerRegistry();
$workerMemoryRegistry->register('bench.job', static function (array $payload, QueueMessage $message): void {
});
$workerMemoryQueue = new Queue($workerMemory, $workerMemoryRegistry);
$workerMemoryWorker = new Worker($workerMemory, $workerMemoryRegistry);
$workerMemoryJobs = 8;

$runBench('queue_worker_inmemory', 'queue', 'ops=cycles; push 8 jobs then Worker::run(maxJobs=8)', static function () use ($workerMemoryQueue, $workerMemoryWorker, $workerMemoryJobs): void {
    for ($i = 0; $i < $workerMemoryJobs; $i++) {
        $workerMemoryQueue->push('bench.job', ['index' => $i], 'worker');
    }

    $handled = $workerMemoryWorker->run('worker', $workerMemoryJobs, 0.0);

    if ($handled !== $workerMemoryJobs) {
        throw new RuntimeException('Worker processed unexpected job count: ' . $handled);
    }
});

$redisPrefix = 'renesans:bench:queue:' . bin2hex(random_bytes(8)) . ':';
$redisNames = [
    'queue_redis_push_reserve_ack',
    'queue_redis_release_retry',
    'queue_redis_delayed_visibility',
    'queue_worker_redis',
];
$redisConfigured = false;

try {
    $redisLoop = new EventLoop();
    Loop::set($redisLoop);
    $redisOptions = RedisOptions::fromArray([
        'host' => getenv('REDIS_HOST') ?: 'redis',
        'port' => (int) (getenv('REDIS_PORT') ?: 6379),
        'password' => benchmarkRequiredEnv('REDIS_PASSWORD'),
        'database' => (int) (getenv('REDIS_DB') ?: 15),
        'client_name' => 'renesans-bench-queue',
        'tls' => false,
    ]);
    $redisClient = new RedisClient($redisOptions, new RedisPoolOptions(maxConnections: 4, acquireTimeout: 3.0), $redisLoop);
    $redisConfigured = true;
    $redisSeq = 0;

    CoroutineRunner::run(function () use (
        $redisClient,
        $redisPrefix,
        $message,
        $runBench,
        &$redisSeq,
        $registry,
        $workerMemoryJobs,
    ): void {
        $driver = new RedisQueueDriver($redisClient, new QueueOptions(), $redisPrefix);

        try {
            $runBench('queue_redis_push_reserve_ack', 'queue', 'ops=jobs; push+reserve+ack cycle on real Redis', static function () use ($driver, $message, &$redisSeq): void {
                $id = 'redis-' . (++$redisSeq);
                $driver->push($message($id, 1000));
                $reserved = $driver->reserve('bench', 1000, 30);

                if ($reserved === null) {
                    throw new RuntimeException('Redis reserve failed');
                }

                $driver->ack($reserved->message);
            });

            $runBench('queue_redis_release_retry', 'queue', 'ops=jobs; push+reserve+release(delay 5)+reserve at available+ack', static function () use ($driver, $message, &$redisSeq): void {
                $id = 'redis-' . (++$redisSeq);
                $driver->push($message($id, 1000));
                $first = $driver->reserve('bench', 1000, 30);

                if ($first === null) {
                    throw new RuntimeException('Redis reserve failed');
                }

                $driver->release($first->message, 5, 1000);
                $second = $driver->reserve('bench', 1005, 30);

                if ($second === null) {
                    throw new RuntimeException('Redis delayed reserve failed');
                }

                $driver->ack($second->message);
            });

            $runBench('queue_redis_delayed_visibility', 'queue', 'ops=jobs; push delayed, reserve at available, reserve after visibility expiry, ack', static function () use ($driver, $message, &$redisSeq): void {
                $id = 'redis-' . (++$redisSeq);
                $driver->push($message($id, 1010));
                $first = $driver->reserve('bench', 1010, 5);

                if ($first === null) {
                    throw new RuntimeException('Redis delayed reserve failed');
                }

                $second = $driver->reserve('bench', 1015, 5);

                if ($second === null) {
                    throw new RuntimeException('Redis visibility reserve failed');
                }

                $driver->ack($second->message);
            });

            $redisQueue = new Queue($driver, $registry);
            $redisWorker = new Worker($driver, $registry);

            $runBench('queue_worker_redis', 'queue', 'ops=cycles; push 8 jobs then Worker::run(maxJobs=8) on real Redis', static function () use ($redisQueue, $redisWorker, $workerMemoryJobs): void {
                for ($i = 0; $i < $workerMemoryJobs; $i++) {
                    $redisQueue->push('bench.job', ['index' => $i], 'worker');
                }

                $handled = $redisWorker->run('worker', $workerMemoryJobs, 0.0);

                if ($handled !== $workerMemoryJobs) {
                    throw new RuntimeException('Redis worker processed unexpected job count: ' . $handled);
                }
            });
        } finally {
            $keys = $redisClient->command('KEYS', $redisPrefix . '*');

            if (is_array($keys) && $keys !== []) {
                foreach (array_chunk(array_values(array_map(static fn (mixed $key): string => (string) $key, $keys)), 500) as $chunk) {
                    $redisClient->del(...$chunk);
                }
            }
        }
    }, $redisLoop);
    $redisClient->close();
} catch (Throwable $error) {
    foreach ($redisNames as $redisName) {
        $emitSkipped($redisName, 'queue', 'Redis queue benchmark', $error::class . ': ' . $error->getMessage());
    }
} finally {
    if ($redisConfigured) {
        Loop::reset();
    }
}

$databaseScenarios = [
    [
        'label' => 'sqlite',
        'names' => ['queue_sqlite_push_reserve_ack', 'queue_sqlite_release_retry'],
        'connect' => static function (): ConnectionInterface {
            $path = sys_get_temp_dir() . '/renesans-bench-queue-' . bin2hex(random_bytes(8)) . '.sqlite';
            $GLOBALS['__queue_bench_sqlite_path'] = $path;

            return (new SqliteDriver())->connect(
                new ConnectionOptions(driver: 'sqlite', database: $path, options: ['busy_timeout' => 3000, 'request_timeout' => 3.0]),
                Loop::get(),
            );
        },
        'cleanupPath' => static function (): void {
            $path = $GLOBALS['__queue_bench_sqlite_path'] ?? null;

            if (!is_string($path)) {
                return;
            }

            foreach ([$path, $path . '-wal', $path . '-shm', $path . '-journal'] as $candidate) {
                if (is_file($candidate)) {
                    @unlink($candidate);
                }
            }
        },
    ],
    [
        'label' => 'postgres',
        'names' => ['queue_postgres_push_reserve_ack', 'queue_postgres_release_retry'],
        'connect' => static function (): ConnectionInterface {
            return (new PostgresDriver())->connect(
                new ConnectionOptions(
                    'pgsql',
                    getenv('POSTGRES_HOST') ?: 'postgres',
                    (int) (getenv('POSTGRES_PORT') ?: 5432),
                    getenv('POSTGRES_DB') ?: 'renesans',
                    getenv('POSTGRES_USER') ?: 'renesans',
                    benchmarkRequiredEnv('POSTGRES_PASSWORD'),
                    [
                        'connect_timeout' => 2.0,
                        'request_timeout' => 5.0,
                        'application_name' => 'renesans-queue-bench',
                        'sslmode' => 'disable',
                    ],
                ),
                Loop::get(),
            );
        },
    ],
    [
        'label' => 'mysql',
        'names' => ['queue_mysql_push_reserve_ack', 'queue_mysql_release_retry'],
        'connect' => static function (): ConnectionInterface {
            return (new MysqlDriver())->connect(
                new ConnectionOptions(
                    'mysql',
                    getenv('MYSQL_HOST') ?: 'mysql',
                    (int) (getenv('MYSQL_PORT') ?: 3306),
                    getenv('MYSQL_DATABASE') ?: 'renesans',
                    getenv('MYSQL_USER') ?: 'renesans',
                    benchmarkRequiredEnv('MYSQL_PASSWORD'),
                    [
                        'connect_timeout' => 2.0,
                        'request_timeout' => 5.0,
                        'sslmode' => 'disable',
                    ],
                ),
                Loop::get(),
            );
        },
    ],
];

foreach ($databaseScenarios as $scenario) {
    $label = $scenario['label'];
    $names = $scenario['names'];
    $tablePrefix = 'qb_' . bin2hex(random_bytes(4)) . '_';
    $dbSeq = 0;

    try {
        $dbLoop = new EventLoop();
        Loop::set($dbLoop);

        CoroutineRunner::run(function () use ($scenario, $label, $names, $tablePrefix, $message, $runBench, &$dbSeq, $emitSkipped): void {
            $connection = null;
            $schema = null;

            try {
                $connection = ($scenario['connect'])();
                $schema = new QueueSchema($tablePrefix);
                $schema->create($connection);
                $driver = new DatabaseQueueDriver($connection, new QueueOptions(), $tablePrefix);

                $runBench($names[0], 'queue', 'ops=jobs; ' . $label . ' push+reserve+ack cycle', static function () use ($driver, $message, &$dbSeq): void {
                    $id = 'db-' . (++$dbSeq);
                    $driver->push($message($id, 1000));
                    $reserved = $driver->reserve('bench', 1000, 30);

                    if ($reserved === null) {
                        throw new RuntimeException('Database reserve failed');
                    }

                    $driver->ack($reserved->message);
                });

                $runBench($names[1], 'queue', 'ops=jobs; ' . $label . ' push+reserve+release(delay 5)+reserve at available+ack', static function () use ($driver, $message, &$dbSeq): void {
                    $id = 'db-' . (++$dbSeq);
                    $driver->push($message($id, 1000));
                    $first = $driver->reserve('bench', 1000, 30);

                    if ($first === null) {
                        throw new RuntimeException('Database reserve failed');
                    }

                    $driver->release($first->message, 5, 1000);
                    $second = $driver->reserve('bench', 1005, 30);

                    if ($second === null) {
                        throw new RuntimeException('Database delayed reserve failed');
                    }

                    $driver->ack($second->message);
                });
            } catch (Throwable $error) {
                foreach ($names as $name) {
                    $emitSkipped($name, 'queue', $label . ' database queue benchmark', $error::class . ': ' . $error->getMessage());
                }
            } finally {
                if ($connection instanceof ConnectionInterface && $schema instanceof QueueSchema && !$connection->isClosed()) {
                    try {
                        $schema->drop($connection);
                    } catch (Throwable) {
                    }
                }

                if ($connection instanceof ConnectionInterface && !$connection->isClosed()) {
                    try {
                        $connection->close();
                    } catch (Throwable) {
                    }
                }
            }
        }, $dbLoop);
    } catch (Throwable $error) {
        foreach ($names as $name) {
            $emitSkipped($name, 'queue', $label . ' database queue benchmark', $error::class . ': ' . $error->getMessage());
        }
    } finally {
        Loop::reset();

        if (isset($scenario['cleanupPath'])) {
            ($scenario['cleanupPath'])();
        }
    }
}
