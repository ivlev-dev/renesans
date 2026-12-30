<?php

declare(strict_types=1);

namespace Renesans\TwoFactor\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Renesans\Redis\RedisClient;
use Renesans\TwoFactor\RedisThrottleStore;
use Renesans\TwoFactor\Tests\Support\RedisTwoFactorTestCase;

final class RedisThrottleStoreTest extends RedisTwoFactorTestCase
{
    private function store(RedisClient $client, string $namespace = 'throttle:'): RedisThrottleStore
    {
        return new RedisThrottleStore($client, $this->keyPrefix . $namespace);
    }

    #[Test]
    public function incrementsAttemptsSetsDecayAndClears(): void
    {
        $this->runInCoroutine(function (): void {
            $client = $this->createClient();
            $store = $this->store($client);
            $key = $this->keyPrefix . 'throttle:' . hash('sha256', 'user-1');

            self::assertSame(1, $store->hit('user-1', 60, 100));
            self::assertSame(2, $store->hit('user-1', 60, 101));
            self::assertSame('2', $client->get($key));

            $ttl = $client->ttl($key);
            self::assertGreaterThan(0, $ttl);
            self::assertLessThanOrEqual(60, $ttl);

            $store->clear('user-1');
            self::assertNull($client->get($key));
            self::assertSame(1, $store->hit('user-1', 0, 200));
        });
    }

    #[Test]
    public function rejectsEmptyPrefix(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Redis throttle prefix must be non-empty without null bytes.');

        new RedisThrottleStore($this->createClient(), '');
    }

    #[Test]
    public function rejectsPrefixWithNullBytes(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Redis throttle prefix must be non-empty without null bytes.');

        new RedisThrottleStore($this->createClient(), "throttle\0:");
    }
}
