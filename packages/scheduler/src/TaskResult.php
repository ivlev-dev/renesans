<?php

declare(strict_types=1);

namespace Renesans\Scheduler;

final readonly class TaskResult
{
    public function __construct(
        public string $taskName,
        public TaskStatus $status,
        public int $startedAt,
        public float $durationSeconds,
        public ?\Throwable $error = null,
    ) {
    }

    public function isSuccess(): bool
    {
        return $this->status === TaskStatus::Success;
    }

    public function isFailed(): bool
    {
        return $this->status === TaskStatus::Failed;
    }

    public function isSkipped(): bool
    {
        return $this->status === TaskStatus::Skipped;
    }

    public function isLocked(): bool
    {
        return $this->status === TaskStatus::Locked;
    }
}
