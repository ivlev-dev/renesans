<?php

declare(strict_types=1);

namespace Renesans\Observability\Tests\Support;

use Renesans\Observability\Tracing\ClockInterface;

final class FakeClock implements ClockInterface
{
    public function __construct(public float $now = 1700000000.0)
    {
    }

    public function now(): float
    {
        return $this->now;
    }

    public function advance(float $seconds): void
    {
        $this->now += $seconds;
    }
}
