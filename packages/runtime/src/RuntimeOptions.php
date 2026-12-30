<?php

declare(strict_types=1);

namespace Renesans\Runtime;

use InvalidArgumentException;

final readonly class RuntimeOptions
{
    public function __construct(
        public int $workers = 1,
        public float $gracefulTimeout = 10.0,
        public ?int $maxRestarts = 5,
        public float $restartBackoff = 0.1,
        public float $maxRestartBackoff = 5.0,
        public float $restartResetSeconds = 60.0,
        public ?int $memoryLimitMb = null,
        public float $memoryCheckInterval = 0.5,
        public float $startupTimeout = 10.0,
        public float $reloadTimeout = 30.0,
        public int $maxReloadAttempts = 3,
        public ?float $commandReadyFallback = null,
    ) {
        if ($this->workers < 1) {
            throw new InvalidArgumentException('Workers count must be at least 1');
        }

        self::validateNonNegativeFloat($this->gracefulTimeout, 'Graceful timeout');
        self::validateNonNegativeFloat($this->restartBackoff, 'Restart backoff');
        self::validateNonNegativeFloat($this->maxRestartBackoff, 'Max restart backoff');
        self::validateNonNegativeFloat($this->restartResetSeconds, 'Restart reset seconds');
        self::validateNonNegativeFloat($this->memoryCheckInterval, 'Memory check interval');
        self::validateNonNegativeFloat($this->startupTimeout, 'Startup timeout');
        self::validateNonNegativeFloat($this->reloadTimeout, 'Reload timeout');

        if ($this->gracefulTimeout <= 0.0) {
            throw new InvalidArgumentException('Graceful timeout must be greater than 0');
        }

        if ($this->maxRestarts === null) {
            throw new InvalidArgumentException('Max restarts must be greater than or equal to 0');
        }

        if ($this->maxRestarts < 0) {
            throw new InvalidArgumentException('Max restarts must be greater than or equal to 0');
        }

        if ($this->memoryLimitMb !== null && $this->memoryLimitMb < 1) {
            throw new InvalidArgumentException('Memory limit must be null or at least 1 MB');
        }

        if ($this->memoryCheckInterval <= 0.0) {
            throw new InvalidArgumentException('Memory check interval must be greater than 0');
        }

        if ($this->startupTimeout <= 0.0) {
            throw new InvalidArgumentException('Startup timeout must be greater than 0');
        }

        if ($this->reloadTimeout <= 0.0) {
            throw new InvalidArgumentException('Reload timeout must be greater than 0');
        }

        if ($this->maxReloadAttempts < 0) {
            throw new InvalidArgumentException('Max reload attempts must be greater than or equal to 0');
        }

        if ($this->commandReadyFallback !== null && (!\is_finite($this->commandReadyFallback) || $this->commandReadyFallback <= 0.0)) {
            throw new InvalidArgumentException('Command ready fallback must be null or a positive finite number');
        }
    }

    private static function validateNonNegativeFloat(float $value, string $name): void
    {
        if (!\is_finite($value) || $value < 0.0) {
            throw new InvalidArgumentException($name . ' must be a finite non-negative number');
        }
    }
}
