<?php

declare(strict_types=1);

namespace Renesans\Server\Internal;

final class AcceptFailurePolicy
{
    private const BASE_DELAY_SECONDS = 0.01;

    private const MAX_DELAY_SECONDS = 1.0;

    private const MAX_EXPONENT = 7;

    private int $totalFailures = 0;

    private int $consecutiveFailures = 0;

    private int $backoffCount = 0;

    public function recordFailure(): float
    {
        $this->totalFailures++;
        $this->consecutiveFailures++;
        $this->backoffCount++;
        $exponent = \min($this->consecutiveFailures - 1, self::MAX_EXPONENT);

        return \min(self::MAX_DELAY_SECONDS, self::BASE_DELAY_SECONDS * (2 ** $exponent));
    }

    public function recordSuccess(): void
    {
        $this->consecutiveFailures = 0;
    }

    public function totalFailures(): int
    {
        return $this->totalFailures;
    }

    public function consecutiveFailures(): int
    {
        return $this->consecutiveFailures;
    }

    public function backoffCount(): int
    {
        return $this->backoffCount;
    }
}
