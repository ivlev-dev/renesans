<?php

declare(strict_types=1);

namespace Renesans\Auth\Rbac\Tests\Support;

use PHPUnit\Framework\TestCase;
use Renesans\Coroutine\Future;
use Renesans\Database\ConnectionInterface;
use Renesans\Database\ConnectionOptions;
use Renesans\Database\Sqlite\SqliteDriver;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Throwable;
use Time\Duration;

use function Renesans\Coroutine\async;

abstract class RbacDatabaseTestCase extends TestCase
{
    /**
     * @param callable(ConnectionInterface): void $callback
     */
    protected function runSqlite(callable $callback): void
    {
        if (!class_exists(SqliteDriver::class)) {
            self::markTestSkipped('renesans/database-sqlite is not installed.');
        }

        $loop = new EventLoop();
        Loop::set($loop);
        $connection = null;

        try {
            $connection = (new SqliteDriver())->connect(
                new ConnectionOptions(driver: 'sqlite', database: ':memory:'),
                $loop,
            );

            $this->runCoroutine($loop, function () use ($connection, $callback): void {
                try {
                    $callback($connection);
                } finally {
                    if (!$connection->isClosed()) {
                        $connection->close();
                    }
                }
            });
        } finally {
            if ($connection !== null && !$connection->isClosed()) {
                try {
                    $connection->close();
                } catch (Throwable) {
                }
            }

            Loop::reset();
        }
    }

    protected function runCoroutine(EventLoop $loop, callable $callback, float $timeoutSeconds = 10.0): mixed
    {
        /** @var Future<mixed> $future */
        $future = async($callback);
        $deadline = hrtime(true) + (int) ($timeoutSeconds * 1_000_000_000);

        while (!$future->isSettled() || !$loop->isIdle()) {
            $now = hrtime(true);

            if ($now >= $deadline) {
                $this->fail('Coroutine did not finish in time');
            }

            $remaining = min(20_000_000, $deadline - $now);
            $loop->runOnce(Duration::fromNanoseconds(max(1, $remaining)));
        }

        return $future->await();
    }
}
