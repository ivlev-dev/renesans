<?php

declare(strict_types=1);

namespace Renesans\Database\Postgres\Tests;

use PHPUnit\Framework\TestCase;
use Renesans\Database\ConnectionInterface;
use Renesans\Database\ConnectionOptions;
use Renesans\Database\Exception\ConnectionException;
use Renesans\Database\Postgres\PostgresDriver;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Time\Duration;

use function Renesans\Coroutine\async;

abstract class PostgresTestCase extends TestCase
{
    protected EventLoop $loop;

    /** @var list<ConnectionInterface> */
    protected array $connections = [];

    private static ?string $unavailableReason = null;

    protected function setUp(): void
    {
        $this->loop = new EventLoop();
        Loop::set($this->loop);

        if (self::$unavailableReason !== null) {
            $this->markTestSkipped(self::$unavailableReason);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->connections as $connection) {
            try {
                $connection->close();
            } catch (\Throwable) {
            }
        }

        $this->connections = [];
        Loop::reset();
    }

    /**
     * @param array<string, mixed> $overrides
     */
    protected function connectionOptions(array $overrides = []): ConnectionOptions
    {
        return new ConnectionOptions(
            'pgsql',
            self::env('POSTGRES_HOST', 'postgres'),
            (int) self::env('POSTGRES_PORT', '5432'),
            self::env('POSTGRES_DB', 'renesans'),
            self::env('POSTGRES_USER', 'renesans'),
            self::env('POSTGRES_PASSWORD', 'renesans'),
            \array_merge(
                [
                    'connect_timeout' => 2.0,
                    'request_timeout' => 3.0,
                    'application_name' => 'renesans-postgres-tests',
                    'sslmode' => 'disable',
                ],
                $overrides,
            ),
        );
    }

    /**
     * @param array<string, mixed> $overrides
     */
    protected function connect(array $overrides = []): ConnectionInterface
    {
        try {
            $connection = (new PostgresDriver())->connect($this->connectionOptions($overrides));
        } catch (ConnectionException $error) {
            self::$unavailableReason = 'PostgreSQL server is not available: ' . $error->getMessage();
            $this->markTestSkipped(self::$unavailableReason);
            throw $error;
        }

        $this->connections[] = $connection;

        return $connection;
    }

    protected function runCoroutine(callable $callback, float $timeout = 8.0): mixed
    {
        $future = async($callback);
        $deadline = \hrtime(true) + (int) ($timeout * 1_000_000_000);

        while (!$future->isSettled()) {
            $now = \hrtime(true);

            if ($now >= $deadline) {
                $this->fail('Coroutine did not finish in time');
            }

            $remaining = \min(20_000_000, $deadline - $now);
            $this->loop->runOnce(Duration::fromNanoseconds(\max(1, $remaining)));
        }

        return $future->await();
    }

    private static function env(string $name, string $default): string
    {
        $value = \getenv($name);

        return \is_string($value) && $value !== '' ? $value : $default;
    }
}
