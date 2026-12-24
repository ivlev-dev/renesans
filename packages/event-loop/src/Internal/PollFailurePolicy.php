<?php

declare(strict_types=1);

namespace Renesans\EventLoop\Internal;

/**
 * @internal
 */
final class PollFailurePolicy
{
    private const BASE_DELAY_NS = 1_000_000;

    private const MAX_DELAY_NS = 100_000_000;

    private const MAX_EXPONENT = 7;

    private int $totalFailures = 0;

    private int $consecutiveFailures = 0;

    private int $backoffSleeps = 0;

    public function recordFailure(): int
    {
        $this->totalFailures++;
        $this->consecutiveFailures++;
        $exponent = \min($this->consecutiveFailures - 1, self::MAX_EXPONENT);

        return \min(self::MAX_DELAY_NS, self::BASE_DELAY_NS << $exponent);
    }

    public function recordSuccess(): void
    {
        $this->consecutiveFailures = 0;
    }

    public function recordBackoffSleep(): void
    {
        $this->backoffSleeps++;
    }

    public function totalFailures(): int
    {
        return $this->totalFailures;
    }

    public function consecutiveFailures(): int
    {
        return $this->consecutiveFailures;
    }

    public function backoffSleeps(): int
    {
        return $this->backoffSleeps;
    }
}
