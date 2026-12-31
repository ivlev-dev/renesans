<?php

declare(strict_types=1);

namespace Renesans\Database\Mysql\Tests;

use PHPUnit\Framework\TestCase;
use Renesans\Database\ConnectionInterface;
use Renesans\Database\ConnectionOptions;
use Renesans\Database\CoroutineRunner;
use Renesans\Database\Exception\ConnectionException;
use Renesans\Database\Mysql\MysqlDriver;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;

abstract class MysqlIntegrationTestCase extends TestCase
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
     * @param array<string, mixed> $options
     */
    protected function connectionOptions(array $options = []): ConnectionOptions
    {
        $baseOptions = [
            'connect_timeout' => 3.0,
            'request_timeout' => 3.0,
            'sslmode' => 'disable',
            'allow_public_key_retrieval' => true,
        ];

        return new ConnectionOptions(
            'mysql',
            $this->env('MYSQL_HOST', 'mysql'),
            (int) $this->env('MYSQL_PORT', '3306'),
            $this->env('MYSQL_DATABASE', 'renesans'),
            $this->env('MYSQL_USER', 'renesans'),
            $this->env('MYSQL_PASSWORD', 'renesans'),
            $options + $baseOptions,
        );
    }

    /**
     * @param array<string, mixed> $options
     */
    protected function connect(array $options = []): ConnectionInterface
    {
        try {
            $connection = (new MysqlDriver())->connect($this->connectionOptions($options), $this->loop);
        } catch (ConnectionException $error) {
            self::$unavailableReason = 'MySQL server is not available: ' . $error->getMessage();
            $this->markTestSkipped(self::$unavailableReason);
        }

        $this->connections[] = $connection;

        return $connection;
    }

    protected function runInCoroutine(callable $callback, float $timeout = 5.0): mixed
    {
        return CoroutineRunner::run($callback, $this->loop);
    }

    protected function env(string $name, string $default): string
    {
        $value = getenv($name);

        if ($value === false || $value === '') {
            return $default;
        }

        return $value;
    }
}
