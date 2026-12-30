<?php

declare(strict_types=1);

namespace Renesans\Reflection\Internal;

use Renesans\Reflection\Exception\MetadataException;
use Throwable;
use UnitEnum;

final class ValueCodec
{
    private const MARKER = '___renesans_reflection_value___';

    private const MAX_DEPTH = 256;

    public static function encode(mixed $value): mixed
    {
        return self::encodeValue($value, 0);
    }

    private static function encodeValue(mixed $value, int $depth): mixed
    {
        if ($depth > self::MAX_DEPTH) {
            throw new MetadataException('Metadata value is nested too deeply');
        }

        if (is_array($value)) {
            if (array_key_exists(self::MARKER, $value)) {
                $encoded = [];
                foreach ($value as $key => $item) {
                    $encoded[$key] = self::encodeValue($item, $depth + 1);
                }

                return [self::MARKER => 'array', 'v' => $encoded];
            }

            $encoded = [];
            foreach ($value as $key => $item) {
                $encoded[$key] = self::encodeValue($item, $depth + 1);
            }

            return $encoded;
        }

        if ($value instanceof UnitEnum) {
            return [
                self::MARKER => 'enum',
                'c' => $value::class,
                'n' => $value->name,
            ];
        }

        if (is_object($value)) {
            try {
                $serialized = serialize($value);
            } catch (Throwable $exception) {
                throw new MetadataException('Unable to serialize metadata value of type ' . $value::class, 0, $exception);
            }

            return [
                self::MARKER => 'serialized',
                'd' => base64_encode($serialized),
            ];
        }

        return $value;
    }

    /**
     * @param array<array-key, mixed> $allowedClasses
     */
    public static function decode(mixed $value, array $allowedClasses = []): mixed
    {
        return self::decodeValue($value, self::normalizeAllowedClasses($allowedClasses), 0);
    }

    /**
     * @param array<string, string> $allowedClasses
     */
    private static function decodeValue(mixed $value, array $allowedClasses, int $depth): mixed
    {
        if ($depth > self::MAX_DEPTH) {
            throw new MetadataException('Encoded metadata value is nested too deeply');
        }

        if (!is_array($value)) {
            return $value;
        }

        if (isset($value[self::MARKER]) && is_string($value[self::MARKER])) {
            $type = $value[self::MARKER];

            if ($type === 'array') {
                $items = $value['v'] ?? [];
                if (!is_array($items)) {
                    throw new MetadataException('Corrupted encoded array value');
                }

                $decoded = [];
                foreach ($items as $key => $item) {
                    $decoded[$key] = self::decodeValue($item, $allowedClasses, $depth + 1);
                }

                return $decoded;
            }

            if ($type === 'enum') {
                $class = $value['c'] ?? null;
                $name = $value['n'] ?? null;
                if (!is_string($class) || !is_string($name) || $class === '' || $name === '') {
                    throw new MetadataException('Corrupted encoded enum value');
                }

                if (!enum_exists($class) || !is_subclass_of($class, UnitEnum::class)) {
                    throw new MetadataException('Unknown enum ' . $class);
                }

                foreach ($class::cases() as $candidate) {
                    if ($candidate->name === $name) {
                        return $candidate;
                    }
                }

                throw new MetadataException('Unknown enum case ' . $class . '::' . $name);
            }

            if ($type === 'serialized') {
                $data = $value['d'] ?? null;
                if (!is_string($data)) {
                    throw new MetadataException('Corrupted encoded serialized value');
                }

                $raw = base64_decode($data, true);
                if ($raw === false) {
                    throw new MetadataException('Corrupted base64 metadata value');
                }

                // Cached payload may be corrupt or stale; failure is reported via false.
                $decoded = @unserialize($raw, ['allowed_classes' => array_values($allowedClasses)]);
                if ($decoded === false && $raw !== serialize(false)) {
                    throw new MetadataException('Unable to unserialize metadata value');
                }

                if (self::containsDisallowedObject($decoded, $allowedClasses)) {
                    throw new MetadataException('Encoded metadata contains an object of a disallowed class');
                }

                return $decoded;
            }

            throw new MetadataException('Unknown encoded value marker');
        }

        $decoded = [];
        foreach ($value as $key => $item) {
            $decoded[$key] = self::decodeValue($item, $allowedClasses, $depth + 1);
        }

        return $decoded;
    }

    /**
     * @param array<array-key, mixed> $allowedClasses
     * @return array<string, string>
     */
    private static function normalizeAllowedClasses(array $allowedClasses): array
    {
        $normalized = [];

        foreach ($allowedClasses as $class) {
            if (!is_string($class)) {
                throw new MetadataException('Allowed metadata classes must be class names');
            }

            $stripped = ltrim($class, '\\');

            if ($stripped === '') {
                throw new MetadataException('Allowed metadata classes must be non-empty class names');
            }

            $normalized[strtolower($stripped)] = $stripped;
        }

        return $normalized;
    }

    /**
     * @param array<string, string> $allowedClasses
     */
    private static function containsDisallowedObject(mixed $value, array $allowedClasses): bool
    {
        $seenObjects = [];

        return self::hasDisallowedObject($value, $allowedClasses, 0, $seenObjects);
    }

    /**
     * @param array<string, string> $allowedClasses
     * @param array<int, true> $seenObjects
     */
    private static function hasDisallowedObject(
        mixed $value,
        array $allowedClasses,
        int $depth,
        array &$seenObjects,
    ): bool {
        if ($depth > self::MAX_DEPTH) {
            return true;
        }

        if (is_array($value)) {
            foreach ($value as $item) {
                if (self::hasDisallowedObject($item, $allowedClasses, $depth + 1, $seenObjects)) {
                    return true;
                }
            }

            return false;
        }

        if (!is_object($value)) {
            return false;
        }

        if ($value instanceof \__PHP_Incomplete_Class) {
            return true;
        }

        $class = $value::class;
        if (!isset($allowedClasses[strtolower(ltrim($class, '\\'))])) {
            return true;
        }

        $objectId = spl_object_id($value);
        if (isset($seenObjects[$objectId])) {
            return false;
        }
        $seenObjects[$objectId] = true;

        foreach ((array) $value as $item) {
            if (self::hasDisallowedObject($item, $allowedClasses, $depth + 1, $seenObjects)) {
                return true;
            }
        }

        return false;
    }
}
