<?php

declare(strict_types=1);

namespace Renesans\TwoFactor\Tests;

use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Renesans\Coroutine\Future;
use Renesans\Redis\RedisClient;
use Renesans\TwoFactor\RedisTimeStepStore;
use Renesans\TwoFactor\Tests\Support\RedisTwoFactorTestCase;

use function Renesans\Coroutine\async;

final class RedisTimeStepStoreTest extends RedisTwoFactorTestCase
{
    private function store(RedisClient $client, string $namespace = 'time_step:', ?Closure $clock = null): RedisTimeStepStore
    {
        return new RedisTimeStepStore($client, $this->keyPrefix . $namespace, $clock);
    }

    #[Test]
    public function reservesStepsMonotonicallyAndRejectsExpiredReservations(): void
    {
        $this->runInCoroutine(function (): void {
            $client = $this->createClient();
            $now = 100;
            $clock = static function () use (&$now): int {
                return $now;
            };
            $store = $this->store($client, 'a:', $clock);
            $other = $this->store($client, 'b:', $clock);

            self::assertNull($store->lastUsed('user-1'));
            self::assertTrue($store->reserve('user-1', 10, 200));
            self::assertSame(10, $store->lastUsed('user-1'));
            self::assertFalse($store->reserve('user-1', 10, 200));
            self::assertFalse($store->reserve('user-1', 9, 200));
            self::assertTrue($store->reserve('user-1', 11, 200));
            self::assertSame(11, $store->lastUsed('user-1'));
            self::assertNull($other->lastUsed('user-1'));
            self::assertTrue($store->reserve('user-2', 5, 200));
            self::assertSame(5, $store->lastUsed('user-2'));
            self::assertFalse($store->reserve('user-1', 12, 100));
            self::assertFalse($store->reserve('user-1', 12, 99));
            self::assertSame(11, $store->lastUsed('user-1'));
        });
    }

    #[Test]
    public function setsTtlAndCleanupRemovesExpiredEntriesButKeepsLastUsed(): void
    {
        $this->runInCoroutine(function (): void {
            $client = $this->createClient();
            $now = 100;
            $clock = static function () use (&$now): int {
                return $now;
            };
            $store = $this->store($client, 'time_step:', $clock);
            $usedKey = $this->keyPrefix . 'time_step:used:user-1:1';

            self::assertTrue($store->reserve('user-1', 1, 150));
            $ttl = $client->ttl($usedKey);
            self::assertGreaterThan(0, $ttl);
            self::assertLessThanOrEqual(50, $ttl);
            self::assertSame('150', $client->get($usedKey));
            self::assertSame(1, (int) $client->command('ZCARD', $this->keyPrefix . 'time_step:expiry'));

            self::assertSame(0, $store->cleanup(100));
            self::assertNotNull($client->get($usedKey));

            $now = 150;
            self::assertSame(1, $store->cleanup(150));
            self::assertNull($client->get($usedKey));
            self::assertSame(0, (int) $client->command('ZCARD', $this->keyPrefix . 'time_step:expiry'));
            self::assertSame(1, $store->lastUsed('user-1'));
            self::assertSame(0, $store->cleanup(150));
            self::assertFalse($store->reserve('user-1', 1, 300));
            self::assertTrue($store->reserve('user-1', 2, 300));
        });
    }

    #[Test]
    public function cleanupHandlesSharedExpiryBuckets(): void
    {
        $this->runInCoroutine(function (): void {
            $client = $this->createClient();
            $now = 100;
            $clock = static function () use (&$now): int {
                return $now;
            };
            $store = $this->store($client, 'time_step:', $clock);

            self::assertTrue($store->reserve('user-1', 1, 150));
            self::assertTrue($store->reserve('user-1', 2, 150));
            self::assertTrue($store->reserve('user-2', 1, 200));
            self::assertSame(2, $store->cleanup(150));
            self::assertSame(2, $store->lastUsed('user-1'));
            self::assertSame(1, $store->lastUsed('user-2'));
            self::assertTrue($store->reserve('user-3', 1, 150));
            self::assertSame(1, $store->cleanup(160));
            self::assertSame(0, $store->cleanup(160));
            self::assertSame(1, $store->cleanup(200));
            self::assertSame(0, $store->cleanup(300));
            self::assertSame(0, (int) $client->command('ZCARD', $this->keyPrefix . 'time_step:expiry'));
        });
    }

    #[Test]
    public function clearRemovesAllStoreKeysAndLastUsed(): void
    {
        $this->runInCoroutine(function (): void {
            $client = $this->createClient();
            $now = 100;
            $clock = static function () use (&$now): int {
                return $now;
            };
            $store = $this->store($client, 'time_step:', $clock);

            self::assertTrue($store->reserve('user-1', 1, 200));
            self::assertTrue($store->reserve('user-2', 3, 200));
            $keysBefore = $client->command('KEYS', $this->keyPrefix . 'time_step:*');
            self::assertIsArray($keysBefore);
            self::assertGreaterThan(0, count($keysBefore));

            $store->clear();

            self::assertNull($store->lastUsed('user-1'));
            self::assertNull($store->lastUsed('user-2'));
            self::assertSame([], $client->command('KEYS', $this->keyPrefix . 'time_step:*'));
            self::assertTrue($store->reserve('user-1', 1, 200));
        });
    }

    #[Test]
    public function reservesSingleStepExactlyOnceUnderConcurrency(): void
    {
        $client = $this->createClient();
        $now = 1000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $store = $this->store($client, 'race:', $clock);

        $futures = [];

        for ($i = 0; $i < 10; $i++) {
            $futures[] = async(static fn (): bool => $store->reserve('user-1', 5, 2000));
        }

        /** @var list<bool> $results */
        $results = $this->awaitFuture(Future::all($futures));
        self::assertSame(1, count(array_filter($results, static fn (bool $reserved): bool => $reserved)));
        self::assertSame(5, $this->runInCoroutine(static fn (): ?int => $store->lastUsed('user-1')));
    }

    #[Test]
    public function cleanupRemovesCorruptedMembersAndLastUsedHandlesCorruptedValue(): void
    {
        $this->runInCoroutine(function (): void {
            $client = $this->createClient();
            $now = 100;
            $clock = static function () use (&$now): int {
                return $now;
            };
            $store = $this->store($client, 'corrupt:', $clock);
            $indexKey = $this->keyPrefix . 'corrupt:expiry';

            self::assertTrue($store->reserve('user-1', 1, 150));
            $client->command('ZADD', $indexKey, '140', '{bad');
            $client->command('ZADD', $indexKey, '141', '["user",-1]');
            $client->command('ZADD', $indexKey, '142', '["user","1"]');
            $client->command('ZADD', $indexKey, '143', '["",1]');
            $client->command('ZADD', $indexKey, '144', '["user",1,2]');
            $client->command('ZADD', $indexKey, '145', '{"a":"b"}');
            $client->command('ZADD', $indexKey, '146', json_encode(["bad\0key", 2], JSON_THROW_ON_ERROR));
            self::assertSame(8, (int) $client->command('ZCARD', $indexKey));

            $now = 150;
            self::assertSame(1, $store->cleanup(150));
            self::assertSame(0, (int) $client->command('ZCARD', $indexKey));
            self::assertNull($client->get($this->keyPrefix . 'corrupt:used:user-1:1'));

            $lastKey = $this->keyPrefix . 'corrupt:last:user-2';
            $client->set($lastKey, 'not-a-number');
            self::assertNull($store->lastUsed('user-2'));
            $client->set($lastKey, '12');
            self::assertSame(12, $store->lastUsed('user-2'));
        });
    }

    #[Test]
    public function validatesKeysStepsAndPrefix(): void
    {
        $this->runInCoroutine(function (): void {
            $client = $this->createClient();
            $store = $this->store($client);

            foreach (
                [
                    static fn () => $store->reserve('', 1, 200),
                    static fn () => $store->reserve("bad\0key", 1, 200),
                    static fn () => $store->reserve('user', -1, 200),
                    static fn () => $store->lastUsed(''),
                    static fn () => new RedisTimeStepStore($client, ''),
                    static fn () => new RedisTimeStepStore($client, "bad\0"),
                ] as $operation
            ) {
                try {
                    $operation();
                    self::fail('Expected InvalidArgumentException');
                } catch (InvalidArgumentException) {
                    $this->addToAssertionCount(1);
                }
            }
        });
    }
}
