<?php

declare(strict_types=1);

namespace Renesans\Observability\Metrics;

final class PathNormalizer
{
    public static function normalize(string $path): string
    {
        if ($path === '' || $path === '/') {
            return '/';
        }

        $segments = explode('/', $path);

        foreach ($segments as $index => $segment) {
            if ($segment === '') {
                continue;
            }

            if (self::isIdentifier($segment)) {
                $segments[$index] = '{id}';
            }
        }

        return implode('/', $segments);
    }

    private static function isIdentifier(string $segment): bool
    {
        if (ctype_digit($segment)) {
            return true;
        }

        $length = strlen($segment);

        if ($length === 36 && $segment[8] === '-' && $segment[13] === '-' && $segment[18] === '-' && $segment[23] === '-') {
            return self::isHexRange($segment, 0, 8)
                && self::isHexRange($segment, 9, 4)
                && self::isHexRange($segment, 14, 4)
                && self::isHexRange($segment, 19, 4)
                && self::isHexRange($segment, 24, 12);
        }

        if ($length >= 8 && self::isHexRange($segment, 0, $length)) {
            return true;
        }

        if ($length < 24) {
            return false;
        }

        for ($index = 0; $index < $length; $index++) {
            $char = ord($segment[$index]);

            if (
                !(($char >= 65 && $char <= 90)
                    || ($char >= 97 && $char <= 122)
                    || ($char >= 48 && $char <= 57)
                    || $char === 95
                    || $char === 45)
            ) {
                return false;
            }
        }

        return true;
    }

    private static function isHexRange(string $value, int $offset, int $length): bool
    {
        $end = $offset + $length;

        for ($index = $offset; $index < $end; $index++) {
            $char = ord($value[$index]);

            if (
                !(($char >= 48 && $char <= 57)
                    || ($char >= 65 && $char <= 70)
                    || ($char >= 97 && $char <= 102))
            ) {
                return false;
            }
        }

        return true;
    }
}
