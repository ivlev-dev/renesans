<?php

declare(strict_types=1);

namespace Renesans\Queue;

use InvalidArgumentException;

final readonly class JobResult
{
    public function __construct(
        public string $id,
        public string $queue,
        public string $jobClass,
        public JobStatus $status,
        public int $attempts,
        public float $duration,
        public ?string $errorClass = null,
        public ?string $errorMessage = null,
    ) {
        if ($this->attempts < 0) {
            throw new InvalidArgumentException('Job result attempts must not be negative');
        }

        if (!is_finite($this->duration) || $this->duration < 0.0) {
            throw new InvalidArgumentException('Job result duration must be a non-negative finite number');
        }
    }

    public function isSuccess(): bool
    {
        return $this->status === JobStatus::Done;
    }

    public function isFailed(): bool
    {
        return $this->status === JobStatus::Failed || $this->status === JobStatus::DeadLetter;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'queue' => $this->queue,
            'jobClass' => $this->jobClass,
            'status' => $this->status->value,
            'attempts' => $this->attempts,
            'duration' => $this->duration,
            'errorClass' => $this->errorClass,
            'errorMessage' => $this->errorMessage,
        ];
    }
}
