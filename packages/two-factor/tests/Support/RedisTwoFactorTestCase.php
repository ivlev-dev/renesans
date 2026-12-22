<?php

declare(strict_types=1);

namespace Renesans\TwoFactor\Tests\Support;

use PHPUnit\Framework\TestCase;
use Renesans\Coroutine\Future;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Redis\RedisClient;
use Renesans\Redis\RedisOptions;
use Time\Duration;

use function Renesans\Coroutine\async;

abstract class RedisTwoFactorTestCase extends TestCase
{
    protected EventLoop $loop;

    protected string $keyPrefix = '';

    /**
     * @var list<RedisClient>
     */
    protected array $clients = [];

    protected function setUp(): void
    {
        $this->loop = new EventLoop();
        Loop::set($this->loop);
        $this->keyPrefix = 'renesans:two_factor:test:' . bin2hex(random_bytes(6)) . ':';
    }

    protected function tearDown(): void
    {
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
                    $client = new RedisClient($this->redisOptions(), null, $this->loop);

                    try {
                        $keys = $client->command('KEYS', $this->keyPrefix . '*');

                        if (is_array($keys) && $keys !== []) {
                            $normalized = [];

                            foreach ($keys as $key) {
                                if (is_string($key) && $key !== '') {
                                    $normalized[] = $key;
                                }
                            }

                            if ($normalized !== []) {
                                $client->del(...$normalized);
                            }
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

    protected function redisOptions(): RedisOptions
    {
        return RedisOptions::fromArray([
            'host' => getenv('REDIS_HOST') ?: 'redis',
            'port' => (int) (getenv('REDIS_PORT') ?: 6379),
            'password' => getenv('REDIS_PASSWORD') ?: '',
            'database' => (int) (getenv('REDIS_DB') ?: 15),
            'client_name' => 'renesans-two-factor-test',
            'tls' => false,
        ]);
    }

    protected function createClient(): RedisClient
    {
        $client = new RedisClient($this->redisOptions(), null, $this->loop);
        $this->clients[] = $client;

        return $client;
    }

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
