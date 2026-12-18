<?php

declare(strict_types=1);

namespace Renesans\Redis;

final class RedisPoolOptions
{
    public function __construct(
        public readonly int $maxConnections = 10,
        public readonly int $minConnections = 0,
        public readonly int $maxIdle = 10,
        public readonly float $idleTimeout = 60.0,
        public readonly float $acquireTimeout = 5.0,
    ) {
        if ($this->maxConnections < 1) {
            throw new \InvalidArgumentException('Max connections must be at least 1');
        }

        if ($this->minConnections < 0) {
            throw new \InvalidArgumentException('Min connections must not be negative');
        }

        if ($this->minConnections > $this->maxConnections) {
            throw new \InvalidArgumentException('Min connections must not exceed max connections');
        }

        if ($this->maxIdle < 0) {
            throw new \InvalidArgumentException('Max idle must not be negative');
        }

        if (!is_finite($this->idleTimeout) || $this->idleTimeout < 0.0) {
            throw new \InvalidArgumentException('Idle timeout must be a finite non-negative number');
        }

        if (!is_finite($this->acquireTimeout) || $this->acquireTimeout <= 0.0) {
            throw new \InvalidArgumentException('Acquire timeout must be a finite positive number');
        }
    }
}
