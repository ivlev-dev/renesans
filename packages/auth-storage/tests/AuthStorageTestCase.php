<?php

declare(strict_types=1);

namespace Renesans\AuthStorage\Tests;

use PHPUnit\Framework\TestCase;
use Renesans\Database\ConnectionInterface;
use Renesans\Database\ConnectionOptions;
use Renesans\Database\CoroutineRunner;
use Renesans\Database\Exception\DatabaseException;
use Renesans\Database\Mysql\MysqlDriver;
use Renesans\Database\Postgres\PostgresDriver;
use Renesans\Database\Sqlite\SqliteDriver;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;

abstract class AuthStorageTestCase extends TestCase
{
    protected EventLoop $loop;

    /**
     * @var list<ConnectionInterface>
     */
    private array $connections = [];

    /**
     * @var list<string>
     */
    private array $tempFiles = [];

    private ?string $sqliteDatabasePath = null;

    protected function setUp(): void
    {
        $this->loop = new EventLoop();
        Loop::set($this->loop);
        $this->connections = [];
        $this->tempFiles = [];
        $this->sqliteDatabasePath = null;
    }

    protected function tearDown(): void
    {
        foreach ($this->connections as $connection) {
            try {
                if (!$connection->isClosed()) {
                    $this->runCoroutine(function () use ($connection): void {
                        if (!$connection->isClosed()) {
                            $connection->close();
                        }
                    });
                }
            } catch (\Throwable) {
            }
        }

        $this->connections = [];

        foreach ($this->tempFiles as $file) {
            foreach ([$file, $file . '-wal', $file . '-shm', $file . '-journal'] as $candidate) {
                if (is_file($candidate)) {
                    @unlink($candidate);
                }
            }
        }

        $this->tempFiles = [];
        $this->sqliteDatabasePath = null;
        Loop::reset();
    }

    protected function runCoroutine(callable $callback): mixed
    {
        return CoroutineRunner::run($callback, $this->loop);
    }

    protected function connectDriver(string $driver): ConnectionInterface
    {
        if ($driver === 'sqlite') {
            $path = $this->sqliteDatabasePath ??= sys_get_temp_dir() . '/renesans-auth-storage-'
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

    protected function connectAnother(string $driver): ConnectionInterface
    {
        return $this->connectDriver($driver);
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
                    'application_name' => 'renesans-auth-storage-tests',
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
            ],
        );
    }

    private function env(string $name, string $default): string
    {
        $value = getenv($name);

        return $value === false || $value === '' ? $default : $value;
    }
}
