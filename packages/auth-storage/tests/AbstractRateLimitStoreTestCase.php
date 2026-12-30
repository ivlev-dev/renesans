<?php

declare(strict_types=1);

namespace Renesans\AuthStorage\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\AuthStorage\RateLimit\DatabaseRateLimitStore;
use Renesans\AuthStorage\TableNames;
use Renesans\RateLimit\InvalidRateLimitException;
use Renesans\RateLimit\RateLimitAlgorithm;
use Renesans\RateLimit\RateLimitResult;
use Renesans\RateLimit\RateLimiter;
use Renesans\RateLimit\RateLimitRule;
use Renesans\RateLimit\RateLimitStoreException;

use function Renesans\Coroutine\all;
use function Renesans\Coroutine\async;

abstract class AbstractRateLimitStoreTestCase extends AbstractDatabaseTestCase
{
    #[Test]
    public function fixedWindowConsumesAttemptsSupportsPeekAndClear(): void
    {
        $this->runCoroutine(function (): void {
            $store = new DatabaseRateLimitStore($this->connection, $this->tablePrefix);
            $rule = new RateLimitRule('login', 3, 60);

            $peek = $store->peek($rule, 'login:ip', 120);
            self::assertTrue($peek->isAllowed());
            self::assertSame(3, $peek->limit);
            self::assertSame(3, $peek->remaining);
            self::assertSame(0, $peek->used);
            self::assertSame(180, $peek->resetAt);
            self::assertSame(0, $peek->retryAfter);

            $first = $store->attempt($rule, 'login:ip', 120);
            self::assertTrue($first->isAllowed());
            self::assertSame(2, $first->remaining);
            self::assertSame(1, $first->used);
            self::assertSame(180, $first->resetAt);

            $second = $store->attempt($rule, 'login:ip', 126);
            self::assertTrue($second->isAllowed());
            self::assertSame(1, $second->remaining);
            self::assertSame(2, $second->used);

            $third = $store->attempt($rule, 'login:ip', 179);
            self::assertTrue($third->isAllowed());
            self::assertSame(0, $third->remaining);
            self::assertSame(3, $third->used);

            $denied = $store->attempt($rule, 'login:ip', 179);
            self::assertFalse($denied->isAllowed());
            self::assertTrue($denied->isLimited());
            self::assertSame(0, $denied->remaining);
            self::assertSame(3, $denied->used);
            self::assertSame(1, $denied->retryAfter);
            self::assertSame(180, $denied->resetAt);

            $peekAfter = $store->peek($rule, 'login:ip', 179);
            self::assertFalse($peekAfter->isAllowed());
            self::assertSame(1, $peekAfter->retryAfter);
            self::assertSame('login:ip', $peekAfter->key);
            self::assertSame(RateLimitAlgorithm::FixedWindow, $peekAfter->algorithm);

            $nextWindow = $store->attempt($rule, 'login:ip', 180);
            self::assertTrue($nextWindow->isAllowed());
            self::assertSame(2, $nextWindow->remaining);
            self::assertSame(1, $nextWindow->used);
            self::assertSame(240, $nextWindow->resetAt);
        });
    }

    #[Test]
    public function fixedWindowSupportsLimitOneCostAndPeek(): void
    {
        $this->runCoroutine(function (): void {
            $store = new DatabaseRateLimitStore($this->connection, $this->tablePrefix);
            $single = new RateLimitRule('single', 1, 60);
            $peek = $store->peek($single, 'k', 120);
            self::assertTrue($peek->isAllowed());
            self::assertSame(1, $peek->remaining);
            self::assertSame(0, $peek->used);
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
            self::assertTrue($store->attempt($costRule, 'c', 180)->isAllowed());
            self::assertSame(3, $store->peek($costRule, 'c', 180)->remaining);
        });
    }

    #[Test]
    public function slidingWindowTracksTimestampsCostAndExpiry(): void
    {
        $this->runCoroutine(function (): void {
            $store = new DatabaseRateLimitStore($this->connection, $this->tablePrefix);
            $rule = new RateLimitRule('api', 2, 60, RateLimitAlgorithm::SlidingWindow);

            $peek = $store->peek($rule, 'api:ip', 100);
            self::assertTrue($peek->isAllowed());
            self::assertSame(2, $peek->remaining);
            self::assertSame(0, $peek->used);
            self::assertSame(160, $peek->resetAt);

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

            $peekDenied = $store->peek($rule, 'api:ip', 130);
            self::assertFalse($peekDenied->isAllowed());
            self::assertSame(2, $peekDenied->used);
            self::assertSame(30, $peekDenied->retryAfter);

            $afterExpiry = $store->attempt($rule, 'api:ip', 160);
            self::assertTrue($afterExpiry->isAllowed());
            self::assertSame(1, $afterExpiry->remaining);
            self::assertSame(1, $afterExpiry->used);
            self::assertSame(220, $afterExpiry->resetAt);

            $spread = new RateLimitRule('spread', 2, 60, RateLimitAlgorithm::SlidingWindow);
            self::assertSame(160, $store->attempt($spread, 'spread-key', 100)->resetAt);
            $secondSpread = $store->attempt($spread, 'spread-key', 150);
            self::assertTrue($secondSpread->isAllowed());
            self::assertSame(160, $secondSpread->resetAt);
            $thirdSpread = $store->attempt($spread, 'spread-key', 160);
            self::assertTrue($thirdSpread->isAllowed());
            self::assertSame(210, $thirdSpread->resetAt);

            $costRule = new RateLimitRule('cost', 5, 60, RateLimitAlgorithm::SlidingWindow, 2);
            $firstCost = $store->attempt($costRule, 'k', 300);
            self::assertTrue($firstCost->isAllowed());
            self::assertSame(3, $firstCost->remaining);
            self::assertSame(2, $firstCost->used);
            self::assertSame(360, $firstCost->resetAt);
            $secondCost = $store->attempt($costRule, 'k', 300);
            self::assertTrue($secondCost->isAllowed());
            self::assertSame(1, $secondCost->remaining);
            self::assertSame(4, $secondCost->used);
            $deniedCost = $store->attempt($costRule, 'k', 300);
            self::assertFalse($deniedCost->isAllowed());
            self::assertSame(1, $deniedCost->remaining);
            self::assertSame(4, $deniedCost->used);
            self::assertSame(60, $deniedCost->retryAfter);
        });
    }

    #[Test]
    public function tokenBucketRefillsFractionallyAndHandlesCost(): void
    {
        $this->runCoroutine(function (): void {
            $store = new DatabaseRateLimitStore($this->connection, $this->tablePrefix);
            $rule = new RateLimitRule('bucket', 5, 60, RateLimitAlgorithm::TokenBucket);
            $peek = $store->peek($rule, 'peek-key', 100);
            self::assertTrue($peek->isAllowed());
            self::assertSame(5, $peek->remaining);
            self::assertSame(0, $peek->used);
            self::assertSame(100, $peek->resetAt);
            self::assertSame(5, $store->peek($rule, 'peek-key', 100)->remaining);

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

            $peekAfter = $store->peek($rule, 'k', 112);
            self::assertFalse($peekAfter->isAllowed());
            self::assertSame(0, $peekAfter->remaining);
            self::assertSame(5, $peekAfter->used);
            self::assertSame(12, $peekAfter->retryAfter);
            self::assertSame(172, $peekAfter->resetAt);
        });
    }

    #[Test]
    public function clearRemovesAllAlgorithmsOnlyForTargetKeyAndCleanupDeletesExpired(): void
    {
        $this->runCoroutine(function (): void {
            $store = new DatabaseRateLimitStore($this->connection, $this->tablePrefix);
            $fixed = new RateLimitRule('fixed', 1, 60);
            $sliding = new RateLimitRule('sliding', 1, 60, RateLimitAlgorithm::SlidingWindow);
            $bucket = new RateLimitRule('bucket', 1, 60, RateLimitAlgorithm::TokenBucket);

            $store->attempt($fixed, 'clear-me', 1000);
            $store->attempt($sliding, 'clear-me', 1000);
            $store->attempt($bucket, 'clear-me', 1000);
            $store->attempt($fixed, 'keep-me', 1000);
            $store->clear('clear-me');
            self::assertSame(0, $store->peek($fixed, 'clear-me', 1000)->used);
            self::assertTrue($store->peek($fixed, 'clear-me', 1000)->isAllowed());
            self::assertSame(0, $store->peek($sliding, 'clear-me', 1000)->used);
            self::assertTrue($store->peek($sliding, 'clear-me', 1000)->isAllowed());
            self::assertSame(0, $store->peek($bucket, 'clear-me', 1000)->used);
            self::assertTrue($store->peek($bucket, 'clear-me', 1000)->isAllowed());
            self::assertSame(1, $store->peek($fixed, 'keep-me', 1000)->used);
            self::assertFalse($store->peek($fixed, 'keep-me', 1000)->isAllowed());

            $store->attempt($fixed, 'expire-fixed', 1000);
            $store->attempt($sliding, 'expire-sliding', 1000);
            $store->attempt($bucket, 'expire-bucket', 1000);
            self::assertSame(4, $store->count(1000));
            self::assertSame(0, $store->cleanup(1019));
            self::assertGreaterThanOrEqual(4, $store->cleanup(1060));
            self::assertSame(0, $store->count(1060));
        });
    }

    #[Test]
    public function handlesCorruptionInvalidInputsPrefixesAndMissingTables(): void
    {
        $this->runCoroutine(function (): void {
            $store = new DatabaseRateLimitStore($this->connection, $this->tablePrefix);
            $rule = new RateLimitRule('api', 2, 60, RateLimitAlgorithm::SlidingWindow);
            $store->attempt($rule, 'corrupt-key', 1000);
            $this->connection->execute(
                'UPDATE ' . $this->quotedTable(TableNames::RATE_LIMIT_BUCKETS)
                . ' SET timestamps = ? WHERE storage_key_hash = ?',
                ['not-json', hash('sha256', $rule->algorithm->value . "\0" . 'corrupt-key')],
            );

            try {
                $store->peek($rule, 'corrupt-key', 1000);
                self::fail('Expected RateLimitStoreException');
            } catch (RateLimitStoreException) {
                $this->addToAssertionCount(1);
            }

            try {
                $store->attempt($rule, 'corrupt-key', 1000);
                self::fail('Expected RateLimitStoreException');
            } catch (RateLimitStoreException) {
                $this->addToAssertionCount(1);
            }

            $this->connection->execute(
                'UPDATE ' . $this->quotedTable(TableNames::RATE_LIMIT_BUCKETS)
                . ' SET algorithm = ? WHERE storage_key_hash = ?',
                ['fixed', hash('sha256', $rule->algorithm->value . "\0" . 'corrupt-key')],
            );

            try {
                $store->peek($rule, 'corrupt-key', 1000);
                self::fail('Expected RateLimitStoreException');
            } catch (RateLimitStoreException) {
                $this->addToAssertionCount(1);
            }

            try {
                $store->attempt($rule, '   ', 1000);
                self::fail('Expected InvalidRateLimitException');
            } catch (InvalidRateLimitException) {
                $this->addToAssertionCount(1);
            }

            try {
                $store->clear('');
                self::fail('Expected InvalidRateLimitException');
            } catch (InvalidRateLimitException) {
                $this->addToAssertionCount(1);
            }

            try {
                $store->attempt($rule, 'key', -1);
                self::fail('Expected InvalidRateLimitException');
            } catch (InvalidRateLimitException) {
                $this->addToAssertionCount(1);
            }

            $otherSchema = $this->createExtraSchema();
            $other = new DatabaseRateLimitStore($this->connection, $otherSchema->tablePrefix());
            $fixed = new RateLimitRule('fixed', 5, 60);
            self::assertTrue($store->attempt($fixed, 'shared', 1000)->isAllowed());
            self::assertSame(1, $other->attempt($fixed, 'shared', 1000)->used);
            self::assertSame(1, $store->peek($fixed, 'shared', 1000)->used);
            self::assertTrue($other->peek($fixed, 'shared', 1000)->isAllowed());

            try {
                (new DatabaseRateLimitStore($this->connection, 'missing_tables_'))->peek($fixed, 'x', 1000);
                self::fail('Expected RateLimitStoreException');
            } catch (RateLimitStoreException) {
                $this->addToAssertionCount(1);
            }
        });
    }

    #[Test]
    public function rejectedAttemptsDoNotRewritePersistedState(): void
    {
        $this->runCoroutine(function (): void {
            $store = new DatabaseRateLimitStore($this->connection, $this->tablePrefix);
            $table = $this->quotedTable(TableNames::RATE_LIMIT_BUCKETS);

            foreach (RateLimitAlgorithm::cases() as $algorithm) {
                $rule = new RateLimitRule('no-write-' . $algorithm->value, 2, 60, $algorithm);
                $key = 'subject-' . $algorithm->value;
                self::assertTrue($store->attempt($rule, $key, 1000)->isAllowed());
                self::assertTrue($store->attempt($rule, $key, 1000)->isAllowed());

                $hash = hash('sha256', $algorithm->value . "\0" . $key);
                $before = $this->connection->query(
                    'SELECT version, used, timestamps FROM ' . $table . ' WHERE storage_key_hash = ?',
                    [$hash],
                )->first();
                self::assertNotNull($before);

                $rejected = $store->attempt($rule, $key, 1000);
                self::assertFalse($rejected->isAllowed());
                $after = $this->connection->query(
                    'SELECT version, used, timestamps FROM ' . $table . ' WHERE storage_key_hash = ?',
                    [$hash],
                )->first();
                self::assertSame($before, $after, $algorithm->value);

                $costRule = new RateLimitRule('no-write-cost-' . $algorithm->value, 1, 60, $algorithm, 2);
                $denied = $store->attempt($costRule, 'fresh-' . $algorithm->value, 1000);
                self::assertFalse($denied->isAllowed());
                $freshRow = $this->connection->query(
                    'SELECT * FROM ' . $table . ' WHERE storage_key_hash = ?',
                    [hash('sha256', $algorithm->value . "\0" . 'fresh-' . $algorithm->value)],
                )->first();
                self::assertNull($freshRow);
            }
        });
    }

    #[Test]
    public function rateLimitStoreIsAtomicUnderConcurrencyForAllAlgorithms(): void
    {
        $this->runCoroutine(function (): void {
            $primary = new DatabaseRateLimitStore($this->connection, $this->tablePrefix);
            $secondConnection = $this->connectAnother(static::DRIVER);
            $thirdConnection = $this->connectAnother(static::DRIVER);
            $stores = [
                $primary,
                new DatabaseRateLimitStore($secondConnection, $this->tablePrefix),
                new DatabaseRateLimitStore($thirdConnection, $this->tablePrefix),
            ];

            foreach (RateLimitAlgorithm::cases() as $algorithm) {
                $rule = new RateLimitRule('concurrent', 10, 60, $algorithm);
                $key = 'subject-' . $algorithm->value;
                $futures = [];

                foreach ($stores as $currentStore) {
                    $futures[] = async(static function () use ($currentStore, $rule, $key): array {
                        $workerResults = [];

                        for ($index = 0; $index < 6; $index++) {
                            $workerResults[] = $currentStore->attempt($rule, $key, 1000);
                        }

                        return $workerResults;
                    });
                }

                $results = [];

                foreach (all($futures)->await() as $workerResults) {
                    foreach ($workerResults as $result) {
                        $results[] = $result;
                    }
                }
                $allowed = array_values(array_filter(
                    $results,
                    static fn (RateLimitResult $result): bool => $result->isAllowed(),
                ));
                self::assertCount(10, $allowed, $algorithm->value);
                $used = array_map(
                    static fn (RateLimitResult $result): int => $result->used,
                    $allowed,
                );
                sort($used);
                self::assertSame(range(1, 10), $used, $algorithm->value);
                $peek = $primary->peek($rule, $key, 1000);
                self::assertFalse($peek->isAllowed(), $algorithm->value);
                self::assertSame(0, $peek->remaining, $algorithm->value);
                self::assertSame(10, $peek->used, $algorithm->value);
            }
        });
    }

    #[Test]
    public function rateLimitStoreIntegratesWithRateLimiter(): void
    {
        $this->runCoroutine(function (): void {
            $now = 1000;
            $clock = static function () use (&$now): int {
                return $now;
            };
            $store = new DatabaseRateLimitStore($this->connection, $this->tablePrefix, $clock);
            $limiter = new RateLimiter($store, $clock);

            $first = $limiter->attempt('login', 3, 60);
            self::assertTrue($first->isAllowed());
            self::assertSame(2, $first->remaining);
            self::assertSame(1020, $first->resetAt);
            $second = $limiter->attempt('login', 3, 60, RateLimitAlgorithm::SlidingWindow);
            self::assertTrue($second->isAllowed());
            self::assertSame(2, $second->remaining);
            $third = $limiter->attempt('login', 3, 60, RateLimitAlgorithm::TokenBucket);
            self::assertTrue($third->isAllowed());
            self::assertSame(2, $third->remaining);

            self::assertSame(2, $limiter->remaining('login', 3, 60));
            self::assertSame(2, $limiter->remaining('login', 3, 60, RateLimitAlgorithm::SlidingWindow));
            self::assertSame(2, $limiter->remaining('login', 3, 60, RateLimitAlgorithm::TokenBucket));

            $limiter->attempt('login', 3, 60);
            $limiter->attempt('login', 3, 60);
            $denied = $limiter->attempt('login', 3, 60);
            self::assertFalse($denied->isAllowed());
            self::assertSame(20, $denied->retryAfter);
            self::assertSame(0, $limiter->remaining('login', 3, 60));

            $limiter->reset('login');
            self::assertTrue($limiter->attempt('login', 3, 60)->isAllowed());
            self::assertSame(2, $limiter->remaining('login', 3, 60));

            $rule = new RateLimitRule('rule', 2, 60, RateLimitAlgorithm::TokenBucket);
            self::assertTrue($limiter->attemptRule($rule, 'subject')->isAllowed());
            self::assertSame(1, $limiter->checkRule($rule, 'subject')->remaining);
            $now += 60;
            self::assertTrue($limiter->attemptRule($rule, 'subject')->isAllowed());
        });
    }
}
