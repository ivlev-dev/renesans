<?php

declare(strict_types=1);

namespace Renesans\Reflection\Internal;

use UnitEnum;

final class Exporter
{
    public static function export(mixed $value): string
    {
        if (is_array($value)) {
            $parts = [];
            foreach ($value as $key => $item) {
                $parts[] = self::export($key) . ' => ' . self::export($item);
            }

            return '[' . implode(', ', $parts) . ']';
        }

        if ($value === null) {
            return 'null';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_int($value)) {
            return (string) $value;
        }

        if (is_float($value)) {
            if (is_nan($value)) {
                return 'NAN';
            }
            if (is_infinite($value)) {
                return $value > 0 ? 'INF' : '-INF';
            }

            return var_export($value, true);
        }

        if (is_string($value)) {
            return var_export($value, true);
        }

        if ($value instanceof UnitEnum) {
            return '\\' . $value::class . '::' . $value->name;
        }

        return var_export($value, true);
    }
}
