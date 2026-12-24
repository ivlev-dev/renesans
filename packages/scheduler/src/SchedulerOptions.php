<?php

declare(strict_types=1);

namespace Renesans\Scheduler;

use Renesans\Scheduler\Exception\InvalidSchedulerException;

final class SchedulerOptions
{
    public function __construct(
        public readonly float $tickIntervalSeconds = 1.0,
        public readonly ?int $maxIterations = null,
        public readonly ?float $maxRuntimeSeconds = null,
        public readonly bool $runImmediately = true,
        public readonly ?float $taskTimeoutSeconds = 300.0,
    ) {
        if (!\is_finite($this->tickIntervalSeconds) || $this->tickIntervalSeconds <= 0.0) {
            throw new InvalidSchedulerException('Tick interval must be a finite positive number');
        }

        if ($this->maxIterations !== null && $this->maxIterations < 1) {
            throw new InvalidSchedulerException('Max iterations must be at least 1');
        }

        if ($this->maxRuntimeSeconds !== null
            && (!\is_finite($this->maxRuntimeSeconds) || $this->maxRuntimeSeconds <= 0.0)
        ) {
            throw new InvalidSchedulerException('Max runtime must be a finite positive number');
        }

        if ($this->taskTimeoutSeconds !== null
            && (!\is_finite($this->taskTimeoutSeconds) || $this->taskTimeoutSeconds <= 0.0)
        ) {
            throw new InvalidSchedulerException('Task timeout must be a finite positive number');
        }
    }
}
