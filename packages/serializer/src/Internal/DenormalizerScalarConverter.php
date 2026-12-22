<?php

declare(strict_types=1);

namespace Renesans\Serializer\Internal;

use Renesans\Serializer\Exception\MappingException;

/**
 * Converts raw scalar values to PHP scalar types.
 *
 * @internal
 */
final class DenormalizerScalarConverter
{
    public function convertInt(mixed $value, string $path): int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_float($value)) {
            if (is_finite($value) && floor($value) === $value && $value >= PHP_INT_MIN && $value <= PHP_INT_MAX) {
                return (int) $value;
            }

            throw new MappingException(sprintf(
                'Value at "%s" must be an integer, got non-integer float',
                $path,
            ));
        }

        if (is_string($value)) {
            $trimmed = trim($value);
            $length = strlen($trimmed);

            if ($length > 0) {
                $sign = $trimmed[0];
                $offset = $sign === '+' || $sign === '-' ? 1 : 0;
                $digitsLength = $length - $offset;

                if ($digitsLength > 0) {
                    $digits = $offset === 1 ? substr($trimmed, 1) : $trimmed;

                    if (ctype_digit($digits)) {
                        if ($digits[0] === '0') {
                            if (ltrim($digits, '0') === '') {
                                return 0;
                            }
                        } else {
                            $int = (int) $trimmed;
                            if ((string) $int === ($sign === '+' ? $digits : $trimmed)) {
                                return $int;
                            }
                        }
                    }
                }
            }
        }

        throw new MappingException(sprintf(
            'Value at "%s" must be an integer, got %s',
            $path,
            get_debug_type($value),
        ));
    }

    public function convertFloat(mixed $value, string $path): float
    {
        if (is_int($value) || is_float($value)) {
            $float = (float) $value;
            if (is_finite($float)) {
                return $float;
            }

            throw new MappingException(sprintf('Value at "%s" must be a finite float', $path));
        }

        if (is_string($value)) {
            $trimmed = trim($value);
            if (is_numeric($trimmed)) {
                $float = (float) $trimmed;
                if (is_finite($float)) {
                    return $float;
                }
            }
        }

        throw new MappingException(sprintf(
            'Value at "%s" must be a float, got %s',
            $path,
            get_debug_type($value),
        ));
    }

    public function convertString(mixed $value, string $path): string
    {
        if (is_string($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value) || is_bool($value)) {
            return (string) $value;
        }

        if ($value instanceof \Stringable) {
            return (string) $value;
        }

        throw new MappingException(sprintf(
            'Value at "%s" must be a string, got %s',
            $path,
            get_debug_type($value),
        ));
    }

    public function convertBool(mixed $value, string $path): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value)) {
            if ($value === 1) {
                return true;
            }

            if ($value === 0) {
                return false;
            }
        }

        if (is_string($value)) {
            $lower = strtolower(trim($value));
            if ($lower === 'true' || $lower === '1') {
                return true;
            }

            if ($lower === 'false' || $lower === '0') {
                return false;
            }
        }

        throw new MappingException(sprintf(
            'Value at "%s" must be a boolean, got %s',
            $path,
            get_debug_type($value),
        ));
    }

    public function convertLiteralBool(mixed $value, bool $expected, string $path): bool
    {
        $converted = $this->convertBool($value, $path);

        if ($converted !== $expected) {
            throw new MappingException(sprintf(
                'Value at "%s" must be %s',
                $path,
                $expected ? 'true' : 'false',
            ));
        }

        return $converted;
    }
}
