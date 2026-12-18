<?php

declare(strict_types=1);

namespace Renesans\Queue;

use InvalidArgumentException;

final readonly class WorkerOptions
{
    public function __construct(
        public int $maxJobs = 0,
        public ?float $maxTime = null,
        public int $memoryLimitBytes = 0,
        public float $sleepSeconds = 0.1,
        public ?int $visibilityTimeout = null,
    ) {
        if ($this->maxJobs < 0) {
            throw new InvalidArgumentException('Worker max jobs must not be negative');
        }

        if ($this->maxTime !== null && (!is_finite($this->maxTime) || $this->maxTime < 0.0)) {
            throw new InvalidArgumentException('Worker max time must be a non-negative finite number');
        }

        if ($this->memoryLimitBytes < 0) {
            throw new InvalidArgumentException('Worker memory limit must not be negative');
        }

        if (!is_finite($this->sleepSeconds) || $this->sleepSeconds < 0.0) {
            throw new InvalidArgumentException('Worker sleep seconds must be a non-negative finite number');
        }

        if ($this->visibilityTimeout !== null && $this->visibilityTimeout < 1) {
            throw new InvalidArgumentException('Worker visibility timeout must be at least 1 second');
        }
    }
}
