<?php

declare(strict_types=1);

namespace Renesans\Reflection\Internal;

use Renesans\Reflection\Exception\MetadataException;
use Throwable;
use UnitEnum;

final class ValueCodec
{
    private const MARKER = '___renesans_reflection_value___';

    public static function encode(mixed $value): mixed
    {
        if (is_array($value)) {
            if (array_key_exists(self::MARKER, $value)) {
                $encoded = [];
                foreach ($value as $key => $item) {
                    $encoded[$key] = self::encode($item);
                }

                return [self::MARKER => 'array', 'v' => $encoded];
            }

            $encoded = [];
            foreach ($value as $key => $item) {
                $encoded[$key] = self::encode($item);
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

    public static function decode(mixed $value): mixed
    {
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
                    $decoded[$key] = self::decode($item);
                }

                return $decoded;
            }

            if ($type === 'enum') {
                $class = $value['c'] ?? null;
                $name = $value['n'] ?? null;
                if (!is_string($class) || !is_string($name)) {
                    throw new MetadataException('Corrupted encoded enum value');
                }

                $constant = $class . '::' . $name;
                if (!defined($constant)) {
                    throw new MetadataException('Unknown enum case ' . $constant);
                }

                $case = constant($constant);
                if (!$case instanceof UnitEnum) {
                    throw new MetadataException('Invalid enum case ' . $constant);
                }

                return $case;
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

                $decoded = unserialize($raw);
                if ($decoded === false && $raw !== serialize(false)) {
                    throw new MetadataException('Unable to unserialize metadata value');
                }

                return $decoded;
            }

            throw new MetadataException('Unknown encoded value marker');
        }

        $decoded = [];
        foreach ($value as $key => $item) {
            $decoded[$key] = self::decode($item);
        }

        return $decoded;
    }
}
