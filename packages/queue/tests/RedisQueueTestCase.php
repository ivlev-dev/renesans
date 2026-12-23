<?php

declare(strict_types=1);

namespace Renesans\Queue\Tests;

use Renesans\EventLoop\Loop;
use Renesans\Queue\DefaultJobSerializer;
use Renesans\Queue\QueueOptions;
use Renesans\Queue\RedisQueueDriver;
use Renesans\Redis\RedisClient;
use Renesans\Redis\RedisOptions;
use Renesans\Redis\RedisPoolOptions;

abstract class RedisQueueTestCase extends QueueTestCase
{
    protected string $keyPrefix;

    /** @var list<RedisClient> */
    private array $clients = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->keyPrefix = 'renesans:queue:test:' . bin2hex(random_bytes(6)) . ':';
    }

    protected function tearDown(): void
    {
        if ($this->keyPrefix !== '') {
            try {
                $client = new RedisClient($this->redisOptions(), new RedisPoolOptions(maxConnections: 1), $this->loop);

                try {
                    $this->runCoroutine(function () use ($client): void {
                        $keys = $client->command('KEYS', $this->keyPrefix . '*');

                        if (is_array($keys) && $keys !== []) {
                            $values = array_values(array_map(static fn (mixed $key): string => (string) $key, $keys));
                            $client->del(...$values);
                        }
                    });
                } finally {
                    $client->close();
                }
            } catch (\Throwable) {
            }
        }

        foreach ($this->clients as $client) {
            try {
                $client->close();
            } catch (\Throwable) {
            }
        }

        $this->clients = [];
        parent::tearDown();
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
            'client_name' => 'renesans-queue-test',
            'tls' => false,
        ];

        foreach ($overrides as $key => $value) {
            $config[$key] = $value;
        }

        return RedisOptions::fromArray($config);
    }

    protected function createClient(): RedisClient
    {
        $client = new RedisClient(
            $this->redisOptions(),
            new RedisPoolOptions(maxConnections: 8, acquireTimeout: 5.0),
            $this->loop,
        );
        $this->clients[] = $client;

        return $client;
    }

    protected function createDriver(
        ?RedisClient $client = null,
        ?QueueOptions $options = null,
        ?string $prefix = null,
        ?int $ttl = null,
    ): RedisQueueDriver {
        return new RedisQueueDriver(
            $client ?? $this->createClient(),
            $options,
            $prefix ?? $this->keyPrefix,
            $ttl,
            new DefaultJobSerializer(),
        );
    }
}
