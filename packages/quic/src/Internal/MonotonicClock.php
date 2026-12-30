<?php

declare(strict_types=1);

namespace Renesans\Quic\Internal;

final class MonotonicClock
{
    private static ?float $origin = null;

    public static function now(): float
    {
        self::$origin ??= \microtime(true) - \hrtime(true) / 1_000_000_000;

        return self::$origin + \hrtime(true) / 1_000_000_000;
    }
}
