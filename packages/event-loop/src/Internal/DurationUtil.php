<?php

declare(strict_types=1);

namespace Renesans\EventLoop\Internal;

use Time\Duration;

final class DurationUtil
{
    private const MAX_SECONDS_INT = 9223372036;

    public static function toNanoseconds(Duration|int|float $value): int
    {
        if ($value instanceof Duration) {
            if ($value->negative) {
                throw new \InvalidArgumentException('Duration must not be negative');
            }

            if ($value->seconds > self::MAX_SECONDS_INT) {
                throw new \InvalidArgumentException('Duration exceeds the supported range');
            }

            return $value->seconds * 1_000_000_000 + $value->nanoseconds;
        }

        if (\is_int($value)) {
            if ($value < 0) {
                throw new \InvalidArgumentException('Delay must not be negative');
            }

            if ($value > self::MAX_SECONDS_INT) {
                throw new \InvalidArgumentException('Delay exceeds the supported range');
            }

            return $value * 1_000_000_000;
        }

        if (!\is_finite($value) || $value < 0.0) {
            throw new \InvalidArgumentException('Delay must be finite and not negative');
        }

        if ($value > self::MAX_SECONDS_INT) {
            throw new \InvalidArgumentException('Delay exceeds the supported range');
        }

        return (int) ($value * 1_000_000_000);
    }

    public static function fromNanoseconds(int $nanoseconds): Duration
    {
        return Duration::fromNanoseconds(\max(0, $nanoseconds));
    }
}
