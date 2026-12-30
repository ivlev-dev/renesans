<?php

declare(strict_types=1);

namespace Renesans\Scheduler;

interface SchedulerLockRenewalInterface
{
    public function renewLock(string $taskName, string $owner, int $ttlSeconds): bool;
}
