<?php

declare(strict_types=1);

namespace Renesans\Scheduler\Tests;

use PHPUnit\Framework\TestCase;
use Renesans\Coroutine\Future;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Redis\RedisClient;
use Renesans\Redis\RedisOptions;
use Renesans\Redis\RedisPoolOptions;
use Renesans\Testing\ServiceAvailability;
use Time\Duration;

use function Renesans\Coroutine\async;

abstract class SchedulerRedisTestCase extends TestCase
{
    protected EventLoop $loop;

    protected string $keyPrefix = '';

    /** @var list<RedisClient> */
    protected array $clients = [];

    protected function setUp(): void
    {
        $this->loop = new EventLoop();
        Loop::set($this->loop);
        $this->keyPrefix = '';
        ServiceAvailability::requireRedis($this);
        $this->keyPrefix = 'renesans:scheduler:test:' . \bin2hex(\random_bytes(6)) . ':';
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

        if ($this->keyPrefix !== '') {
            try {
                $this->runInCoroutine(function (): void {
                    $client = new RedisClient($this->redisOptions());

                    try {
                        $keys = $client->command('KEYS', $this->keyPrefix . '*');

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
            'client_name' => 'renesans-scheduler-test',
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
    protected function awaitFuture(Future $future, float $timeout = 5.254): mixed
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

    /**
     * @param callable(): mixed $callback
     */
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
