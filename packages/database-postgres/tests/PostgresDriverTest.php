<?php

declare(strict_types=1);

namespace Renesans\Database\Postgres\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Database\ConnectionOptions;
use Renesans\Database\Exception\ConnectionException;
use Renesans\Database\Postgres\PostgresDriver;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Time\Duration;

use function Renesans\Coroutine\async;

final class PostgresDriverTest extends TestCase
{
    #[Test]
    public function returnsPgsqlDriverName(): void
    {
        self::assertSame('pgsql', (new PostgresDriver())->getName());
    }

    #[Test]
    public function requiresCoroutineToConnect(): void
    {
        $this->expectException(\LogicException::class);
        (new PostgresDriver())->connect(new ConnectionOptions('pgsql', database: 'app'));
    }

    #[Test]
    public function rejectsMissingDatabaseName(): void
    {
        $error = $this->insideCoroutine(
            fn () => (new PostgresDriver())->connect(new ConnectionOptions('pgsql', username: 'renesans')),
        );
        self::assertInstanceOf(ConnectionException::class, $error);
        self::assertStringContainsString('database', $error->getMessage());
    }

    #[Test]
    public function rejectsUnsupportedSslModes(): void
    {
        $error = $this->insideCoroutine(
            fn () => (new PostgresDriver())->connect(new ConnectionOptions(
                'pgsql',
                database: 'app',
                username: 'renesans',
                options: ['sslmode' => 'bogus'],
            )),
        );
        self::assertInstanceOf(ConnectionException::class, $error);
        self::assertStringContainsString('bogus', $error->getMessage());
        self::assertStringContainsString('Unsupported PostgreSQL SSL mode', $error->getMessage());
    }

    #[Test]
    public function validatesTlsFilesBeforeConnecting(): void
    {
        $error = $this->insideCoroutine(
            fn () => (new PostgresDriver())->connect(new ConnectionOptions(
                'pgsql',
                database: 'app',
                username: 'renesans',
                options: ['sslmode' => 'verify-full', 'sslrootcert' => '/nonexistent/ca.pem'],
            )),
        );
        self::assertInstanceOf(ConnectionException::class, $error);
        self::assertStringContainsString('root certificate', $error->getMessage());
    }

    #[Test]
    public function rejectsInvalidStatementCacheSize(): void
    {
        foreach ([-1, 'abc', 1.5] as $value) {
            $error = $this->insideCoroutine(
                fn () => (new PostgresDriver())->connect(new ConnectionOptions(
                    'pgsql',
                    database: 'app',
                    username: 'renesans',
                    options: ['statement_cache_size' => $value],
                )),
            );
            self::assertInstanceOf(ConnectionException::class, $error);
            self::assertStringContainsString('statement_cache_size', $error->getMessage());
        }
    }

    private function insideCoroutine(callable $callback): \Throwable
    {
        $loop = new EventLoop();
        Loop::set($loop);

        try {
            $future = async(static function () use ($callback): ?\Throwable {
                try {
                    $callback();
                } catch (\Throwable $error) {
                    return $error;
                }

                return null;
            });
            $deadline = \hrtime(true) + 2_000_000_000;

            while (!$future->isSettled()) {
                $now = \hrtime(true);

                if ($now >= $deadline) {
                    self::fail('Coroutine did not finish in time');
                }

                $loop->runOnce(Duration::fromNanoseconds(\max(1, \min(20_000_000, $deadline - $now))));
            }

            $result = $future->await();

            return $result ?? new \RuntimeException('Expected exception was not thrown');
        } finally {
            Loop::reset();
        }
    }
}
