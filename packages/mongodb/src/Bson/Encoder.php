<?php

declare(strict_types=1);

namespace Renesans\MongoDb\Bson;

use DateTimeInterface;
use Renesans\MongoDb\Exception\MongoException;

final class Encoder
{
    public const MAX_DEPTH = 100;

    public const MAX_DOCUMENT_SIZE = 16_777_216;

    /**
     * @param array<array-key, mixed> $document
     */
    public static function encodeDocument(array $document): string
    {
        return self::encodeDocumentInternal($document, 0);
    }

    public static function encodeValue(mixed $value): string
    {
        $type = 0;

        return self::encodeTyped($value, $type, 0);
    }

    /**
     * @param array<array-key, mixed> $document
     */
    private static function encodeDocumentInternal(array $document, int $depth): string
    {
        if ($depth > self::MAX_DEPTH) {
            throw new MongoException('BSON document exceeds maximum nesting depth');
        }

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
                $encoded = self::encodeDocumentInternal($value, $depth + 1);
            } else {
                $type = 0;
                $encoded = self::encodeTyped($value, $type, $depth);
            }

            $body .= \chr($type & 0xFF) . $name . "\0" . $encoded;
        }

        $length = 5 + \strlen($body);

        if ($length > self::MAX_DOCUMENT_SIZE) {
            throw new MongoException('BSON document exceeds maximum size');
        }

        return \pack('V', $length) . $body . "\0";
    }

    private static function encodeTyped(mixed $value, int &$type, int $depth): string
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

            return self::encodeDocumentInternal($value, $depth + 1);
        }

        if ($value instanceof \stdClass) {
            $type = 0x03;

            return self::encodeDocumentInternal(\get_object_vars($value), $depth + 1);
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

        if ($value instanceof Decimal128) {
            $type = 0x13;

            return $value->value;
        }

        if ($value instanceof MinKey) {
            $type = 0xFF;

            return '';
        }

        if ($value instanceof MaxKey) {
            $type = 0x7F;

            return '';
        }

        if ($value instanceof Symbol) {
            $type = 0x0E;

            return \pack('V', \strlen($value->value) + 1) . $value->value . "\0";
        }

        if ($value instanceof DBPointer) {
            $type = 0x0C;

            return $value->namespace . "\0" . $value->id->toBytes();
        }

        if ($value instanceof JavaScript) {
            if ($value->scope === null) {
                $type = 0x0D;

                return \pack('V', \strlen($value->code) + 1) . $value->code . "\0";
            }

            $type = 0x0F;
            $code = \pack('V', \strlen($value->code) + 1) . $value->code . "\0";
            $scope = self::encodeDocumentInternal($value->scope, $depth + 1);

            return \pack('V', 4 + \strlen($code) + \strlen($scope)) . $code . $scope;
        }

        throw new MongoException('Unsupported BSON value type: ' . \get_debug_type($value));
    }
}
