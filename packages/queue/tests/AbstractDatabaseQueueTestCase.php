<?php

declare(strict_types=1);

namespace Renesans\Queue\Tests;

use Renesans\Database\ConnectionInterface;
use Renesans\Database\ConnectionOptions;
use Renesans\Database\ConnectionPool;
use Renesans\Database\Exception\DatabaseException;
use Renesans\Database\Mysql\MysqlDriver;
use Renesans\Database\PoolOptions;
use Renesans\Database\Postgres\PostgresDriver;
use Renesans\Database\Sqlite\SqliteDriver;
use Renesans\Queue\DatabaseQueueDriver;
use Renesans\Queue\QueueOptions;
use Renesans\Queue\QueueSchema;

abstract class AbstractDatabaseQueueTestCase extends QueueTestCase
{
    protected const string DRIVER = '';

    protected ConnectionInterface $connection;

    protected string $tablePrefix;

    protected QueueSchema $schema;

    protected DatabaseQueueDriver $driver;

    /** @var list<ConnectionInterface> */
    private array $connections = [];

    /** @var list<ConnectionPool> */
    private array $pools = [];

    /** @var list<QueueSchema> */
    private array $extraSchemas = [];

    /** @var list<string> */
    private array $tempFiles = [];

    private ?string $sqlitePath = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->connections = [];
        $this->pools = [];
        $this->extraSchemas = [];
        $this->tempFiles = [];
        $this->sqlitePath = null;

        $this->connection = $this->connectDriver(static::DRIVER);
        $this->tablePrefix = 'qu_' . bin2hex(random_bytes(4)) . '_';
        $this->schema = new QueueSchema($this->tablePrefix);
        $this->driver = new DatabaseQueueDriver($this->connection, new QueueOptions(), $this->tablePrefix);
        $schema = $this->schema;
        $connection = $this->connection;
        $this->runCoroutine(static function () use ($schema, $connection): void {
            $schema->create($connection);
        });
    }

    protected function tearDown(): void
    {
        try {
            $schema = $this->schema ?? null;
            $connection = $this->connection ?? null;

            if ($schema !== null && $connection !== null && !$connection->isClosed()) {
                $extraSchemas = $this->extraSchemas;
                $this->runCoroutine(static function () use ($schema, $connection, $extraSchemas): void {
                    foreach ($extraSchemas as $extraSchema) {
                        $extraSchema->drop($connection);
                    }

                    $schema->drop($connection);
                });
            }
        } catch (\Throwable) {
        }

        foreach ($this->pools as $pool) {
            try {
                $this->runCoroutine(static function () use ($pool): void {
                    if (!$pool->isClosed()) {
                        $pool->close();
                    }
                });
            } catch (\Throwable) {
            }
        }

        foreach ($this->connections as $connection) {
            try {
                if (!$connection->isClosed()) {
                    $this->runCoroutine(static function () use ($connection): void {
                        $connection->close();
                    });
                }
            } catch (\Throwable) {
            }
        }

        foreach ($this->tempFiles as $file) {
            foreach ([$file, $file . '-wal', $file . '-shm', $file . '-journal'] as $candidate) {
                if (is_file($candidate)) {
                    @unlink($candidate);
                }
            }
        }

        $this->connections = [];
        $this->pools = [];
        $this->extraSchemas = [];
        $this->tempFiles = [];
        $this->sqlitePath = null;
        parent::tearDown();
    }

    protected function connectDriver(string $driver): ConnectionInterface
    {
        if ($driver === 'sqlite') {
            $path = $this->sqlitePath ??= sys_get_temp_dir() . '/renesans-queue-'
                . bin2hex(random_bytes(8)) . '.sqlite';

            if (!in_array($path, $this->tempFiles, true)) {
                $this->tempFiles[] = $path;
            }

            $connection = (new SqliteDriver())->connect(
                new ConnectionOptions(driver: 'sqlite', database: $path),
                $this->loop,
            );
            $this->connections[] = $connection;

            return $connection;
        }

        $connection = $this->runCoroutine(function () use ($driver): ConnectionInterface {
            $options = $this->connectionOptions($driver);

            try {
                $driverInstance = $driver === 'pgsql' ? new PostgresDriver() : new MysqlDriver();

                return $driverInstance->connect($options, $this->loop);
            } catch (DatabaseException $error) {
                self::markTestSkipped(sprintf(
                    'Database server for %s is not available: %s',
                    $driver,
                    $error->getMessage(),
                ));
            }
        });

        $this->connections[] = $connection;

        return $connection;
    }

    protected function createPool(string $driver): ConnectionPool
    {
        $options = $driver === 'sqlite'
            ? new ConnectionOptions(driver: 'sqlite', database: $this->sqlitePath ?? '')
            : $this->connectionOptions($driver);

        $driverInstance = match ($driver) {
            'sqlite' => new SqliteDriver(),
            'pgsql' => new PostgresDriver(),
            default => new MysqlDriver(),
        };

        $pool = new ConnectionPool(
            $driverInstance,
            $options,
            new PoolOptions(maxConnections: 6, acquireTimeout: 5.0),
            $this->loop,
        );
        $this->pools[] = $pool;

        return $pool;
    }

    protected function createExtraDriver(): DatabaseQueueDriver
    {
        $prefix = 'qx_' . bin2hex(random_bytes(4)) . '_';
        $schema = new QueueSchema($prefix);
        $this->extraSchemas[] = $schema;
        $connection = $this->connection;
        $this->runCoroutine(static function () use ($schema, $connection): void {
            $schema->create($connection);
        });

        return new DatabaseQueueDriver($connection, new QueueOptions(), $prefix);
    }

    private function connectionOptions(string $driver): ConnectionOptions
    {
        if ($driver === 'pgsql') {
            return new ConnectionOptions(
                'pgsql',
                $this->env('POSTGRES_HOST', 'postgres'),
                (int) $this->env('POSTGRES_PORT', '5432'),
                $this->env('POSTGRES_DB', 'renesans'),
                $this->env('POSTGRES_USER', 'renesans'),
                $this->env('POSTGRES_PASSWORD', 'renesans'),
                [
                    'connect_timeout' => 2.0,
                    'request_timeout' => 5.0,
                    'application_name' => 'renesans-queue-tests',
                    'sslmode' => 'disable',
                ],
            );
        }

        return new ConnectionOptions(
            'mysql',
            $this->env('MYSQL_HOST', 'mysql'),
            (int) $this->env('MYSQL_PORT', '3306'),
            $this->env('MYSQL_DATABASE', 'renesans'),
            $this->env('MYSQL_USER', 'renesans'),
            $this->env('MYSQL_PASSWORD', 'renesans'),
            [
                'connect_timeout' => 2.0,
                'request_timeout' => 5.0,
                'sslmode' => 'disable',
                'allow_public_key_retrieval' => true,
            ],
        );
    }

    private function env(string $name, string $default): string
    {
        $value = getenv($name);

        return $value === false || $value === '' ? $default : $value;
    }
}
