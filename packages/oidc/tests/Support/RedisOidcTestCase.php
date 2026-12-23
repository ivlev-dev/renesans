<?php

declare(strict_types=1);

namespace Renesans\Oidc\Tests\Support;

use Renesans\Coroutine\Future;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Redis\RedisClient;
use Renesans\Redis\RedisOptions;
use Renesans\Redis\RedisPoolOptions;
use Time\Duration;

use function Renesans\Coroutine\async;

abstract class RedisOidcTestCase extends OidcTestCase
{
    private static ?bool $redisAvailable = null;

    protected EventLoop $loop;

    protected string $redisPrefix = '';

    /** @var list<RedisClient> */
    protected array $clients = [];

    protected function setUp(): void
    {
        if (!self::isRedisAvailable()) {
            $this->markTestSkipped('Redis server is not available');
        }

        $this->loop = new EventLoop();
        Loop::set($this->loop);
        $this->redisPrefix = 'renesans:oidc:test:' . bin2hex(random_bytes(6)) . ':';
    }

    private static function isRedisAvailable(): bool
    {
        if (self::$redisAvailable !== null) {
            return self::$redisAvailable;
        }

        $host = \getenv('REDIS_HOST') ?: 'redis';
        $port = (int) (\getenv('REDIS_PORT') ?: 6379);
        $errno = 0;
        $errstr = '';
        $socket = @\stream_socket_client(
            'tcp://' . $host . ':' . $port,
            $errno,
            $errstr,
            0.5,
        );

        if (\is_resource($socket)) {
            \fclose($socket);
            self::$redisAvailable = true;

            return true;
        }

        self::$redisAvailable = false;

        return false;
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

        if ($this->redisPrefix !== '') {
            try {
                $this->runInCoroutine(function (): void {
                    $client = new RedisClient($this->redisOptions());

                    try {
                        $keys = $client->command('KEYS', $this->redisPrefix . '*');

                        if (\is_array($keys) && $keys !== []) {
                            $client->del(...\array_values(\array_map(
                                static fn (mixed $key): string => (string) $key,
                                $keys,
                            )));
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

    /**
     * @param array<string, mixed> $overrides
     */
    protected function redisOptions(array $overrides = []): RedisOptions
    {
        $config = [
            'host' => \getenv('REDIS_HOST') ?: 'redis',
            'port' => (int) (\getenv('REDIS_PORT') ?: 6379),
            'password' => \getenv('REDIS_PASSWORD') ?: '',
            'database' => (int) (\getenv('REDIS_DB') ?: 15),
            'client_name' => 'renesans-oidc-test',
            'tls' => false,
        ];

        foreach ($overrides as $key => $value) {
            $config[$key] = $value;
        }

        return RedisOptions::fromArray($config);
    }

    protected function createClient(?RedisOptions $options = null, ?RedisPoolOptions $poolOptions = null): RedisClient
    {
        $client = new RedisClient($options ?? $this->redisOptions(), $poolOptions, $this->loop);
        $this->clients[] = $client;

        return $client;
    }

    /**
     * @param Future<mixed> $future
     */
    protected function awaitFuture(Future $future, float $timeout = 5.0): mixed
    {
        $deadline = \hrtime(true) + (int) ($timeout * 1_000_000_000);

        while (!$future->isSettled()) {
            $now = \hrtime(true);

            if ($now >= $deadline) {
                $this->fail('Future was not settled in time');
            }

            $remaining = \min(10_000_000, $deadline - $now);
            $this->loop->runOnce(Duration::fromNanoseconds(\max(1, $remaining)));
        }

        return $future->await();
    }

    protected function runInCoroutine(callable $callback, float $timeout = 5.0): mixed
    {
        return $this->awaitFuture(async($callback), $timeout);
    }

    protected function drainLoop(float $timeout = 2.0): void
    {
        $deadline = \hrtime(true) + (int) ($timeout * 1_000_000_000);

        while (!$this->loop->isIdle()) {
            $now = \hrtime(true);

            if ($now >= $deadline) {
                break;
            }

            $remaining = \min(10_000_000, $deadline - $now);
            $this->loop->runOnce(Duration::fromNanoseconds(\max(1, $remaining)));
        }
    }
}
