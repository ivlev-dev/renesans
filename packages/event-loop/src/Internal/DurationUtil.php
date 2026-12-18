<?php

declare(strict_types=1);

namespace Renesans\EventLoop\Internal;

use Time\Duration;

final class DurationUtil
{
    public static function toNanoseconds(Duration|int|float $value): int
    {
        if ($value instanceof Duration) {
            if ($value->negative) {
                throw new \InvalidArgumentException('Duration must not be negative');
            }

            return $value->seconds * 1_000_000_000 + $value->nanoseconds;
        }

        if (\is_int($value)) {
            if ($value < 0) {
                throw new \InvalidArgumentException('Delay must not be negative');
            }

            return $value * 1_000_000_000;
        }

        if ($value < 0.0 || !\is_finite($value)) {
            throw new \InvalidArgumentException('Delay must be finite and not negative');
        }

        $nanoseconds = (int) ($value * 1_000_000_000);

        if ($nanoseconds < 0) {
            throw new \InvalidArgumentException('Delay must not be negative');
        }

        return $nanoseconds;
    }

    public static function fromNanoseconds(int $nanoseconds): Duration
    {
        return Duration::fromNanoseconds(\max(0, $nanoseconds));
    }
}
