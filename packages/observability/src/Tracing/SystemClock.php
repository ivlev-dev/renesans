<?php

declare(strict_types=1);

namespace Renesans\Observability\Tracing;

final class SystemClock implements ClockInterface
{
    public function now(): float
    {
        return microtime(true);
    }
}
