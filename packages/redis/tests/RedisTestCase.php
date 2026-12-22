<?php

declare(strict_types=1);

namespace Renesans\Redis\Tests;

use PHPUnit\Framework\TestCase;
use Renesans\Coroutine\Future;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Redis\RedisClient;
use Renesans\Redis\RedisConnection;
use Renesans\Redis\RedisOptions;
use Renesans\Redis\RedisPool;
use Time\Duration;

use function Renesans\Coroutine\async;

abstract class RedisTestCase extends TestCase
{
    private static ?bool $redisAvailable = null;

    protected bool $requiresRedis = true;

    protected EventLoop $loop;

    protected string $keyPrefix = '';

    /** @var list<RedisClient> */
    protected array $clients = [];

    /** @var list<RedisPool> */
    protected array $pools = [];

    /** @var list<RedisConnection> */
    protected array $connections = [];

    protected function setUp(): void
    {
        if ($this->requiresRedis && !self::isRedisAvailable()) {
            $this->markTestSkipped('Redis server is not available');
        }

        $this->loop = new EventLoop();
        Loop::set($this->loop);
        $this->keyPrefix = 'renesans:redis:test:' . bin2hex(random_bytes(6)) . ':';
    }

    protected function tearDown(): void
    {
        if (!isset($this->loop)) {
            return;
        }

        foreach ($this->clients as $client) {
            try {
                $client->close();
            } catch (\Throwable) {
            }
        }

        $this->clients = [];

        foreach ($this->pools as $pool) {
            try {
                $pool->close();
            } catch (\Throwable) {
            }
        }

        $this->pools = [];

        foreach ($this->connections as $connection) {
            try {
                $connection->close();
            } catch (\Throwable) {
            }
        }

        $this->connections = [];

        if ($this->requiresRedis && $this->keyPrefix !== '') {
            try {
                $this->runInCoroutine(function (): void {
                    $client = new RedisClient($this->redisOptions());

                    try {
                        $keys = $client->command('KEYS', $this->keyPrefix . '*');

                        if (is_array($keys) && $keys !== []) {
                            $client->del(...array_values(array_map(static fn (mixed $key): string => (string) $key, $keys)));
                        }
                    } finally {
                        $client->close();
                    }
                });
            } catch (\Throwable) {
            }
        }

        $this->drainLoop();
        Loop::reset();
    }

    protected static function isRedisAvailable(): bool
    {
        if (self::$redisAvailable !== null) {
            return self::$redisAvailable;
        }

        $host = getenv('REDIS_HOST') ?: 'redis';
        $port = (int) (getenv('REDIS_PORT') ?: 6379);
        $address = sprintf('tcp://%s:%d', str_contains($host, ':') ? '[' . $host . ']' : $host, $port);
        $stream = @stream_socket_client($address, $errno, $errstr, 0.25);

        if ($stream === false) {
            self::$redisAvailable = false;

            return false;
        }

        @fclose($stream);
        self::$redisAvailable = true;

        return true;
    }

    /**
     * @param array<string, mixed> $overrides
     */
    protected function redisOptions(array $overrides = []): RedisOptions
    {
        $config = [
            'host' => getenv('REDIS_HOST') ?: 'redis',
            'port' => (int) (getenv('REDIS_PORT') ?: 6379),
            'password' => getenv('REDIS_PASSWORD') ?: '',
            'database' => (int) (getenv('REDIS_DB') ?: 15),
            'client_name' => 'renesans-redis-test',
            'tls' => false,
        ];

        foreach ($overrides as $key => $value) {
            $config[$key] = $value;
        }

        return RedisOptions::fromArray($config);
    }

    protected function key(string $suffix = ''): string
    {
        return $this->keyPrefix . $suffix;
    }

    protected function trackClient(RedisClient $client): RedisClient
    {
        $this->clients[] = $client;

        return $client;
    }

    protected function trackPool(RedisPool $pool): RedisPool
    {
        $this->pools[] = $pool;

        return $pool;
    }

    protected function trackConnection(RedisConnection $connection): RedisConnection
    {
        $this->connections[] = $connection;

        return $connection;
    }

    protected function createClient(?RedisOptions $options = null, ?\Renesans\Redis\RedisPoolOptions $poolOptions = null): RedisClient
    {
        return $this->trackClient(new RedisClient($options ?? $this->redisOptions(), $poolOptions, $this->loop));
    }

    /**
     * @param Future<mixed> $future
     */
    protected function awaitFuture(Future $future, float $timeout = 5.0): mixed
    {
        $deadline = hrtime(true) + (int) ($timeout * 1_000_000_000);

        while (!$future->isSettled()) {
            $now = hrtime(true);

            if ($now >= $deadline) {
                $this->fail('Future was not settled in time');
            }

            $remaining = min(10_000_000, $deadline - $now);
            $this->loop->runOnce(Duration::fromNanoseconds(max(1, $remaining)));
        }

        return $future->await();
    }

    protected function runInCoroutine(callable $callback, float $timeout = 5.0): mixed
    {
        return $this->awaitFuture(async($callback), $timeout);
    }

    protected function pumpUntil(callable $condition, float $timeout = 5.0): void
    {
        $deadline = hrtime(true) + (int) ($timeout * 1_000_000_000);

        while (!$condition()) {
            $now = hrtime(true);

            if ($now >= $deadline) {
                $this->fail('Condition was not satisfied in time');
            }

            $remaining = min(10_000_000, $deadline - $now);
            $this->loop->runOnce(Duration::fromNanoseconds(max(1, $remaining)));
        }
    }

    protected function drainLoop(float $timeout = 2.0): void
    {
        $deadline = hrtime(true) + (int) ($timeout * 1_000_000_000);

        while (!$this->loop->isIdle()) {
            $now = hrtime(true);

            if ($now >= $deadline) {
                break;
            }

            $remaining = min(10_000_000, $deadline - $now);
            $this->loop->runOnce(Duration::fromNanoseconds(max(1, $remaining)));
        }
    }
}
