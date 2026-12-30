<?php

declare(strict_types=1);

namespace Renesans\Quic\Congestion;

use InvalidArgumentException;

/**
 * Minimal NewReno-style congestion controller (slow start, congestion avoidance, loss response).
 * It accounts for bytes in flight and exposes a simple cwnd limit.
 */
final class CongestionController
{
    private float $congestionWindow;

    private float $slowStartThreshold;

    private int $bytesInFlight = 0;

    private bool $inRecovery = false;

    public function __construct(
        int $initialWindow = 14_720,
        private readonly int $maxDatagramSize = 1200,
    ) {
        if ($initialWindow < $maxDatagramSize || $maxDatagramSize <= 0) {
            throw new InvalidArgumentException('Invalid congestion controller initial window');
        }

        $this->congestionWindow = (float) $initialWindow;
        $this->slowStartThreshold = (float) \PHP_INT_MAX;
    }

    public function onPacketSent(int $bytes): void
    {
        $this->bytesInFlight += $bytes;
    }

    public function onPacketsAcked(int $bytes): void
    {
        if ($bytes <= 0) {
            return;
        }

        $this->bytesInFlight = \max(0, $this->bytesInFlight - $bytes);
        $this->inRecovery = false;

        if ($this->congestionWindow < $this->slowStartThreshold) {
            $this->congestionWindow += $bytes;
        } else {
            $this->congestionWindow += \max(
                1.0,
                ($this->maxDatagramSize * $this->maxDatagramSize) / $this->congestionWindow,
            );
        }
    }

    public function onPacketsLost(int $bytes): void
    {
        if ($bytes > 0) {
            $this->bytesInFlight = \max(0, $this->bytesInFlight - $bytes);
        }
    }

    public function onCongestionEvent(): void
    {
        if ($this->inRecovery) {
            return;
        }

        $minimum = 2 * $this->maxDatagramSize;
        $this->slowStartThreshold = \max($this->congestionWindow / 2, (float) $minimum);
        $this->congestionWindow = $this->slowStartThreshold;
        $this->inRecovery = true;
    }

    public function maxDatagramSize(): int
    {
        return $this->maxDatagramSize;
    }

    public function canSend(int $bytes): bool
    {
        return $this->bytesInFlight + $bytes <= $this->congestionWindow;
    }

    public function window(): int
    {
        return (int) \min($this->congestionWindow, (float) \PHP_INT_MAX);
    }

    public function slowStartThreshold(): int
    {
        return (int) \min($this->slowStartThreshold, (float) \PHP_INT_MAX);
    }

    public function bytesInFlight(): int
    {
        return $this->bytesInFlight;
    }
}
