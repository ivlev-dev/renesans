<?php

declare(strict_types=1);

namespace Renesans\Scheduler;

interface SchedulerStoreInterface
{
    public function claimRun(string $taskName, int $timestamp): bool;

    public function lastRun(string $taskName): ?int;

    public function clearRun(string $taskName): void;

    public function acquireLock(string $taskName, string $owner, int $ttlSeconds): bool;

    public function releaseLock(string $taskName, string $owner): bool;

    public function isLocked(string $taskName): bool;
}
