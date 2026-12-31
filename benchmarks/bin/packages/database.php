<?php

declare(strict_types=1);

use Renesans\Coroutine\Future;
use Renesans\Database\ConnectionInterface;
use Renesans\Database\ConnectionOptions;
use Renesans\Database\ConnectionPool;
use Renesans\Database\CoroutineRunner;
use Renesans\Database\DriverInterface;
use Renesans\Database\Internal\SqlParameterCompiler;
use Renesans\Database\Mysql\MysqlDriver;
use Renesans\Database\PoolOptions;
use Renesans\Database\Postgres\PostgresDriver;
use Renesans\Database\Sqlite\SqliteDriver;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;

use function Renesans\Coroutine\all;
use function Renesans\Coroutine\async;

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 3) . '/vendor/autoload.php';

ini_set('display_errors', 'stderr');

function benchmarkEnv(string $name, string $default): string
{
    $value = getenv($name);

    return is_string($value) && $value !== '' ? $value : $default;
}

function benchmarkRequiredEnv(string $name): string
{
    $value = getenv($name);

    if (!is_string($value) || $value === '') {
        throw new RuntimeException($name . ' is not configured; set it in .env (openssl rand -hex 32)');
    }

    return $value;
}

final class BenchmarkEmitter
{
    private array $emitted = [];

    public function __construct(
        private readonly string $package,
        private readonly array $names,
    ) {
    }

    public function measure(
        string $name,
        int $ops,
        float $seconds,
        ?float $rttAvgMs,
        ?float $rttP99Ms,
        string $notes,
    ): void {
        $seconds = max($seconds, PHP_FLOAT_EPSILON);
        $this->emitted[$name] = true;
        $payload = \Renesans\Benchmarks\BenchmarkRunner::adapterRecord([
            'benchmark' => $name,
            'package' => $this->package,
            'ops' => $ops,
            'seconds' => round($seconds, 6),
            'ops_per_sec' => round($ops / $seconds, 2),
            'rtt_avg_ms' => $rttAvgMs === null ? null : round($rttAvgMs, 6),
            'rtt_p99_ms' => $rttP99Ms === null ? null : round($rttP99Ms, 6),
            'memory_peak_bytes' => memory_get_peak_usage(true),
            'notes' => $notes,
        ], !empty($GLOBALS['benchQuick']) ? 'quick' : 'full');

        echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), PHP_EOL;
    }

    public function skip(string $name, string $reason): void
    {
        if (isset($this->emitted[$name])) {
            return;
        }

        $this->emitted[$name] = true;
        $payload = [
            'benchmark' => $name,
            'package' => $this->package,
            'skipped' => true,
            'reason' => $reason,
        ];

        echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), PHP_EOL;
    }

    public function skipRemaining(string $reason): void
    {
        foreach ($this->names as $name) {
            $this->skip($name, $reason);
        }
    }
}

final class LatencyRecorder
{
    private array $samples = [];

    public function record(float $milliseconds): void
    {
        $this->samples[] = $milliseconds;
    }

    public function stats(): array
    {
        $count = count($this->samples);

        if ($count === 0) {
            return [null, null];
        }

        $sum = 0.0;

        foreach ($this->samples as $sample) {
            $sum += $sample;
        }

        sort($this->samples, SORT_NUMERIC);
        $index = (int) ceil(0.99 * $count) - 1;
        $index = max(0, min($count - 1, $index));

        return [$sum / $count, $this->samples[$index]];
    }
}

function parseBenchmarkOptions(array $argv): array
{
    $options = [];

    foreach (array_slice($argv, 1) as $arg) {
        if (!str_starts_with($arg, '--')) {
            continue;
        }

        $arg = substr($arg, 2);

        if (str_contains($arg, '=')) {
            [$key, $value] = explode('=', $arg, 2);
            $options[$key] = $value;
            continue;
        }

        $options[$arg] = true;
    }

    return $options;
}

function runInCoroutine(callable $callback): mixed
{
    $loop = new EventLoop();
    Loop::set($loop);

    try {
        return CoroutineRunner::run($callback, $loop);
    } finally {
        Loop::reset();
    }
}

function emitCompilerBenchmarks(BenchmarkEmitter $emitter, bool $quick): void
{
    $ops = $quick ? 20_000 : 100_000;

    $positionalSql = 'select * from users where id = ? and name = ? and active = ? and score > ?';
    $positionalParams = [42, 'benchmark-user', true, 10];
    $namedSql = 'select * from users where id = :id and name = :name and active = :active and score > :score';
    $namedParams = ['id' => 42, 'name' => 'benchmark-user', 'active' => true, 'score' => 10];

    $start = hrtime(true);

    for ($i = 0; $i < $ops; $i++) {
        SqlParameterCompiler::compile($positionalSql, $positionalParams, false);
    }

    $seconds = (hrtime(true) - $start) / 1_000_000_000;
    $emitter->measure(
        'database.compiler_positional',
        $ops,
        $seconds,
        null,
        null,
        'SqlParameterCompiler::compile positional ?, ops=compile calls',
    );

    $start = hrtime(true);

    for ($i = 0; $i < $ops; $i++) {
        SqlParameterCompiler::compile($namedSql, $namedParams, true);
    }

    $seconds = (hrtime(true) - $start) / 1_000_000_000;
    $emitter->measure(
        'database.compiler_named',
        $ops,
        $seconds,
        null,
        null,
        'SqlParameterCompiler::compile named :name to numbered $n, ops=compile calls',
    );
}

function driverBenchmarkNames(string $prefix): array
{
    return [
        $prefix . '.select_by_id',
        $prefix . '.insert',
        $prefix . '.update',
        $prefix . '.delete',
        $prefix . '.tx_batch_insert',
        $prefix . '.pool_select_1',
        $prefix . '.pool_select_by_id',
    ];
}

function driverScenarioConfig(bool $quick): array
{
    $scale = $quick ? 1 : 4;

    return [
        'select' => 300 * $scale,
        'insert' => 200 * $scale,
        'update' => 150 * $scale,
        'delete' => 150 * $scale,
        'batch' => 100 * $scale,
        'pool' => 50 * $scale,
        'pool_concurrency' => 20,
        'pool_max_connections' => 8,
    ];
}

function cleanupSqliteFiles(string $path): void
{
    foreach ([$path, $path . '-wal', $path . '-shm', $path . '-journal'] as $candidate) {
        if (is_file($candidate)) {
            @unlink($candidate);
        }
    }
}

function configureDriverConnection(
    string $prefix,
    BenchmarkEmitter $emitter,
    bool $quick,
    DriverInterface $driver,
    ConnectionOptions $options,
    string $table,
    string $createSql,
    ?string $sqliteFile = null,
): void {
    $names = driverBenchmarkNames($prefix);
    $counts = driverScenarioConfig($quick);

    $pool = null;
    $connection = null;

    try {
        runInCoroutine(function () use (
            $prefix,
            $emitter,
            $driver,
            $options,
            $table,
            $createSql,
            $counts,
            &$pool,
            &$connection,
        ): void {
            $loop = Loop::get();

            try {
                $connection = $driver->connect($options, $loop);
            } catch (\Throwable $error) {
                $reason = 'service unavailable: ' . $error->getMessage();
                $emitter->skipRemaining($reason);
                return;
            }

            $insertSql = 'INSERT INTO ' . $table . ' (id, payload) VALUES (?, ?)';
            $selectSql = 'SELECT id, payload FROM ' . $table . ' WHERE id = ?';
            $updateSql = 'UPDATE ' . $table . ' SET payload = ? WHERE id = ?';
            $deleteSql = 'DELETE FROM ' . $table . ' WHERE id = ?';
            $nextId = 1;

            try {
                $connection->execute($createSql);
                $connection->execute($insertSql, [1, 'seed']);
                $nextId = 2;

                $start = hrtime(true);

                for ($i = 0; $i < $counts['select']; $i++) {
                    $connection->query($selectSql, [1]);
                }

                $seconds = (hrtime(true) - $start) / 1_000_000_000;
                $emitter->measure(
                    $prefix . '.select_by_id',
                    $counts['select'],
                    $seconds,
                    null,
                    null,
                    'single connection, parameterized SELECT by primary key, ops=queries',
                );

                $start = hrtime(true);

                for ($i = 0; $i < $counts['insert']; $i++) {
                    $connection->execute($insertSql, [$nextId, 'benchmark-payload']);
                    $nextId++;
                }

                $seconds = (hrtime(true) - $start) / 1_000_000_000;
                $emitter->measure(
                    $prefix . '.insert',
                    $counts['insert'],
                    $seconds,
                    null,
                    null,
                    'single connection, autocommit parameterized INSERT, ops=statements',
                );

                $start = hrtime(true);

                for ($i = 0; $i < $counts['update']; $i++) {
                    $connection->execute($updateSql, ['updated-payload', 1]);
                }

                $seconds = (hrtime(true) - $start) / 1_000_000_000;
                $emitter->measure(
                    $prefix . '.update',
                    $counts['update'],
                    $seconds,
                    null,
                    null,
                    'single connection, autocommit parameterized UPDATE by primary key, ops=statements',
                );

                $deleteIds = [];

                for ($i = 0; $i < $counts['delete']; $i++) {
                    $connection->execute($insertSql, [$nextId, 'delete-me']);
                    $deleteIds[] = $nextId;
                    $nextId++;
                }

                $start = hrtime(true);

                foreach ($deleteIds as $deleteId) {
                    $connection->execute($deleteSql, [$deleteId]);
                }

                $seconds = (hrtime(true) - $start) / 1_000_000_000;
                $emitter->measure(
                    $prefix . '.delete',
                    $counts['delete'],
                    $seconds,
                    null,
                    null,
                    'single connection, autocommit parameterized DELETE by primary key, ops=statements',
                );

                $start = hrtime(true);
                $connection->beginTransaction();

                for ($i = 0; $i < $counts['batch']; $i++) {
                    $connection->execute($insertSql, [$nextId, 'batch-payload']);
                    $nextId++;
                }

                $connection->commit();
                $seconds = (hrtime(true) - $start) / 1_000_000_000;
                $emitter->measure(
                    $prefix . '.tx_batch_insert',
                    $counts['batch'],
                    $seconds,
                    null,
                    null,
                    'single connection, one transaction with batch INSERTs, ops=statements',
                );

                $pool = new ConnectionPool(
                    $driver,
                    $options,
                    new PoolOptions(
                        maxConnections: $counts['pool_max_connections'],
                        maxIdle: $counts['pool_max_connections'],
                        idleTimeout: 60.0,
                        maxLifetime: 0.0,
                        acquireTimeout: 3.0,
                    ),
                    $loop,
                );

                $warmup = [];

                for ($i = 0; $i < $counts['pool_concurrency']; $i++) {
                    $warmup[] = async(static function () use ($pool): void {
                        $pool->query('SELECT 1');
                    });
                }

                awaitCoroutines($warmup);

                [
                    $seconds,
                    $avg,
                    $p99,
                ] = measurePool($pool, 'SELECT 1', [], $counts['pool_concurrency'], $counts['pool']);
                $emitter->measure(
                    $prefix . '.pool_select_1',
                    $counts['pool_concurrency'] * $counts['pool'],
                    $seconds,
                    $avg,
                    $p99,
                    'ConnectionPool maxConnections=8, 20 coroutines, SELECT 1, ops=queries, latency is per query including acquire wait',
                );

                [
                    $seconds,
                    $avg,
                    $p99,
                ] = measurePool($pool, $selectSql, [1], $counts['pool_concurrency'], $counts['pool']);
                $emitter->measure(
                    $prefix . '.pool_select_by_id',
                    $counts['pool_concurrency'] * $counts['pool'],
                    $seconds,
                    $avg,
                    $p99,
                    'ConnectionPool maxConnections=8, 20 coroutines, parameterized SELECT by primary key, ops=queries, latency is per query including acquire wait',
                );
            } catch (\Throwable $error) {
                $emitter->skipRemaining('benchmark failed: ' . $error->getMessage());
            } finally {
                if ($pool instanceof ConnectionPool) {
                    try {
                        $pool->close();
                    } catch (\Throwable) {
                    }
                }

                if ($connection instanceof ConnectionInterface) {
                    try {
                        cleanupTable($connection, $driver, $options, $table, $loop);
                    } catch (\Throwable) {
                    }
                }

                if ($connection instanceof ConnectionInterface) {
                    try {
                        $connection->close();
                    } catch (\Throwable) {
                    }
                }

            }
        });
    } finally {
        if ($sqliteFile !== null) {
            cleanupSqliteFiles($sqliteFile);
        }
    }
}

function awaitCoroutines(array $futures): void
{
    $future = all($futures);
    $future->await();
}

function measurePool(ConnectionPool $pool, string $sql, array $params, int $concurrency, int $opsPerCoroutine): array
{
    $recorder = new LatencyRecorder();
    $futures = [];
    $start = hrtime(true);

    for ($worker = 0; $worker < $concurrency; $worker++) {
        $futures[] = async(static function () use ($pool, $sql, $params, $opsPerCoroutine, $recorder): void {
            for ($i = 0; $i < $opsPerCoroutine; $i++) {
                $queryStart = hrtime(true);
                $pool->query($sql, $params);
                $recorder->record((hrtime(true) - $queryStart) / 1_000_000);
            }
        });
    }

    awaitCoroutines($futures);
    $seconds = (hrtime(true) - $start) / 1_000_000_000;
    [$avg, $p99] = $recorder->stats();

    return [$seconds, $avg, $p99];
}

function cleanupTable(
    ?ConnectionInterface $connection,
    DriverInterface $driver,
    ConnectionOptions $options,
    string $table,
    EventLoop $loop,
): void {
    if ($connection instanceof ConnectionInterface && !$connection->isClosed()) {
        try {
            $connection->execute('DROP TABLE IF EXISTS ' . $table);
            return;
        } catch (\Throwable) {
        }
    }

    $cleanup = null;

    try {
        $cleanup = $driver->connect($options, $loop);
        $cleanup->execute('DROP TABLE IF EXISTS ' . $table);
    } catch (\Throwable) {
    } finally {
        if ($cleanup instanceof ConnectionInterface) {
            try {
                $cleanup->close();
            } catch (\Throwable) {
            }
        }
    }
}

$options = parseBenchmarkOptions($argv);
$quick = isset($options['quick']);
$GLOBALS['benchQuick'] = $quick;

$compilerEmitter = new BenchmarkEmitter(
    'database',
    ['database.compiler_positional', 'database.compiler_named'],
);
emitCompilerBenchmarks($compilerEmitter, $quick);

$postgresEmitter = new BenchmarkEmitter('database-postgres', driverBenchmarkNames('postgres'));
$tableSuffix = bin2hex(random_bytes(6));

try {
    configureDriverConnection(
        'postgres',
        $postgresEmitter,
        $quick,
        new PostgresDriver(),
        new ConnectionOptions(
            'pgsql',
            benchmarkEnv('POSTGRES_HOST', 'postgres'),
            (int) benchmarkEnv('POSTGRES_PORT', '5432'),
            benchmarkEnv('POSTGRES_DB', 'renesans'),
            benchmarkEnv('POSTGRES_USER', 'renesans'),
            benchmarkRequiredEnv('POSTGRES_PASSWORD'),
            [
                'connect_timeout' => 2.0,
                'request_timeout' => 3.0,
                'application_name' => 'renesans-database-bench',
                'sslmode' => 'disable',
            ],
        ),
        'renesans_bench_pg_' . $tableSuffix,
        'CREATE TABLE renesans_bench_pg_' . $tableSuffix . ' (id INTEGER PRIMARY KEY, payload VARCHAR(128) NOT NULL)',
    );
} catch (Throwable $error) {
    $postgresEmitter->skipRemaining('service unavailable: ' . $error->getMessage());
}

$mysqlEmitter = new BenchmarkEmitter('database-mysql', driverBenchmarkNames('mysql'));

try {
    configureDriverConnection(
        'mysql',
        $mysqlEmitter,
        $quick,
        new MysqlDriver(),
        new ConnectionOptions(
            'mysql',
            benchmarkEnv('MYSQL_HOST', 'mysql'),
            (int) benchmarkEnv('MYSQL_PORT', '3306'),
            benchmarkEnv('MYSQL_DATABASE', 'renesans'),
            benchmarkEnv('MYSQL_USER', 'renesans'),
            benchmarkRequiredEnv('MYSQL_PASSWORD'),
            [
                'connect_timeout' => 2.0,
                'request_timeout' => 3.0,
                'sslmode' => 'disable',
                'allow_public_key_retrieval' => true,
            ],
        ),
        'renesans_bench_my_' . $tableSuffix,
        'CREATE TABLE renesans_bench_my_' . $tableSuffix . ' (id BIGINT PRIMARY KEY, payload VARCHAR(128) NOT NULL) ENGINE=InnoDB',
    );
} catch (Throwable $error) {
    $mysqlEmitter->skipRemaining('service unavailable: ' . $error->getMessage());
}

$sqliteFile = sys_get_temp_dir() . '/renesans-bench-sqlite-' . bin2hex(random_bytes(8)) . '.sqlite';
$sqliteEmitter = new BenchmarkEmitter('database-sqlite', driverBenchmarkNames('sqlite'));

try {
    configureDriverConnection(
        'sqlite',
        $sqliteEmitter,
        $quick,
        new SqliteDriver(),
        new ConnectionOptions(
            'sqlite',
            database: $sqliteFile,
            options: [
                'busy_timeout' => 3000,
                'request_timeout' => 3.0,
            ],
        ),
        'renesans_bench_sq_' . $tableSuffix,
        'CREATE TABLE renesans_bench_sq_' . $tableSuffix . ' (id INTEGER PRIMARY KEY, payload TEXT NOT NULL)',
        $sqliteFile,
    );
} finally {
    cleanupSqliteFiles($sqliteFile);
}
