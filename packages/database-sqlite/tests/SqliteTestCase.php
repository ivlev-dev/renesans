<?php

declare(strict_types=1);

namespace Renesans\Database\Sqlite\Tests;

use PHPUnit\Framework\TestCase;
use Renesans\Coroutine\Future;
use Renesans\Database\ConnectionOptions;
use Renesans\Database\Sqlite\SqliteConnection;
use Renesans\Database\Sqlite\SqliteDriver;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Time\Duration;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\await;

abstract class SqliteTestCase extends TestCase
{
    protected EventLoop $loop;

    /** @var list<string> */
    private array $tempFiles = [];

    /** @var list<SqliteConnection> */
    private array $connections = [];

    protected function setUp(): void
    {
        $this->loop = new EventLoop();
        Loop::set($this->loop);
    }

    protected function tearDown(): void
    {
        foreach ($this->connections as $connection) {
            if (!$connection->isClosed()) {
                $connection->close();
            }
        }

        $this->connections = [];

        foreach ($this->tempFiles as $file) {
            foreach ([$file, $file . '-wal', $file . '-shm', $file . '-journal'] as $candidate) {
                if (\is_file($candidate)) {
                    @\unlink($candidate);
                }
            }
        }

        $this->tempFiles = [];
        Loop::reset();
    }

    protected function createTempDatabasePath(): string
    {
        $path = \sys_get_temp_dir() . '/renesans-sqlite-' . \bin2hex(\random_bytes(8)) . '.sqlite';
        $this->tempFiles[] = $path;

        return $path;
    }

    /**
     * @param array<string, mixed> $options
     */
    protected function connect(string $path = ':memory:', array $options = []): SqliteConnection
    {
        $driver = new SqliteDriver();
        $connection = $driver->connect(
            new ConnectionOptions(driver: 'sqlite', database: $path, options: $options),
            $this->loop,
        );
        $this->assertInstanceOf(SqliteConnection::class, $connection);
        $this->connections[] = $connection;

        return $connection;
    }

    protected function runCoroutine(callable $callback, float $timeoutSeconds = 3.0): mixed
    {
        /** @var Future<mixed> $future */
        $future = async($callback);
        $deadline = \hrtime(true) + (int) ($timeoutSeconds * 1_000_000_000);

        while (!$future->isSettled() || !$this->loop->isIdle()) {
            $now = \hrtime(true);

            if ($now >= $deadline) {
                $this->fail('Coroutine did not finish in time');
            }

            $remaining = \min(20_000_000, $deadline - $now);
            $this->loop->runOnce(Duration::fromNanoseconds(\max(1, $remaining)));
        }

        return await($future);
    }
}
