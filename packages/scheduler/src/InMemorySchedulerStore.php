<?php

declare(strict_types=1);

namespace Renesans\Scheduler;

use Renesans\Scheduler\Exception\InvalidSchedulerException;
use Renesans\Scheduler\Exception\SchedulerStoreException;

final class InMemorySchedulerStore implements SchedulerStoreInterface, SchedulerLockRenewalInterface
{
    /** @var array<string, int> */
    private array $lastRuns = [];

    /** @var array<string, string> */
    private array $lockOwners = [];

    /** @var array<string, int> */
    private array $lockExpirations = [];

    private readonly ?\Closure $clock;

    public function __construct(?callable $clock = null)
    {
        $this->clock = $clock === null ? null : \Closure::fromCallable($clock);
    }

    public function claimRun(string $taskName, int $timestamp): bool
    {
        $this->assertTaskName($taskName);

        $previous = $this->lastRuns[$taskName] ?? null;

        if ($previous !== null && \intdiv($previous, 60) === \intdiv($timestamp, 60)) {
            return false;
        }

        $this->lastRuns[$taskName] = $timestamp;

        return true;
    }

    public function lastRun(string $taskName): ?int
    {
        $this->assertTaskName($taskName);

        return $this->lastRuns[$taskName] ?? null;
    }

    public function clearRun(string $taskName): void
    {
        $this->assertTaskName($taskName);
        unset($this->lastRuns[$taskName]);
    }

    public function acquireLock(string $taskName, string $owner, int $ttlSeconds): bool
    {
        $this->assertTaskName($taskName);
        $this->assertOwner($owner);
        $this->assertTtl($ttlSeconds);
        $now = $this->now();
        $this->purgeExpiredLock($taskName, $now);

        if (isset($this->lockOwners[$taskName])) {
            return false;
        }

        $this->lockOwners[$taskName] = $owner;
        $this->lockExpirations[$taskName] = $now + $ttlSeconds;

        return true;
    }

    public function renewLock(string $taskName, string $owner, int $ttlSeconds): bool
    {
        $this->assertTaskName($taskName);
        $this->assertOwner($owner);
        $this->assertTtl($ttlSeconds);
        $now = $this->now();

        if (isset($this->lockExpirations[$taskName])) {
            $this->purgeExpiredLock($taskName, $now);
        }

        if (($this->lockOwners[$taskName] ?? null) !== $owner) {
            return false;
        }

        $this->lockExpirations[$taskName] = $now + $ttlSeconds;

        return true;
    }

    public function releaseLock(string $taskName, string $owner): bool
    {
        $this->assertTaskName($taskName);
        $this->assertOwner($owner);

        if (isset($this->lockExpirations[$taskName])) {
            $this->purgeExpiredLock($taskName, $this->now());
        }

        if (($this->lockOwners[$taskName] ?? null) !== $owner) {
            return false;
        }

        unset($this->lockOwners[$taskName], $this->lockExpirations[$taskName]);

        return true;
    }

    public function isLocked(string $taskName): bool
    {
        $this->assertTaskName($taskName);

        if (isset($this->lockExpirations[$taskName])) {
            $this->purgeExpiredLock($taskName, $this->now());
        }

        return isset($this->lockOwners[$taskName]);
    }

    public function lockExpiresAt(string $taskName): ?int
    {
        $this->assertTaskName($taskName);

        if (isset($this->lockExpirations[$taskName])) {
            $this->purgeExpiredLock($taskName, $this->now());
        }

        return $this->lockExpirations[$taskName] ?? null;
    }

    private function purgeExpiredLock(string $taskName, int $now): void
    {
        if (!isset($this->lockExpirations[$taskName])) {
            return;
        }

        if ($this->lockExpirations[$taskName] <= $now) {
            unset($this->lockOwners[$taskName], $this->lockExpirations[$taskName]);
        }
    }

    private function now(): int
    {
        if ($this->clock === null) {
            return \time();
        }

        $value = ($this->clock)();

        if (!\is_int($value)) {
            throw new SchedulerStoreException('In-memory scheduler store clock must return an integer timestamp');
        }

        return $value;
    }

    private function assertTaskName(string $taskName): void
    {
        if ($taskName === '' || \trim($taskName) === '') {
            throw new InvalidSchedulerException('Task name must not be empty');
        }
    }

    private function assertOwner(string $owner): void
    {
        if ($owner === '' || \trim($owner) === '') {
            throw new InvalidSchedulerException('Lock owner must not be empty');
        }
    }

    private function assertTtl(int $ttlSeconds): void
    {
        if ($ttlSeconds <= 0) {
            throw new InvalidSchedulerException('Lock TTL must be a positive number of seconds');
        }
    }
}
