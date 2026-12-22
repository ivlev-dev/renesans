<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

use InvalidArgumentException;

/**
 * Single-process in-memory 0-RTT replay cache.
 */
final class InMemoryEarlyDataReplayCache implements EarlyDataReplayCache
{
    /** @var array<string, int> ticket => expiresAt */
    private array $claims = [];

    /**
     * @param (\Closure(): int)|null $clock optional clock returning unix time (for tests)
     */
    public function __construct(private readonly ?\Closure $clock = null)
    {
    }

    public function claim(string $ticket, int $expiresAt): bool
    {
        return $this->claimAt($ticket, $expiresAt, $this->now());
    }

    public function claimAt(string $ticket, int $expiresAt, int $now): bool
    {
        if ($ticket === '') {
            throw new InvalidArgumentException('Session ticket must not be empty');
        }

        if ($expiresAt <= $now) {
            return false;
        }

        $this->prune($now);
        $existingExpiry = $this->claims[$ticket] ?? null;

        if ($existingExpiry !== null && $existingExpiry > $now) {
            return false;
        }

        $this->claims[$ticket] = $expiresAt;

        return true;
    }

    public function claimCount(): int
    {
        $this->prune($this->now());

        return \count($this->claims);
    }

    private function now(): int
    {
        return $this->clock !== null ? ($this->clock)() : \time();
    }

    private function prune(int $now): void
    {
        foreach ($this->claims as $ticket => $expiresAt) {
            if ($expiresAt <= $now) {
                unset($this->claims[$ticket]);
            }
        }
    }
}
