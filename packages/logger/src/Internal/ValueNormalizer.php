<?php

declare(strict_types=1);

namespace Renesans\Logger\Internal;

use DateTimeInterface;
use JsonSerializable;
use Stringable;
use Throwable;

final class ValueNormalizer
{
    private const MAX_DEPTH = 64;

    /**
     * @param array<int, true> $seen
     */
    public static function normalize(mixed $value, array &$seen, int $depth = 0): mixed
    {
        if ($depth > self::MAX_DEPTH) {
            return '[max depth]';
        }

        if ($value instanceof Throwable) {
            return [
                'class' => $value::class,
                'message' => $value->getMessage(),
            ];
        }

        if (is_array($value)) {
            $result = [];

            foreach ($value as $key => $item) {
                $result[$key] = self::normalize($item, $seen, $depth + 1);
            }

            return $result;
        }

        if (is_object($value)) {
            $id = spl_object_id($value);

            if (isset($seen[$id])) {
                return '[recursion]';
            }

            $seen[$id] = true;

            try {
                if ($value instanceof JsonSerializable) {
                    return self::normalize($value->jsonSerialize(), $seen, $depth + 1);
                }

                if ($value instanceof DateTimeInterface) {
                    return $value->format(DateTimeInterface::ATOM);
                }

                if ($value instanceof Stringable) {
                    try {
                        return (string) $value;
                    } catch (Throwable) {
                        return '[object ' . $value::class . ']';
                    }
                }

                return self::normalize(get_object_vars($value), $seen, $depth + 1);
            } finally {
                unset($seen[$id]);
            }
        }

        if (is_resource($value)) {
            return 'resource(' . get_resource_type($value) . ')';
        }

        return $value;
    }

    public static function encode(mixed $value): string
    {
        if (self::canEncodeDirectly($value)) {
            $encoded = json_encode(
                $value,
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR,
            );

            return $encoded === false ? '' : $encoded;
        }

        $seen = [];
        $normalized = self::normalize($value, $seen);
        $encoded = json_encode(
            $normalized,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR,
        );

        if ($encoded === false) {
            return '';
        }

        return $encoded;
    }

    private static function canEncodeDirectly(mixed $value, int $depth = 0): bool
    {
        if ($depth > self::MAX_DEPTH) {
            return false;
        }

        if (is_array($value)) {
            foreach ($value as $item) {
                if (!self::canEncodeDirectly($item, $depth + 1)) {
                    return false;
                }
            }

            return true;
        }

        return !is_object($value) && !is_resource($value);
    }
}
