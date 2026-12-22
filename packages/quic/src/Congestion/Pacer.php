<?php

declare(strict_types=1);

namespace Renesans\Quic\Congestion;

use InvalidArgumentException;

/**
 * Simple byte-token-bucket pacer for QUIC 1-RTT sending.
 */
final class Pacer
{
    private float $tokens;

    private ?float $lastRefill;

    public function __construct(
        float $capacity = 12_000.0,
        private readonly float $gain = 1.25,
        ?float $now = null,
    ) {
        if ($capacity <= 0.0 || $gain <= 0.0) {
            throw new InvalidArgumentException('Pacer capacity and gain must be positive');
        }

        $this->capacity = $capacity;
        $this->tokens = $capacity;
        $this->lastRefill = $now;
    }

    private float $capacity;

    public function setCapacity(float $capacity): void
    {
        if ($capacity <= 0.0) {
            throw new InvalidArgumentException('Pacer capacity must be positive');
        }

        $this->capacity = $capacity;
        $this->tokens = \min($this->tokens, $this->capacity);
    }

    public function canSendBurst(int $bytes): bool
    {
        return $bytes <= 0 || $this->tokens >= (float) $bytes;
    }

    public function onAck(int $acknowledgedBytes): void
    {
        if ($acknowledgedBytes > 0) {
            $this->tokens = \min($this->capacity, $this->tokens + $acknowledgedBytes * $this->gain);
        }
    }

    private function refill(float $now, float $rate): void
    {
        if ($this->lastRefill === null) {
            $this->lastRefill = $now;

            return;
        }

        if ($now > $this->lastRefill && $rate > 0.0) {
            $this->tokens = \min($this->capacity, $this->tokens + ($now - $this->lastRefill) * $rate);
        }

        if ($now > $this->lastRefill) {
            $this->lastRefill = $now;
        }
    }

    public function canSend(float $now, int $bytes, float $rate): bool
    {
        if ($bytes <= 0) {
            return true;
        }

        $this->refill($now, $rate);

        return $this->tokens >= (float) $bytes;
    }

    public function onPacketSent(int $bytes): void
    {
        $this->tokens = \max(0.0, $this->tokens - (float) \max(0, $bytes));
    }

    public function delay(float $now, int $bytes, float $rate): float
    {
        if ($bytes <= 0 || $rate <= 0.0) {
            return 0.0;
        }

        $this->refill($now, $rate);

        if ($this->tokens >= (float) $bytes) {
            return 0.0;
        }

        return ((float) $bytes - $this->tokens) / $rate;
    }

    public function tokens(): float
    {
        return $this->tokens;
    }
}
