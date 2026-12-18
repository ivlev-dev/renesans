<?php

declare(strict_types=1);

namespace Renesans\Filesystem\Internal;

use DateTimeInterface;
use InvalidArgumentException;

final class Expiration
{
    public static function toTimestamp(DateTimeInterface|int $expires, ?int $now = null): int
    {
        if ($expires instanceof DateTimeInterface) {
            return $expires->getTimestamp();
        }

        if ($expires <= 0) {
            throw new InvalidArgumentException('Expiration must be positive');
        }

        if ($expires > 1_000_000_000) {
            return $expires;
        }

        return ($now ?? time()) + $expires;
    }
}
