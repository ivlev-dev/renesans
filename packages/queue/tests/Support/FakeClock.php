<?php

declare(strict_types=1);

namespace Renesans\Queue\Tests\Support;

use Renesans\Queue\ClockInterface;

final class FakeClock implements ClockInterface
{
    public function __construct(
        private int $now = 1000,
    ) {
    }

    public function now(): int
    {
        return $this->now;
    }

    public function advance(int $seconds): void
    {
        $this->now += $seconds;
    }

    public function set(int $now): void
    {
        $this->now = $now;
    }
}
