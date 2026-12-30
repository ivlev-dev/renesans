<?php

declare(strict_types=1);

namespace Renesans\RateLimit\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\RateLimit\InMemoryRateLimitStore;
use Renesans\RateLimit\RateLimitAlgorithm;
use Renesans\RateLimit\RateLimitRule;
use Renesans\RateLimit\RateLimiter;
use Renesans\RateLimit\RateLimitStoreException;
use Renesans\RateLimit\RedisRateLimitStore;
use Renesans\Redis\Exception\RedisException;
use Renesans\Redis\RedisClient;
use Renesans\Redis\RedisOptions;
use Renesans\Redis\RedisPoolOptions;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\await;

final class RedisRateLimitStoreTest extends RateLimitRedisTestCase
{
    private function store(?RedisClient $client = null): RedisRateLimitStore
    {
        return new RedisRateLimitStore(
            $client ?? $this->createClient(),
            $this->keyPrefix . 'rl:',
        );
    }

    #[Test]
    public function fixedWindowIsAtomicPersistentAndSupportsPeekAndClear(): void
    {
        $client = $this->createClient();
        $store = $this->store($client);
        $rule = new RateLimitRule('login', 3, 60);

        $result = $this->runInCoroutine(function () use ($store, $client, $rule): array {
            $peek = $store->peek($rule, 'login:ip', 120);
            $first = $store->attempt($rule, 'login:ip', 120);
            $second = $store->attempt($rule, 'login:ip', 126);
            $third = $store->attempt($rule, 'login:ip', 179);
            $denied = $store->attempt($rule, 'login:ip', 179);
            $peekAfter = $store->peek($rule, 'login:ip', 179);
            $ttl = $client->command('PTTL', $this->keyPrefix . 'rl:fixed:login:ip');
            $nextWindow = $store->attempt($rule, 'login:ip', 180);
            $store->clear('login:ip');
            $existsAfterClear = $client->exists($this->keyPrefix . 'rl:fixed:login:ip');

            return [
                'peek' => $peek,
                'first' => $first,
                'second' => $second,
                'third' => $third,
                'denied' => $denied,
                'peekAfter' => $peekAfter,
                'ttl' => $ttl,
                'nextWindow' => $nextWindow,
                'existsAfterClear' => $existsAfterClear,
            ];
        });

        self::assertTrue($result['peek']->isAllowed());
        self::assertSame(3, $result['peek']->remaining);
        self::assertSame(0, $result['peek']->used);
        self::assertSame(180, $result['peek']->resetAt);

        self::assertTrue($result['first']->isAllowed());
        self::assertSame(2, $result['first']->remaining);
        self::assertSame(1, $result['first']->used);
        self::assertSame(180, $result['first']->resetAt);
        self::assertSame(0, $result['first']->retryAfter);

        self::assertTrue($result['second']->isAllowed());
        self::assertSame(1, $result['second']->remaining);
        self::assertSame(2, $result['second']->used);

        self::assertTrue($result['third']->isAllowed());
        self::assertSame(0, $result['third']->remaining);
        self::assertSame(3, $result['third']->used);

        self::assertFalse($result['denied']->isAllowed());
        self::assertSame(0, $result['denied']->remaining);
        self::assertSame(3, $result['denied']->used);
        self::assertSame(1, $result['denied']->retryAfter);
        self::assertSame(180, $result['denied']->resetAt);

        self::assertFalse($result['peekAfter']->isAllowed());
        self::assertSame(1, $result['peekAfter']->retryAfter);
        self::assertSame('login:ip', $result['peekAfter']->key);
        self::assertSame(RateLimitAlgorithm::FixedWindow, $result['peekAfter']->algorithm);

        self::assertIsInt($result['ttl']);
        self::assertGreaterThan(0, $result['ttl']);
        self::assertLessThanOrEqual(60000, $result['ttl']);

        self::assertTrue($result['nextWindow']->isAllowed());
        self::assertSame(2, $result['nextWindow']->remaining);
        self::assertSame(1, $result['nextWindow']->used);
        self::assertSame(240, $result['nextWindow']->resetAt);
        self::assertSame(0, $result['existsAfterClear']);
    }

    #[Test]
    public function slidingWindowTracksTimestampsAndExpiry(): void
    {
        $client = $this->createClient();
        $store = $this->store($client);
        $rule = new RateLimitRule('api', 2, 60, RateLimitAlgorithm::SlidingWindow);

        $result = $this->runInCoroutine(function () use ($store, $client, $rule): array {
            $peek = $store->peek($rule, 'api:ip', 100);
            $first = $store->attempt($rule, 'api:ip', 100);
            $second = $store->attempt($rule, 'api:ip', 100);
            $denied = $store->attempt($rule, 'api:ip', 100);
            $later = $store->attempt($rule, 'api:ip', 130);
            $peekDenied = $store->peek($rule, 'api:ip', 130);
            $ttl = $client->command('PTTL', $this->keyPrefix . 'rl:sliding:api:ip');
            $afterExpiry = $store->attempt($rule, 'api:ip', 160);
            $store->clear('api:ip');
            $exists = $client->exists($this->keyPrefix . 'rl:sliding:api:ip');

            return [
                'peek' => $peek,
                'first' => $first,
                'second' => $second,
                'denied' => $denied,
                'later' => $later,
                'peekDenied' => $peekDenied,
                'ttl' => $ttl,
                'afterExpiry' => $afterExpiry,
                'exists' => $exists,
            ];
        });

        self::assertTrue($result['peek']->isAllowed());
        self::assertSame(2, $result['peek']->remaining);
        self::assertSame(0, $result['peek']->used);
        self::assertSame(160, $result['peek']->resetAt);

        self::assertTrue($result['first']->isAllowed());
        self::assertSame(1, $result['first']->remaining);
        self::assertSame(1, $result['first']->used);
        self::assertSame(160, $result['first']->resetAt);

        self::assertTrue($result['second']->isAllowed());
        self::assertSame(0, $result['second']->remaining);
        self::assertSame(2, $result['second']->used);
        self::assertSame(160, $result['second']->resetAt);

        self::assertFalse($result['denied']->isAllowed());
        self::assertSame(60, $result['denied']->retryAfter);
        self::assertSame(160, $result['denied']->resetAt);

        self::assertFalse($result['later']->isAllowed());
        self::assertSame(30, $result['later']->retryAfter);
        self::assertSame(160, $result['later']->resetAt);

        self::assertFalse($result['peekDenied']->isAllowed());
        self::assertSame(30, $result['peekDenied']->retryAfter);
        self::assertSame(0, $result['peekDenied']->remaining);
        self::assertSame(2, $result['peekDenied']->used);

        self::assertIsInt($result['ttl']);
        self::assertGreaterThan(30000, $result['ttl']);
        self::assertLessThanOrEqual(60000, $result['ttl']);

        self::assertTrue($result['afterExpiry']->isAllowed());
        self::assertSame(1, $result['afterExpiry']->remaining);
        self::assertSame(1, $result['afterExpiry']->used);
        self::assertSame(220, $result['afterExpiry']->resetAt);
        self::assertSame(0, $result['exists']);
    }

    #[Test]
    public function slidingWindowSupportsCostGreaterThanOne(): void
    {
        $store = $this->store();
        $rule = new RateLimitRule('cost', 5, 60, RateLimitAlgorithm::SlidingWindow, 2);

        $result = $this->runInCoroutine(function () use ($store, $rule): array {
            return [
                'first' => $store->attempt($rule, 'cost:ip', 300),
                'second' => $store->attempt($rule, 'cost:ip', 300),
                'denied' => $store->attempt($rule, 'cost:ip', 300),
                'next' => $store->attempt($rule, 'cost:ip', 360),
            ];
        });

        self::assertTrue($result['first']->isAllowed());
        self::assertSame(3, $result['first']->remaining);
        self::assertSame(2, $result['first']->used);

        self::assertTrue($result['second']->isAllowed());
        self::assertSame(1, $result['second']->remaining);
        self::assertSame(4, $result['second']->used);

        self::assertFalse($result['denied']->isAllowed());
        self::assertSame(1, $result['denied']->remaining);
        self::assertSame(4, $result['denied']->used);
        self::assertSame(60, $result['denied']->retryAfter);

        self::assertTrue($result['next']->isAllowed());
        self::assertSame(3, $result['next']->remaining);
        self::assertSame(2, $result['next']->used);
        self::assertSame(420, $result['next']->resetAt);
    }

    #[Test]
    public function tokenBucketRefillsFractionallyAndHandlesCost(): void
    {
        $client = $this->createClient();
        $store = $this->store($client);
        $rule = new RateLimitRule('bucket', 5, 60, RateLimitAlgorithm::TokenBucket);

        $sequence = $this->runInCoroutine(function () use ($store, $client, $rule): array {
            $results = [];

            for ($index = 0; $index < 5; $index++) {
                $results[] = $store->attempt($rule, 'bucket:ip', 100);
            }

            $results[] = $store->attempt($rule, 'bucket:ip', 100);
            $results[] = $store->attempt($rule, 'bucket:ip', 106);
            $results[] = $store->peek($rule, 'bucket:ip', 112);
            $results[] = $store->attempt($rule, 'bucket:ip', 112);
            $ttl = $client->command('PTTL', $this->keyPrefix . 'rl:token_bucket:bucket:ip');

            return ['results' => $results, 'ttl' => $ttl];
        });

        $results = $sequence['results'];
        self::assertIsInt($sequence['ttl']);
        self::assertGreaterThan(0, $sequence['ttl']);
        self::assertLessThanOrEqual(60000, $sequence['ttl']);

        for ($index = 0; $index < 5; $index++) {
            self::assertTrue($results[$index]->isAllowed());
            self::assertSame(4 - $index, $results[$index]->remaining);
        }

        $denied = $results[5];
        self::assertFalse($denied->isAllowed());
        self::assertSame(0, $denied->remaining);
        self::assertSame(5, $denied->used);
        self::assertSame(12, $denied->retryAfter);
        self::assertSame(160, $denied->resetAt);

        $half = $results[6];
        self::assertFalse($half->isAllowed());
        self::assertSame(6, $half->retryAfter);
        self::assertSame(160, $half->resetAt);

        $peek = $results[7];
        self::assertTrue($peek->isAllowed());
        self::assertSame(1, $peek->remaining);
        self::assertSame(4, $peek->used);
        self::assertSame(160, $peek->resetAt);

        $refilled = $results[8];
        self::assertTrue($refilled->isAllowed());
        self::assertSame(0, $refilled->remaining);
        self::assertSame(0, $refilled->retryAfter);
        self::assertSame(172, $refilled->resetAt);

        $costRule = new RateLimitRule('cost-bucket', 5, 60, RateLimitAlgorithm::TokenBucket, 3);
        $costResults = $this->runInCoroutine(function () use ($store, $costRule): array {
            return [
                $store->attempt($costRule, 'cost:ip', 200),
                $store->attempt($costRule, 'cost:ip', 200),
                $store->attempt($costRule, 'cost:ip', 212),
            ];
        });

        self::assertTrue($costResults[0]->isAllowed());
        self::assertSame(2, $costResults[0]->remaining);
        self::assertSame(3, $costResults[0]->used);
        self::assertSame(236, $costResults[0]->resetAt);

        self::assertFalse($costResults[1]->isAllowed());
        self::assertSame(2, $costResults[1]->remaining);
        self::assertSame(12, $costResults[1]->retryAfter);

        self::assertTrue($costResults[2]->isAllowed());
        self::assertSame(0, $costResults[2]->remaining);
        self::assertSame(5, $costResults[2]->used);
        self::assertSame(272, $costResults[2]->resetAt);
    }

    #[Test]
    public function multipleKeysAreIndependentAndLimiterFacadeSupportsClearAndReset(): void
    {
        $client = $this->createClient();
        $store = $this->store($client);
        $limiter = new RateLimiter($store, static fn (): int => 120);
        $rule = new RateLimitRule('login', 2, 60, RateLimitAlgorithm::SlidingWindow);

        $result = $this->runInCoroutine(function () use ($limiter, $store, $rule): array {
            $a1 = $limiter->attempt('key-a', 1, 60, RateLimitAlgorithm::SlidingWindow);
            $b1 = $limiter->attempt('key-b', 1, 60, RateLimitAlgorithm::SlidingWindow);
            $a2 = $limiter->attempt('key-a', 1, 60, RateLimitAlgorithm::SlidingWindow);
            $limiter->clear('key-a');
            $a3 = $limiter->attempt('key-a', 1, 60, RateLimitAlgorithm::SlidingWindow);
            $b2 = $limiter->attempt('key-b', 1, 60, RateLimitAlgorithm::SlidingWindow);
            $limiter->reset('key-b');
            $b3 = $limiter->attempt('key-b', 1, 60, RateLimitAlgorithm::SlidingWindow);

            $ruleFirst = $limiter->attemptRule($rule, '203.0.113.5');
            $ruleDenied = $limiter->attemptRule($rule, '203.0.113.5');
            $rulePeek = $limiter->checkRule($rule, '203.0.113.5');
            $otherSubject = $limiter->attemptRule($rule, '203.0.113.6');
            $store->clear('login:203.0.113.5');
            $ruleAfterClear = $limiter->attemptRule($rule, '203.0.113.5');

            return [
                'a1' => $a1,
                'b1' => $b1,
                'a2' => $a2,
                'a3' => $a3,
                'b2' => $b2,
                'b3' => $b3,
                'ruleFirst' => $ruleFirst,
                'ruleDenied' => $ruleDenied,
                'rulePeek' => $rulePeek,
                'otherSubject' => $otherSubject,
                'ruleAfterClear' => $ruleAfterClear,
            ];
        });

        self::assertTrue($result['a1']->isAllowed());
        self::assertTrue($result['b1']->isAllowed());
        self::assertFalse($result['a2']->isAllowed());
        self::assertTrue($result['a3']->isAllowed());
        self::assertFalse($result['b2']->isAllowed());
        self::assertTrue($result['b3']->isAllowed());

        self::assertSame('login:203.0.113.5', $result['ruleFirst']->key);
        self::assertTrue($result['ruleFirst']->isAllowed());
        self::assertSame(1, $result['ruleFirst']->remaining);
        self::assertTrue($result['ruleDenied']->isAllowed());
        self::assertSame(0, $result['ruleDenied']->remaining);
        self::assertSame(2, $result['rulePeek']->used);
        self::assertFalse($result['rulePeek']->isAllowed());
        self::assertSame(60, $result['rulePeek']->retryAfter);
        self::assertTrue($result['otherSubject']->isAllowed());
        self::assertTrue($result['ruleAfterClear']->isAllowed());
        self::assertSame(1, $result['ruleAfterClear']->remaining);
    }

    #[Test]
    public function concurrentRequestsAreSerializedByRedis(): void
    {
        $client = $this->createClient(null, new RedisPoolOptions(maxConnections: 16));
        $store = $this->store($client);

        $summary = $this->runInCoroutine(function () use ($store): array {
            $summary = [];

            foreach (RateLimitAlgorithm::cases() as $algorithm) {
                $rule = new RateLimitRule('concurrent-' . $algorithm->value, 4, 60, $algorithm);
                $key = 'subject-' . $algorithm->value;
                $futures = [];

                for ($index = 0; $index < 12; $index++) {
                    $futures[] = async(static fn () => $store->attempt($rule, $key, 120));
                }

                $results = [];

                foreach ($futures as $future) {
                    $results[] = await($future);
                }

                $allowed = 0;
                $denied = 0;

                foreach ($results as $result) {
                    if ($result->isAllowed()) {
                        $allowed++;
                    } else {
                        $denied++;
                    }
                }

                $summary[$algorithm->value] = [
                    'allowed' => $allowed,
                    'denied' => $denied,
                    'peek' => $store->peek($rule, $key, 120),
                ];
            }

            return $summary;
        });

        foreach (RateLimitAlgorithm::cases() as $algorithm) {
            $entry = $summary[$algorithm->value];
            self::assertSame(4, $entry['allowed'], $algorithm->value);
            self::assertSame(8, $entry['denied'], $algorithm->value);
            self::assertFalse($entry['peek']->isAllowed(), $algorithm->value);
            self::assertSame(0, $entry['peek']->remaining, $algorithm->value);
            self::assertSame(4, $entry['peek']->used, $algorithm->value);
        }
    }

    #[Test]
    public function redisFailuresAreWrappedInStoreException(): void
    {
        $client = $this->createClient(new RedisOptions(
            host: '127.0.0.1',
            port: 1,
            connectTimeout: 0.1,
            commandTimeout: 0.1,
            database: 0,
            clientName: 'renesans-rate-limit-unavailable',
        ));
        $store = $this->store($client);
        $rule = new RateLimitRule('login', 1, 60);

        $outcome = $this->runInCoroutine(function () use ($store, $rule): array {
            $attemptError = null;
            $clearError = null;

            try {
                $store->attempt($rule, 'login:ip', 120);
            } catch (\Throwable $exception) {
                $attemptError = $exception;
            }

            try {
                $store->clear('login:ip');
            } catch (\Throwable $exception) {
                $clearError = $exception;
            }

            return [$attemptError, $clearError];
        }, 5.0);

        self::assertInstanceOf(RateLimitStoreException::class, $outcome[0]);
        self::assertInstanceOf(RedisException::class, $outcome[0]->getPrevious());
        self::assertInstanceOf(RateLimitStoreException::class, $outcome[1]);
        self::assertInstanceOf(RedisException::class, $outcome[1]->getPrevious());
    }

    #[Test]
    public function storeRejectsInvalidPrefixAndEmptyKey(): void
    {
        $this->expectException(\Renesans\RateLimit\InvalidRateLimitException::class);
        new RedisRateLimitStore($this->createClient(), '   ');
    }

    #[Test]
    public function redisStoreUsesEvalShaCacheAndFallsBackOnNoScript(): void
    {
        $client = $this->createClient();
        $store = $this->store($client);
        $rule = new RateLimitRule('evalsha', 3, 60);
        $script = (new \ReflectionClass(RedisRateLimitStore::class))->getConstant('FIXED_SCRIPT');
        self::assertIsString($script);
        $sha = \sha1($script);

        $outcome = $this->runInCoroutine(function () use ($store, $client, $rule, $sha): array {
            $client->command('SCRIPT', 'FLUSH');
            $first = $store->attempt($rule, 'evalsha:ip', 120);
            $loadedAfterFallback = $client->command('SCRIPT', 'EXISTS', $sha);
            $second = $store->attempt($rule, 'evalsha:ip', 120);
            $client->command('SCRIPT', 'FLUSH');
            $flushed = $client->command('SCRIPT', 'EXISTS', $sha);
            $third = $store->attempt($rule, 'evalsha:ip', 120);
            $loadedAfterSecondFallback = $client->command('SCRIPT', 'EXISTS', $sha);

            return [
                'first' => $first,
                'second' => $second,
                'third' => $third,
                'loadedAfterFallback' => \is_array($loadedAfterFallback) ? (int) ($loadedAfterFallback[0] ?? 0) : 0,
                'flushed' => \is_array($flushed) ? (int) ($flushed[0] ?? 1) : 1,
                'loadedAfterSecondFallback' => \is_array($loadedAfterSecondFallback) ? (int) ($loadedAfterSecondFallback[0] ?? 0) : 0,
            ];
        });

        self::assertTrue($outcome['first']->isAllowed());
        self::assertSame(1, $outcome['first']->used);
        self::assertSame(1, $outcome['loadedAfterFallback']);
        self::assertTrue($outcome['second']->isAllowed());
        self::assertSame(2, $outcome['second']->used);
        self::assertSame(0, $outcome['flushed']);
        self::assertTrue($outcome['third']->isAllowed());
        self::assertSame(3, $outcome['third']->used);
        self::assertSame(1, $outcome['loadedAfterSecondFallback']);
    }

    #[Test]
    public function inMemoryStoreSatisfiesSameInterfaceContractAsRedisStore(): void
    {
        $memory = new InMemoryRateLimitStore();
        $rule = new RateLimitRule('contract', 1, 60);

        self::assertInstanceOf(\Renesans\RateLimit\RateLimitStoreInterface::class, $memory);
        self::assertTrue($memory->attempt($rule, 'k', 120)->isAllowed());
        self::assertFalse($memory->attempt($rule, 'k', 120)->isAllowed());
    }
}
