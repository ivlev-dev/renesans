<?php

declare(strict_types=1);

namespace Renesans\RateLimit\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\RateLimit\InvalidRateLimitException;
use Renesans\RateLimit\InMemoryRateLimitStore;
use Renesans\RateLimit\RateLimitAlgorithm;
use Renesans\RateLimit\RateLimitRule;
use Renesans\RateLimit\RateLimiter;
use Renesans\RateLimit\RateLimitResult;

final class InMemoryRateLimitStoreTest extends TestCase
{
    #[Test]
    public function fixedWindowConsumesAttemptsWithinEpochWindow(): void
    {
        $store = new InMemoryRateLimitStore();
        $rule = new RateLimitRule('login', 3, 60);

        $first = $store->attempt($rule, 'login:ip', 125);
        self::assertTrue($first->isAllowed());
        self::assertFalse($first->isLimited());
        self::assertSame(3, $first->limit);
        self::assertSame(2, $first->remaining);
        self::assertSame(1, $first->used);
        self::assertSame(180, $first->resetAt);
        self::assertSame(0, $first->retryAfter);

        $second = $store->attempt($rule, 'login:ip', 126);
        self::assertTrue($second->isAllowed());
        self::assertSame(1, $second->remaining);
        self::assertSame(2, $second->used);
        self::assertSame(180, $second->resetAt);

        $third = $store->attempt($rule, 'login:ip', 179);
        self::assertTrue($third->isAllowed());
        self::assertSame(0, $third->remaining);
        self::assertSame(3, $third->used);

        $denied = $store->attempt($rule, 'login:ip', 179);
        self::assertFalse($denied->isAllowed());
        self::assertTrue($denied->isLimited());
        self::assertSame(0, $denied->remaining);
        self::assertSame(3, $denied->used);
        self::assertSame(180, $denied->resetAt);
        self::assertSame(1, $denied->retryAfter);

        $next = $store->attempt($rule, 'login:ip', 180);
        self::assertTrue($next->isAllowed());
        self::assertSame(2, $next->remaining);
        self::assertSame(1, $next->used);
        self::assertSame(240, $next->resetAt);
    }

    #[Test]
    public function fixedWindowSupportsLimitOneAndCost(): void
    {
        $store = new InMemoryRateLimitStore();
        $single = new RateLimitRule('single', 1, 60);

        self::assertTrue($store->attempt($single, 'k', 120)->isAllowed());
        $denied = $store->attempt($single, 'k', 120);
        self::assertFalse($denied->isAllowed());
        self::assertSame(0, $denied->remaining);
        self::assertSame(60, $denied->retryAfter);

        $costRule = new RateLimitRule('cost', 5, 60, cost: 2);
        $first = $store->attempt($costRule, 'c', 120);
        self::assertTrue($first->isAllowed());
        self::assertSame(3, $first->remaining);
        self::assertSame(2, $first->used);

        $second = $store->attempt($costRule, 'c', 120);
        self::assertTrue($second->isAllowed());
        self::assertSame(1, $second->remaining);
        self::assertSame(4, $second->used);

        $deniedCost = $store->attempt($costRule, 'c', 120);
        self::assertFalse($deniedCost->isAllowed());
        self::assertSame(1, $deniedCost->remaining);
        self::assertSame(4, $deniedCost->used);
        self::assertSame(60, $deniedCost->retryAfter);
        self::assertSame(180, $deniedCost->resetAt);

        $nextWindow = $store->attempt($costRule, 'c', 180);
        self::assertTrue($nextWindow->isAllowed());
        self::assertSame(3, $nextWindow->remaining);
    }

    #[Test]
    public function slidingWindowTracksRollingTimestamps(): void
    {
        $store = new InMemoryRateLimitStore();
        $rule = new RateLimitRule('api', 2, 60, RateLimitAlgorithm::SlidingWindow);

        $first = $store->attempt($rule, 'api:ip', 100);
        self::assertTrue($first->isAllowed());
        self::assertSame(1, $first->remaining);
        self::assertSame(1, $first->used);
        self::assertSame(160, $first->resetAt);

        $second = $store->attempt($rule, 'api:ip', 100);
        self::assertTrue($second->isAllowed());
        self::assertSame(0, $second->remaining);
        self::assertSame(2, $second->used);
        self::assertSame(160, $second->resetAt);

        $denied = $store->attempt($rule, 'api:ip', 100);
        self::assertFalse($denied->isAllowed());
        self::assertSame(0, $denied->remaining);
        self::assertSame(60, $denied->retryAfter);
        self::assertSame(160, $denied->resetAt);

        $later = $store->attempt($rule, 'api:ip', 130);
        self::assertFalse($later->isAllowed());
        self::assertSame(30, $later->retryAfter);
        self::assertSame(160, $later->resetAt);

        $afterExpiry = $store->attempt($rule, 'api:ip', 160);
        self::assertTrue($afterExpiry->isAllowed());
        self::assertSame(1, $afterExpiry->remaining);
        self::assertSame(1, $afterExpiry->used);
        self::assertSame(220, $afterExpiry->resetAt);
    }

    #[Test]
    public function slidingWindowSupportsCostAndSpreadRequests(): void
    {
        $store = new InMemoryRateLimitStore();
        $costRule = new RateLimitRule('cost', 5, 60, RateLimitAlgorithm::SlidingWindow, 2);

        self::assertSame(360, $store->attempt($costRule, 'k', 300)->resetAt);
        self::assertTrue($store->attempt($costRule, 'k', 300)->isAllowed());
        $denied = $store->attempt($costRule, 'k', 300);
        self::assertFalse($denied->isAllowed());
        self::assertSame(1, $denied->remaining);
        self::assertSame(4, $denied->used);
        self::assertSame(60, $denied->retryAfter);

        $spread = new RateLimitRule('spread', 2, 60, RateLimitAlgorithm::SlidingWindow);
        self::assertSame(160, $store->attempt($spread, 'spread-key', 100)->resetAt);
        $second = $store->attempt($spread, 'spread-key', 150);
        self::assertTrue($second->isAllowed());
        self::assertSame(160, $second->resetAt);
        $third = $store->attempt($spread, 'spread-key', 160);
        self::assertTrue($third->isAllowed());
        self::assertSame(210, $third->resetAt);
    }

    #[Test]
    public function tokenBucketRefillsFractionallyAndHandlesCost(): void
    {
        $store = new InMemoryRateLimitStore();
        $rule = new RateLimitRule('bucket', 5, 60, RateLimitAlgorithm::TokenBucket);

        for ($index = 0; $index < 5; $index++) {
            $allowed = $store->attempt($rule, 'k', 100);
            self::assertTrue($allowed->isAllowed());
        }

        $denied = $store->attempt($rule, 'k', 100);
        self::assertFalse($denied->isAllowed());
        self::assertSame(0, $denied->remaining);
        self::assertSame(5, $denied->used);
        self::assertSame(12, $denied->retryAfter);
        self::assertSame(160, $denied->resetAt);

        $half = $store->attempt($rule, 'k', 106);
        self::assertFalse($half->isAllowed());
        self::assertSame(6, $half->retryAfter);
        self::assertSame(160, $half->resetAt);

        $refilled = $store->attempt($rule, 'k', 112);
        self::assertTrue($refilled->isAllowed());
        self::assertSame(0, $refilled->remaining);
        self::assertSame(0, $refilled->retryAfter);
        self::assertSame(172, $refilled->resetAt);

        $costRule = new RateLimitRule('cost-bucket', 5, 60, RateLimitAlgorithm::TokenBucket, 3);
        $first = $store->attempt($costRule, 'c', 200);
        self::assertTrue($first->isAllowed());
        self::assertSame(2, $first->remaining);
        self::assertSame(3, $first->used);
        self::assertSame(236, $first->resetAt);

        $second = $store->attempt($costRule, 'c', 200);
        self::assertFalse($second->isAllowed());
        self::assertSame(2, $second->remaining);
        self::assertSame(12, $second->retryAfter);

        $third = $store->attempt($costRule, 'c', 212);
        self::assertTrue($third->isAllowed());
        self::assertSame(0, $third->remaining);
        self::assertSame(5, $third->used);
        self::assertSame(272, $third->resetAt);
    }

    #[Test]
    public function peekDoesNotConsumeAttempts(): void
    {
        $store = new InMemoryRateLimitStore();
        $rule = new RateLimitRule('peek', 2, 60);

        $peek = $store->peek($rule, 'k', 120);
        self::assertTrue($peek->isAllowed());
        self::assertSame(2, $peek->remaining);
        self::assertSame(0, $peek->used);

        $attempt = $store->attempt($rule, 'k', 120);
        self::assertSame(1, $attempt->remaining);
        self::assertSame(1, $attempt->used);

        $secondPeek = $store->peek($rule, 'k', 120);
        self::assertTrue($secondPeek->isAllowed());
        self::assertSame(1, $secondPeek->remaining);
        self::assertSame(1, $secondPeek->used);

        self::assertTrue($store->attempt($rule, 'k', 120)->isAllowed());
        $limitedPeek = $store->peek($rule, 'k', 120);
        self::assertFalse($limitedPeek->isAllowed());
        self::assertSame(0, $limitedPeek->remaining);
        self::assertSame(2, $limitedPeek->used);
        self::assertSame(60, $limitedPeek->retryAfter);
    }

    #[Test]
    public function storeClockInjectionWorksThroughLimiter(): void
    {
        $now = 1000;
        $store = new InMemoryRateLimitStore(static function () use (&$now): int {
            return $now;
        });
        $limiter = new RateLimiter($store);

        $first = $limiter->attempt('clock', 2, 60);
        self::assertTrue($first->isAllowed());
        self::assertSame(1020, $first->resetAt);

        $now = 1020;
        $second = $limiter->attempt('clock', 2, 60);
        self::assertTrue($second->isAllowed());
        self::assertSame(1, $second->remaining);
        self::assertSame(1080, $second->resetAt);
    }

    #[Test]
    public function limiterSupportsCheckRemainingClearAndReset(): void
    {
        $store = new InMemoryRateLimitStore();
        $limiter = new RateLimiter($store, static fn (): int => 120);

        self::assertSame(3, $limiter->remaining('key', 3, 60));
        self::assertTrue($limiter->check('key', 3, 60)->isAllowed());
        self::assertTrue($limiter->peek('key', 3, 60)->isAllowed());
        self::assertSame(3, $limiter->remaining('key', 3, 60));

        self::assertTrue($limiter->attempt('key', 3, 60)->isAllowed());
        self::assertSame(2, $limiter->remaining('key', 3, 60));

        $limiter->reset('key');
        self::assertSame(3, $limiter->remaining('key', 3, 60));

        self::assertTrue($limiter->attempt('key', 1, 60)->isAllowed());
        self::assertFalse($limiter->attempt('key', 1, 60)->isAllowed());
        $limiter->clear('key');
        self::assertTrue($limiter->attempt('key', 1, 60)->isAllowed());

        self::assertSame($store, $limiter->getStore());
    }

    #[Test]
    public function limiterRuleHelpersCombineKeyPrefix(): void
    {
        $limiter = new RateLimiter(new InMemoryRateLimitStore(), static fn (): int => 120);
        $rule = new RateLimitRule('login', 2, 60, RateLimitAlgorithm::SlidingWindow);

        $first = $limiter->attemptRule($rule, '203.0.113.5');
        self::assertSame('login:203.0.113.5', $first->key);
        self::assertTrue($first->isAllowed());
        self::assertSame(1, $limiter->checkRule($rule, '203.0.113.5')->remaining);
        self::assertTrue($limiter->attemptRule($rule, '203.0.113.6')->isAllowed());
        $second = $limiter->attemptRule($rule, '203.0.113.5');
        self::assertTrue($second->isAllowed());
        self::assertSame(0, $second->remaining);
        self::assertFalse($limiter->attemptRule($rule, '203.0.113.5')->isAllowed());

        $limiter->clear('login:203.0.113.5');
        self::assertTrue($limiter->attemptRule($rule, '203.0.113.5')->isAllowed());
    }

    #[Test]
    public function clearRemovesStateForAllAlgorithms(): void
    {
        $limiter = new RateLimiter(new InMemoryRateLimitStore(), static fn (): int => 120);

        self::assertTrue($limiter->attempt('multi', 1, 60, RateLimitAlgorithm::FixedWindow)->isAllowed());
        self::assertTrue($limiter->attempt('multi', 1, 60, RateLimitAlgorithm::SlidingWindow)->isAllowed());
        self::assertTrue($limiter->attempt('multi', 1, 60, RateLimitAlgorithm::TokenBucket)->isAllowed());
        self::assertFalse($limiter->attempt('multi', 1, 60, RateLimitAlgorithm::FixedWindow)->isAllowed());
        self::assertFalse($limiter->attempt('multi', 1, 60, RateLimitAlgorithm::SlidingWindow)->isAllowed());
        self::assertFalse($limiter->attempt('multi', 1, 60, RateLimitAlgorithm::TokenBucket)->isAllowed());

        $limiter->clear('multi');

        self::assertTrue($limiter->attempt('multi', 1, 60, RateLimitAlgorithm::FixedWindow)->isAllowed());
        self::assertTrue($limiter->attempt('multi', 1, 60, RateLimitAlgorithm::SlidingWindow)->isAllowed());
        self::assertTrue($limiter->attempt('multi', 1, 60, RateLimitAlgorithm::TokenBucket)->isAllowed());
    }

    #[Test]
    public function slidingWindowHandlesOutOfOrderTimestampsAndExpiredPeek(): void
    {
        $store = new InMemoryRateLimitStore();
        $rule = new RateLimitRule('ordered', 3, 60, RateLimitAlgorithm::SlidingWindow);

        $first = $store->attempt($rule, 'k', 150);
        self::assertTrue($first->isAllowed());
        self::assertSame(210, $first->resetAt);

        $second = $store->attempt($rule, 'k', 100);
        self::assertTrue($second->isAllowed());
        self::assertSame(1, $second->remaining);
        self::assertSame(2, $second->used);
        self::assertSame(160, $second->resetAt);

        $third = $store->attempt($rule, 'k', 120);
        self::assertTrue($third->isAllowed());
        self::assertSame(0, $third->remaining);
        self::assertSame(3, $third->used);
        self::assertSame(160, $third->resetAt);

        $peek = $store->peek($rule, 'k', 170);
        self::assertTrue($peek->isAllowed());
        self::assertSame(1, $peek->remaining);
        self::assertSame(2, $peek->used);
        self::assertSame(180, $peek->resetAt);

        $after = $store->attempt($rule, 'k', 170);
        self::assertTrue($after->isAllowed());
        self::assertSame(0, $after->remaining);
        self::assertSame(3, $after->used);
        self::assertSame(180, $after->resetAt);

        $expiredPeek = $store->peek($rule, 'k', 300);
        self::assertTrue($expiredPeek->isAllowed());
        self::assertSame(3, $expiredPeek->remaining);
        self::assertSame(0, $expiredPeek->used);
        self::assertSame(360, $expiredPeek->resetAt);

        $reset = $store->attempt($rule, 'k', 300);
        self::assertTrue($reset->isAllowed());
        self::assertSame(2, $reset->remaining);
        self::assertSame(1, $reset->used);
        self::assertSame(360, $reset->resetAt);
    }

    #[Test]
    public function slidingWindowCompactsExpiredEntriesOnDeniedConsume(): void
    {
        $store = new InMemoryRateLimitStore();
        $rule = new RateLimitRule('compact', 2, 60, RateLimitAlgorithm::SlidingWindow);

        self::assertTrue($store->attempt($rule, 'k', 100)->isAllowed());
        self::assertTrue($store->attempt($rule, 'k', 100)->isAllowed());

        $peek = $store->peek($rule, 'k', 130);
        self::assertFalse($peek->isAllowed());
        self::assertSame(2, $peek->used);
        self::assertSame(30, $peek->retryAfter);
        self::assertSame(160, $peek->resetAt);

        $denied = $store->attempt($rule, 'k', 130);
        self::assertFalse($denied->isAllowed());
        self::assertSame(2, $denied->used);
        self::assertSame(30, $denied->retryAfter);

        $allowed = $store->attempt($rule, 'k', 161);
        self::assertTrue($allowed->isAllowed());
        self::assertSame(1, $allowed->remaining);
        self::assertSame(1, $allowed->used);
        self::assertSame(221, $allowed->resetAt);
    }

    #[Test]
    public function fixedWindowHandlesCostAboveLimitAndWhitespaceKeys(): void
    {
        $store = new InMemoryRateLimitStore();
        $impossible = new RateLimitRule('impossible', 1, 60, cost: 2);

        $denied = $store->attempt($impossible, 'impossible-key', 120);
        self::assertFalse($denied->isAllowed());
        self::assertSame(0, $denied->used);
        self::assertSame(1, $denied->remaining);

        $single = new RateLimitRule('impossible', 1, 60);
        $allowed = $store->attempt($single, 'impossible-key', 120);
        self::assertTrue($allowed->isAllowed());

        $trimmed = new RateLimitRule(' padded ', 1, 60);
        self::assertTrue($store->attempt($trimmed, ' padded ', 120)->isAllowed());
        self::assertFalse($store->attempt($trimmed, ' padded ', 120)->isAllowed());
    }

    #[Test]
    public function tokenBucketPeekDoesNotPersistRefillState(): void
    {
        $store = new InMemoryRateLimitStore();
        $rule = new RateLimitRule('bucket-peek', 5, 60, RateLimitAlgorithm::TokenBucket);

        for ($index = 0; $index < 5; $index++) {
            self::assertTrue($store->attempt($rule, 'k', 100)->isAllowed());
        }

        $peek = $store->peek($rule, 'k', 112);
        self::assertTrue($peek->isAllowed());
        self::assertSame(1, $peek->remaining);
        self::assertSame(4, $peek->used);
        self::assertSame(160, $peek->resetAt);

        $refilled = $store->attempt($rule, 'k', 112);
        self::assertTrue($refilled->isAllowed());
        self::assertSame(0, $refilled->remaining);
        self::assertSame(0, $refilled->retryAfter);
        self::assertSame(172, $refilled->resetAt);
    }

    #[Test]
    public function rejectsInvalidArguments(): void
    {
        $store = new InMemoryRateLimitStore();
        $rule = new RateLimitRule('valid', 1, 60);

        $cases = [
            static fn () => new RateLimitRule('', 1, 60),
            static fn () => new RateLimitRule('   ', 1, 60),
            static fn () => new RateLimitRule('key', 0, 60),
            static fn () => new RateLimitRule('key', 1, 0),
            static fn () => new RateLimitRule('key', 1, 60, RateLimitAlgorithm::FixedWindow, 0),
            static fn () => $store->attempt($rule, '', 120),
            static fn () => $store->peek($rule, '   ', 120),
            static fn () => $store->clear(''),
            static fn () => $store->attempt($rule, 'key', -1),
            static fn () => new RateLimitResult(true, 0, 0, 0, 0, 0, RateLimitAlgorithm::FixedWindow, 'k'),
            static fn () => new RateLimitResult(true, 5, 6, 100, 0, 0, RateLimitAlgorithm::FixedWindow, 'k'),
            static fn () => new RateLimitResult(true, 5, -1, 100, 0, 0, RateLimitAlgorithm::FixedWindow, 'k'),
            static fn () => new RateLimitResult(true, 5, 0, -1, 0, 0, RateLimitAlgorithm::FixedWindow, 'k'),
            static fn () => new RateLimitResult(true, 5, 0, 100, 1, 0, RateLimitAlgorithm::FixedWindow, 'k'),
            static fn () => new RateLimitResult(false, 5, 0, 100, 0, 5, RateLimitAlgorithm::FixedWindow, 'k'),
            static fn () => new RateLimitResult(false, 5, 0, 100, 1, -1, RateLimitAlgorithm::FixedWindow, 'k'),
            static fn () => new RateLimitResult(true, 5, 0, 100, 0, 0, RateLimitAlgorithm::FixedWindow, ''),
        ];

        foreach ($cases as $case) {
            try {
                $case();
                self::fail('Expected InvalidRateLimitException');
            } catch (InvalidRateLimitException $exception) {
                self::assertInstanceOf(InvalidArgumentException::class, $exception);
            }
        }
    }

    #[Test]
    public function rejectsInvalidClockValues(): void
    {
        $nonIntLimiter = new RateLimiter(
            new InMemoryRateLimitStore(),
            static fn (): float => 1.5,
        );

        try {
            $nonIntLimiter->attempt('key', 1, 60);
            self::fail('Expected InvalidRateLimitException');
        } catch (InvalidRateLimitException $exception) {
            self::assertNotSame('', $exception->getMessage());
        }

        $negativeLimiter = new RateLimiter(
            new InMemoryRateLimitStore(),
            static fn (): int => -5,
        );

        $this->expectException(InvalidRateLimitException::class);
        $negativeLimiter->attempt('key', 1, 60);
    }

    #[Test]
    public function inMemoryStoreEvictsLeastRecentlyUsedKeysWhenLimitReached(): void
    {
        $store = new InMemoryRateLimitStore(null, 2);
        $rule = new RateLimitRule('lru', 1, 60);

        self::assertTrue($store->attempt($rule, 'a', 120)->isAllowed());
        self::assertTrue($store->attempt($rule, 'b', 120)->isAllowed());
        self::assertFalse($store->peek($rule, 'a', 120)->isAllowed());
        self::assertTrue($store->attempt($rule, 'c', 120)->isAllowed());

        self::assertFalse($store->attempt($rule, 'a', 120)->isAllowed());
        self::assertTrue($store->attempt($rule, 'b', 120)->isAllowed());
        self::assertFalse($store->attempt($rule, 'a', 120)->isAllowed());

        $lruProperty = new \ReflectionProperty(InMemoryRateLimitStore::class, 'lru');
        $lru = $lruProperty->getValue($store);
        self::assertIsArray($lru);
        self::assertLessThanOrEqual(2, \count($lru));
    }

    #[Test]
    public function inMemoryStoreLazilyAndPeriodicallyEvictsExpiredKeys(): void
    {
        $store = new InMemoryRateLimitStore(null, 1000);
        $rule = new RateLimitRule('ttl', 2, 60);

        for ($index = 0; $index < 254; $index++) {
            self::assertTrue($store->attempt($rule, 'key-' . $index, 120)->isAllowed());
        }

        $fixedUsedProperty = new \ReflectionProperty(InMemoryRateLimitStore::class, 'fixedUsed');
        self::assertIsArray($fixedUsedProperty->getValue($store));
        self::assertCount(254, $fixedUsedProperty->getValue($store));

        $lazy = $store->peek($rule, 'key-0', 200);
        self::assertTrue($lazy->isAllowed());
        self::assertSame(2, $lazy->remaining);
        self::assertCount(253, $fixedUsedProperty->getValue($store));

        $trigger = $store->attempt($rule, 'trigger', 200);
        self::assertTrue($trigger->isAllowed());
        self::assertSame(1, $trigger->used);

        $fixedUsed = $fixedUsedProperty->getValue($store);
        self::assertIsArray($fixedUsed);
        self::assertArrayHasKey('trigger', $fixedUsed);
        self::assertCount(1, $fixedUsed);
    }

    #[Test]
    public function slidingWindowAggregatesEntriesAndPreservesOutOfOrderSemantics(): void
    {
        $store = new InMemoryRateLimitStore();
        $aggregateRule = new RateLimitRule('agg', 10, 60, RateLimitAlgorithm::SlidingWindow, 2);

        for ($index = 0; $index < 5; $index++) {
            $allowed = $store->attempt($aggregateRule, 'agg-key', 100);
            self::assertTrue($allowed->isAllowed());
            self::assertSame(($index + 1) * 2, $allowed->used);
            self::assertSame(10 - (($index + 1) * 2), $allowed->remaining);
            self::assertSame(160, $allowed->resetAt);
        }

        $denied = $store->attempt($aggregateRule, 'agg-key', 100);
        self::assertFalse($denied->isAllowed());
        self::assertSame(10, $denied->used);

        $slidingProperty = new \ReflectionProperty(InMemoryRateLimitStore::class, 'sliding');
        $sliding = $slidingProperty->getValue($store);
        self::assertIsArray($sliding);
        $state = $sliding['agg-key'] ?? null;
        self::assertIsArray($state);
        self::assertIsArray($state['entries'] ?? null);
        self::assertCount(1, $state['entries']);

        $outOfOrder = new RateLimitRule('ordered-cost', 6, 60, RateLimitAlgorithm::SlidingWindow, 2);

        $first = $store->attempt($outOfOrder, 'ordered', 150);
        self::assertTrue($first->isAllowed());
        self::assertSame(2, $first->used);
        self::assertSame(210, $first->resetAt);

        $second = $store->attempt($outOfOrder, 'ordered', 100);
        self::assertTrue($second->isAllowed());
        self::assertSame(4, $second->used);
        self::assertSame(160, $second->resetAt);

        $third = $store->attempt($outOfOrder, 'ordered', 120);
        self::assertTrue($third->isAllowed());
        self::assertSame(6, $third->used);
        self::assertSame(160, $third->resetAt);

        $blocked = $store->attempt($outOfOrder, 'ordered', 120);
        self::assertFalse($blocked->isAllowed());
        self::assertSame(40, $blocked->retryAfter);

        $peek = $store->peek($outOfOrder, 'ordered', 170);
        self::assertTrue($peek->isAllowed());
        self::assertSame(4, $peek->used);
        self::assertSame(2, $peek->remaining);
        self::assertSame(180, $peek->resetAt);
    }

    #[Test]
    public function slidingWindowAdvancesHeadPointerInConstantTimeForMonotonicTimestamps(): void
    {
        $store = new InMemoryRateLimitStore();
        $rule = new RateLimitRule('stream', 1000, 1000, RateLimitAlgorithm::SlidingWindow);

        for ($index = 0; $index < 1000; $index++) {
            $result = $store->attempt($rule, 'stream-key', 1000 + $index);
            self::assertTrue($result->isAllowed());
            self::assertSame($index + 1, $result->used);
        }

        $next = $store->attempt($rule, 'stream-key', 2000);
        self::assertTrue($next->isAllowed());
        self::assertSame(1000, $next->used);
        self::assertSame(0, $next->remaining);
        self::assertSame(2001, $next->resetAt);
    }

    #[Test]
    public function rejectsInvalidMaxKeys(): void
    {
        $this->expectException(InvalidRateLimitException::class);
        new InMemoryRateLimitStore(null, 0);
    }
}
