<?php

declare(strict_types=1);

namespace Renesans\MongoDb\Bson;

use DateTimeInterface;
use Renesans\MongoDb\Exception\MongoException;

final class Encoder
{
    /**
     * @param array<array-key, mixed> $document
     */
    public static function encodeDocument(array $document): string
    {
        $body = '';

        foreach ($document as $key => $value) {
            $name = \is_int($key) ? (string) $key : $key;

            if ($name === '' || \str_contains($name, "\0")) {
                throw new MongoException('BSON document key must be a non-empty string without null bytes');
            }

            if (\is_string($value)) {
                $type = 0x02;
                $encoded = \pack('V', \strlen($value) + 1) . $value . "\0";
            } elseif (\is_int($value)) {
                if ($value >= -2147483648 && $value <= 2147483647) {
                    $type = 0x10;
                    $encoded = \pack('V', $value & 0xFFFFFFFF);
                } else {
                    $type = 0x12;
                    $encoded = \pack('P', $value);
                }
            } elseif (\is_float($value)) {
                $type = 0x01;
                $encoded = \pack('e', $value);
            } elseif ($value === null) {
                $type = 0x0A;
                $encoded = '';
            } elseif (\is_bool($value)) {
                $type = 0x08;
                $encoded = $value ? "\x01" : "\x00";
            } elseif (\is_array($value)) {
                $type = \array_is_list($value) ? 0x04 : 0x03;
                $encoded = self::encodeDocument($value);
            } else {
                $type = 0;
                $encoded = self::encodeTyped($value, $type);
            }

            $body .= \chr($type & 0xFF) . $name . "\0" . $encoded;
        }

        return \pack('V', 5 + \strlen($body)) . $body . "\0";
    }

    public static function encodeValue(mixed $value): string
    {
        $type = 0;

        return self::encodeTyped($value, $type);
    }

    private static function encodeTyped(mixed $value, int &$type): string
    {
        if (\is_string($value)) {
            $type = 0x02;

            return \pack('V', \strlen($value) + 1) . $value . "\0";
        }

        if (\is_int($value)) {
            if ($value >= -2147483648 && $value <= 2147483647) {
                $type = 0x10;

                return \pack('V', $value & 0xFFFFFFFF);
            }

            $type = 0x12;

            return \pack('P', $value);
        }

        if (\is_float($value)) {
            $type = 0x01;

            return \pack('e', $value);
        }

        if ($value === null) {
            $type = 0x0A;

            return '';
        }

        if (\is_bool($value)) {
            $type = 0x08;

            return $value ? "\x01" : "\x00";
        }

        if (\is_array($value)) {
            $type = \array_is_list($value) ? 0x04 : 0x03;

            return self::encodeDocument($value);
        }

        if ($value instanceof \stdClass) {
            $type = 0x03;

            return self::encodeDocument(\get_object_vars($value));
        }

        if ($value instanceof ObjectId) {
            $type = 0x07;

            return $value->toBytes();
        }

        if ($value instanceof Binary) {
            $type = 0x05;

            return \pack('V', \strlen($value->data)) . \chr($value->subtype & 0xFF) . $value->data;
        }

        if ($value instanceof DateTimeInterface) {
            $type = 0x09;
            $milliseconds = (int) $value->format('U') * 1000 + (int) $value->format('v');

            return \pack('P', $milliseconds);
        }

        if ($value instanceof Int64) {
            $type = 0x12;

            return \pack('P', $value->value);
        }

        if ($value instanceof Regex) {
            $type = 0x0B;

            return $value->pattern . "\0" . $value->options . "\0";
        }

        if ($value instanceof Timestamp) {
            $type = 0x11;

            return \pack('VV', $value->increment, $value->timestamp);
        }

        throw new MongoException('Unsupported BSON value type: ' . \get_debug_type($value));
    }
}
