<?php

declare(strict_types=1);

namespace Renesans\Observability\Tests\Support;

use Renesans\Queue\ClockInterface;

final class FakeQueueClock implements ClockInterface
{
    public function __construct(public int $now = 1000)
    {
    }

    public function now(): int
    {
        return $this->now;
    }

    public function advance(int $seconds): void
    {
        $this->now += $seconds;
    }
}
