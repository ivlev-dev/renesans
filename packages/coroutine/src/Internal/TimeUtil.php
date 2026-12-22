<?php

declare(strict_types=1);

namespace Renesans\Coroutine\Internal;

use Time\Duration;

final class TimeUtil
{
    public static function validate(Duration|int|float $value): void
    {
        if ($value instanceof Duration) {
            if ($value->negative) {
                throw new \InvalidArgumentException('Duration must not be negative');
            }

            return;
        }

        if (\is_int($value)) {
            if ($value < 0) {
                throw new \InvalidArgumentException('Duration must not be negative');
            }

            return;
        }

        if (!\is_finite($value) || $value < 0.0) {
            throw new \InvalidArgumentException('Duration must be finite and not negative');
        }
    }

    public static function isZero(Duration|int|float $value): bool
    {
        if ($value instanceof Duration) {
            return $value->seconds === 0 && $value->nanoseconds === 0;
        }

        return $value === 0 || $value === 0.0;
    }
}
