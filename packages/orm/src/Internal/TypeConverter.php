<?php

declare(strict_types=1);

namespace Renesans\Orm\Internal;

use BackedEnum;
use DateTimeImmutable;
use DateTimeInterface;
use JsonException;
use ReflectionEnum;
use ReflectionNamedType;

final class TypeConverter
{
    /** @var array<class-string<BackedEnum>, string> */
    private static array $enumBackingTypes = [];

    public static function hydrateValue(mixed $value, string $type, ?string $enumClass = null): mixed
    {
        if ($value === null) {
            return null;
        }

        if ($enumClass === null && enum_exists($type) && is_subclass_of($type, BackedEnum::class)) {
            $enumClass = $type;
        }

        if ($enumClass !== null) {
            return self::toBackedEnum($value, $enumClass);
        }

        if ($value instanceof BackedEnum) {
            $value = $value->value;
        }

        return match ($type) {
            'int', 'bigint', 'smallint' => (int) $value,
            'bool' => self::toBool($value),
            'float' => (float) $value,
            'decimal' => is_string($value) ? $value : (string) $value,
            'datetime', 'date' => self::toDateTime($value),
            'json' => self::decodeJson($value),
            'binary' => self::toString($value),
            default => self::toString($value),
        };
    }

    public static function toDatabase(mixed $value, string $type): mixed
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof BackedEnum) {
            $value = $value->value;
        }

        return match ($type) {
            'int', 'bigint', 'smallint' => (int) $value,
            'bool' => self::toBool($value),
            'float' => (float) $value,
            'decimal' => is_string($value) ? $value : (string) $value,
            'datetime' => self::formatDateTime($value, 'Y-m-d H:i:s'),
            'date' => self::formatDateTime($value, 'Y-m-d'),
            'json' => self::encodeJson($value),
            'binary' => self::toString($value),
            default => self::toString($value),
        };
    }

    public static function isNumericType(string $type): bool
    {
        return in_array($type, ['int', 'bigint', 'smallint', 'float', 'decimal'], true);
    }

    private static function toBackedEnum(mixed $value, string $enumClass): mixed
    {
        if (!enum_exists($enumClass) || !is_subclass_of($enumClass, BackedEnum::class)) {
            return $value;
        }

        if ($value instanceof $enumClass) {
            return $value;
        }

        /** @var class-string<BackedEnum> $enumClass */
        $backing = self::$enumBackingTypes[$enumClass] ??= self::enumBackingType($enumClass);

        if ($backing === 'int') {
            return $enumClass::from((int) $value);
        }

        return $enumClass::from((string) $value);
    }

    /**
     * @param class-string<BackedEnum> $enumClass
     */
    private static function enumBackingType(string $enumClass): string
    {
        $type = (new ReflectionEnum($enumClass))->getBackingType();

        return $type instanceof ReflectionNamedType ? $type->getName() : 'string';
    }

    private static function toBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_string($value)) {
            $lower = strtolower(trim($value));

            if (in_array($lower, ['t', 'true', '1', 'yes', 'y', 'on'], true)) {
                return true;
            }

            if (in_array($lower, ['f', 'false', '0', '', 'no', 'n', 'off'], true)) {
                return false;
            }
        }

        return (bool) $value;
    }

    private static function toDateTime(mixed $value): DateTimeImmutable
    {
        if ($value instanceof DateTimeImmutable) {
            return $value;
        }

        if ($value instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($value);
        }

        return new DateTimeImmutable((string) $value);
    }

    private static function formatDateTime(mixed $value, string $format): string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format($format);
        }

        if (is_int($value)) {
            return date($format, $value);
        }

        if (is_string($value)) {
            return $value;
        }

        return self::toDateTime($value)->format($format);
    }

    private static function decodeJson(mixed $value): mixed
    {
        if (!is_string($value)) {
            return $value;
        }

        try {
            return json_decode($value, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $value;
        }
    }

    private static function encodeJson(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }

        if ($value instanceof DateTimeInterface) {
            return json_encode($value->format('Y-m-d H:i:s'), JSON_THROW_ON_ERROR);
        }

        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private static function toString(mixed $value): string
    {
        if (is_resource($value)) {
            $contents = stream_get_contents($value);

            return $contents === false ? '' : $contents;
        }

        if ($value instanceof BackedEnum) {
            return (string) $value->value;
        }

        if ($value instanceof \Stringable) {
            return (string) $value;
        }

        if (is_scalar($value)) {
            return (string) $value;
        }

        return json_encode($value, JSON_THROW_ON_ERROR);
    }
}
