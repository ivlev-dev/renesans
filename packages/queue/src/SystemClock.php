<?php

declare(strict_types=1);

namespace Renesans\Queue;

final class SystemClock implements ClockInterface
{
    public function now(): int
    {
        return time();
    }
}
