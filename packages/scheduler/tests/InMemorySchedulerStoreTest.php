<?php

declare(strict_types=1);

namespace Renesans\Scheduler\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Scheduler\Exception\InvalidSchedulerException;
use Renesans\Scheduler\Exception\SchedulerStoreException;
use Renesans\Scheduler\InMemorySchedulerStore;

final class InMemorySchedulerStoreTest extends TestCase
{
    #[Test]
    public function tracksLastRunOncePerMinute(): void
    {
        $store = new InMemorySchedulerStore();
        $timestamp = 1_750_000_020;

        self::assertNull($store->lastRun('task'));
        self::assertTrue($store->claimRun('task', $timestamp));
        self::assertSame($timestamp, $store->lastRun('task'));
        self::assertFalse($store->claimRun('task', $timestamp + 10));
        self::assertSame($timestamp, $store->lastRun('task'));
        self::assertTrue($store->claimRun('task', $timestamp + 60));
        self::assertSame($timestamp + 60, $store->lastRun('task'));
        self::assertTrue($store->claimRun('other', $timestamp));
        self::assertSame($timestamp, $store->lastRun('other'));

        $store->clearRun('task');
        self::assertNull($store->lastRun('task'));
        self::assertTrue($store->claimRun('task', $timestamp));
    }

    #[Test]
    public function acquiresLocksWithOwnerAndExpiresByTtl(): void
    {
        $now = 1_000;
        $store = new InMemorySchedulerStore(static function () use (&$now): int {
            return $now;
        });

        self::assertFalse($store->isLocked('task'));
        self::assertTrue($store->acquireLock('task', 'owner-a', 10));
        self::assertTrue($store->isLocked('task'));
        self::assertSame(1_010, $store->lockExpiresAt('task'));
        self::assertFalse($store->acquireLock('task', 'owner-b', 10));
        self::assertFalse($store->releaseLock('task', 'owner-b'));
        self::assertTrue($store->isLocked('task'));

        $now = 1_009;
        self::assertTrue($store->isLocked('task'));

        $now = 1_010;
        self::assertFalse($store->isLocked('task'));
        self::assertNull($store->lockExpiresAt('task'));
        self::assertTrue($store->acquireLock('task', 'owner-b', 5));
        self::assertSame(1_015, $store->lockExpiresAt('task'));
        self::assertTrue($store->releaseLock('task', 'owner-b'));
        self::assertFalse($store->isLocked('task'));
        self::assertFalse($store->releaseLock('task', 'owner-b'));
    }

    #[Test]
    public function absentLockOperationsDoNotInvokeClock(): void
    {
        $calls = 0;
        $store = new InMemorySchedulerStore(static function () use (&$calls): int {
            $calls++;

            return 1_000;
        });

        self::assertFalse($store->releaseLock('task', 'owner'));
        self::assertFalse($store->isLocked('task'));
        self::assertNull($store->lockExpiresAt('task'));
        self::assertSame(0, $calls);

        self::assertTrue($store->acquireLock('task', 'owner', 5));
        self::assertSame(1, $calls);
        self::assertTrue($store->isLocked('task'));
        self::assertSame(1_005, $store->lockExpiresAt('task'));
        self::assertSame(3, $calls);
    }

    #[Test]
    public function rejectsInvalidArgumentsAndClockResults(): void
    {
        $store = new InMemorySchedulerStore();

        foreach ([
            static fn () => $store->claimRun('', 1),
            static fn () => $store->claimRun('   ', 1),
            static fn () => $store->lastRun(''),
            static fn () => $store->clearRun(''),
            static fn () => $store->acquireLock('task', '', 10),
            static fn () => $store->acquireLock('task', 'owner', 0),
            static fn () => $store->acquireLock('task', 'owner', -5),
            static fn () => $store->releaseLock('', 'owner'),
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

        $badClock = new InMemorySchedulerStore(static fn (): string => 'not-an-int');

        try {
            $badClock->acquireLock('task', 'owner', 5);
            self::fail('Expected store exception');
        } catch (SchedulerStoreException $error) {
            self::assertNotSame('', $error->getMessage());
        }
    }

    #[Test]
    public function renewsLockOnlyForOwner(): void
    {
        $now = 1000;
        $store = new InMemorySchedulerStore(static function () use (&$now): int {
            return $now;
        });

        self::assertTrue($store->acquireLock('task', 'owner', 5));
        $now = 1003;
        self::assertTrue($store->renewLock('task', 'owner', 5));
        $now = 1007;
        self::assertTrue($store->isLocked('task'));
        self::assertFalse($store->renewLock('task', 'other', 5));
        $now = 1008;
        self::assertFalse($store->isLocked('task'));
    }
}
