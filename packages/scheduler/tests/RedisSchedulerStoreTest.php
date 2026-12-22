<?php

declare(strict_types=1);

namespace Renesans\Scheduler\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\Coroutine\Future;
use Renesans\Redis\RedisClient;
use Renesans\Scheduler\Exception\InvalidSchedulerException;
use Renesans\Scheduler\Exception\SchedulerStoreException;
use Renesans\Scheduler\RedisSchedulerStore;
use Renesans\Scheduler\Scheduler;
use Renesans\Scheduler\TaskStatus;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\await;
use function Renesans\Coroutine\delay;

final class RedisSchedulerStoreTest extends SchedulerRedisTestCase
{
    private function store(?RedisClient $client = null, string $prefix = 's:'): RedisSchedulerStore
    {
        return new RedisSchedulerStore($client ?? $this->createClient(), $this->keyPrefix . $prefix);
    }

    #[Test]
    public function claimsRunOncePerMinuteWithConcurrentCoroutines(): void
    {
        $client = $this->createClient();
        $storeA = $this->store($client, 'claim:');
        $storeB = $this->store($this->createClient(), 'claim:');
        $timestamp = $this->utcTimestamp('2025-06-15 10:00:00');

        $result = $this->runInCoroutine(function () use ($storeA, $storeB, $timestamp): array {
            $futures = [];

            for ($index = 0; $index < 8; $index++) {
                $futures[] = async(static fn (): bool => $storeA->claimRun('task', $timestamp + $index));
            }

            $outcomes = await(Future::all($futures));
            $winners = \count(\array_filter($outcomes, static fn (mixed $won): bool => $won === true));
            $lastAfterConcurrent = $storeB->lastRun('task');
            $secondClientClaim = $storeB->claimRun('task', $timestamp + 30);
            $nextMinuteClaim = $storeB->claimRun('task', $timestamp + 60);
            $lastAfterNextMinute = $storeA->lastRun('task');
            $storeA->clearRun('task');
            $afterClear = $storeB->lastRun('task');
            $reclaimed = $storeA->claimRun('task', $timestamp + 30);

            return [
                'winners' => $winners,
                'lastAfterConcurrent' => $lastAfterConcurrent,
                'secondClientClaim' => $secondClientClaim,
                'nextMinuteClaim' => $nextMinuteClaim,
                'lastAfterNextMinute' => $lastAfterNextMinute,
                'afterClear' => $afterClear,
                'reclaimed' => $reclaimed,
            ];
        });

        self::assertSame(1, $result['winners']);
        self::assertNotNull($result['lastAfterConcurrent']);
        self::assertGreaterThanOrEqual($timestamp, $result['lastAfterConcurrent']);
        self::assertFalse($result['secondClientClaim']);
        self::assertTrue($result['nextMinuteClaim']);
        self::assertSame($timestamp + 60, $result['lastAfterNextMinute']);
        self::assertNull($result['afterClear']);
        self::assertTrue($result['reclaimed']);
    }

    #[Test]
    public function acquiresAtomicTtlLockAndReleasesOnlyForOwner(): void
    {
        $clientA = $this->createClient();
        $clientB = $this->createClient();
        $storeA = $this->store($clientA, 'lock:');
        $storeB = $this->store($clientB, 'lock:');

        $result = $this->runInCoroutine(function () use ($storeA, $storeB, $clientA, $clientB): array {
            $first = $storeA->acquireLock('job', 'owner-a', 5);
            $second = $storeB->acquireLock('job', 'owner-b', 5);
            $lockedA = $storeA->isLocked('job');
            $lockedB = $storeB->isLocked('job');
            $wrongRelease = $storeB->releaseLock('job', 'owner-b');
            $stillLocked = $storeA->isLocked('job');
            $rightRelease = $storeB->releaseLock('job', 'owner-a');
            $afterRelease = $storeA->isLocked('job');

            $ttlAcquired = $storeA->acquireLock('ttl-job', 'owner-a', 1);
            $ttl = $clientA->ttl($this->keyPrefix . 'lock:lock:ttl-job');
            $ownerStored = $clientB->get($this->keyPrefix . 'lock:lock:ttl-job');
            delay(1.15);
            $expired = $storeB->isLocked('ttl-job');
            $reacquired = $storeB->acquireLock('ttl-job', 'owner-b', 5);
            $releasedByB = $storeB->releaseLock('ttl-job', 'owner-b');

            return [
                'first' => $first,
                'second' => $second,
                'lockedA' => $lockedA,
                'lockedB' => $lockedB,
                'wrongRelease' => $wrongRelease,
                'stillLocked' => $stillLocked,
                'rightRelease' => $rightRelease,
                'afterRelease' => $afterRelease,
                'ttlAcquired' => $ttlAcquired,
                'ttl' => $ttl,
                'ownerStored' => $ownerStored,
                'expired' => $expired,
                'reacquired' => $reacquired,
                'releasedByB' => $releasedByB,
            ];
        });

        self::assertTrue($result['first']);
        self::assertFalse($result['second']);
        self::assertTrue($result['lockedA']);
        self::assertTrue($result['lockedB']);
        self::assertFalse($result['wrongRelease']);
        self::assertTrue($result['stillLocked']);
        self::assertTrue($result['rightRelease']);
        self::assertFalse($result['afterRelease']);
        self::assertTrue($result['ttlAcquired']);
        self::assertGreaterThan(0, $result['ttl']);
        self::assertSame('owner-a', $result['ownerStored']);
        self::assertFalse($result['expired']);
        self::assertTrue($result['reacquired']);
        self::assertTrue($result['releasedByB']);
    }

    #[Test]
    public function wrapsRedisErrorsAndRejectsInvalidInput(): void
    {
        try {
            new RedisSchedulerStore($this->createClient(), '   ');
            self::fail('Expected invalid scheduler exception');
        } catch (InvalidSchedulerException $error) {
            self::assertNotSame('', $error->getMessage());
        }

        $store = $this->store($this->createClient(), 'errors:');

        foreach ([
            static fn () => $store->claimRun('', 1),
            static fn () => $store->lastRun(''),
            static fn () => $store->clearRun(''),
            static fn () => $store->acquireLock('task', '', 5),
            static fn () => $store->acquireLock('task', 'owner', 0),
            static fn () => $store->releaseLock('task', ''),
            static fn () => $store->isLocked(''),
        ] as $callback) {
            try {
                $callback();
                self::fail('Expected invalid scheduler exception');
            } catch (InvalidSchedulerException $error) {
                self::assertNotSame('', $error->getMessage());
            }
        }

        try {
            $store->claimRun('outside-coroutine', 1_750_000_000);
            self::fail('Expected scheduler store exception');
        } catch (SchedulerStoreException $error) {
            self::assertNotSame('', $error->getMessage());
        }

        $this->runInCoroutine(function () use ($store): void {
            $client = $this->createClient();
            $client->set($this->keyPrefix . 'errors:last:broken', 'not-a-timestamp');

            try {
                $store->lastRun('broken');
                self::fail('Expected scheduler store exception');
            } catch (SchedulerStoreException $error) {
                self::assertStringContainsString('timestamp', $error->getMessage());
            }
        });
    }

    #[Test]
    public function integratesWithSchedulerForDedupAndLocking(): void
    {
        $prefix = 'scheduler:';
        $storeA = $this->store($this->createClient(), $prefix);
        $storeB = $this->store($this->createClient(), $prefix);
        $schedulerA = new Scheduler($storeA, $this->loop);
        $schedulerB = new Scheduler($storeB, $this->loop);
        $calls = 0;
        $task = static function () use (&$calls): void {
            $calls++;
        };
        $schedulerA->add('shared', '* * * * *', $task, null, true, 60);
        $schedulerB->add('shared', '* * * * *', $task, null, true, 60);
        $timestamp = $this->utcTimestamp('2025-06-15 10:00:00');

        $result = $this->runInCoroutine(function () use ($schedulerA, $schedulerB, $timestamp): array {
            $first = $schedulerA->runDue($timestamp);
            $second = $schedulerB->runDue($timestamp + 5);
            $nextMinute = $schedulerA->runDue($timestamp + 60);

            return [
                'first' => $first,
                'second' => $second,
                'nextMinute' => $nextMinute,
            ];
        });

        self::assertCount(1, $result['first']);
        self::assertSame(TaskStatus::Success, $result['first'][0]->status);
        self::assertCount(1, $result['second']);
        self::assertSame(TaskStatus::Skipped, $result['second'][0]->status);
        self::assertCount(1, $result['nextMinute']);
        self::assertSame(TaskStatus::Success, $result['nextMinute'][0]->status);
        self::assertSame(2, $calls);
        self::assertFalse($this->runInCoroutine(static fn (): bool => $storeA->isLocked('shared')));
    }

    private function utcTimestamp(string $dateTime): int
    {
        return (new \DateTimeImmutable($dateTime, new \DateTimeZone('UTC')))->getTimestamp();
    }
}
