<?php

declare(strict_types=1);

namespace Renesans\Quic\Http3;

use Renesans\Quic\VarInt;

final class CapsuleCodec
{
    public const int MAX_CAPSULE_SIZE = 1_048_576;

    public const int MAX_HEADER_SIZE = 16;

    public static function encode(Capsule $capsule): string
    {
        return self::encodeVarInt($capsule->type)
            . self::encodeVarInt(\strlen($capsule->value))
            . $capsule->value;
    }

    private static function encodeVarInt(int $value): string
    {
        if ($value >= 0 && $value < 64) {
            return \chr($value);
        }

        if ($value >= 0 && $value < 16_384) {
            return \chr((0x40 | ($value >> 8)) & 0xFF) . \chr($value & 0xFF);
        }

        return VarInt::encode($value);
    }

    /**
     * @return array{value: int, next: int}
     */
    public static function tryReadFrame(string $buffer, int $offset = 0): ?array
    {
        $type = self::readVarInt($buffer, $offset);

        if ($type === null) {
            return null;
        }

        $valueLength = self::readVarInt($buffer, $offset);

        if ($valueLength === null || $valueLength > \strlen($buffer) - $offset) {
            return null;
        }

        return [
            'value' => $type,
            'next' => $offset + $valueLength,
        ];
    }

    public static function decodeOne(string $buffer, int $maxSize = self::MAX_CAPSULE_SIZE): ?Capsule
    {
        $offset = 0;
        $parsed = self::decodeFrom($buffer, $offset, $maxSize);

        return $parsed;
    }

    public static function decodeFrom(
        string $buffer,
        int &$offset,
        int $maxSize = self::MAX_CAPSULE_SIZE,
    ): ?Capsule {
        if ($maxSize < 0) {
            throw new Http3Exception('Capsule size limit must not be negative');
        }

        $start = $offset;
        $length = \strlen($buffer);

        if ($offset < 0 || $offset >= $length) {
            return null;
        }

        $first = \ord($buffer[$offset]);
        $width = 1 << ($first >> 6);

        if ($offset + $width > $length) {
            return null;
        }

        $type = $first & 0x3F;

        for ($index = 1; $index < $width; $index++) {
            $type = ($type << 8) | \ord($buffer[$offset + $index]);
        }

        $offset += $width;

        if ($offset >= $length) {
            $offset = $start;

            return null;
        }

        $first = \ord($buffer[$offset]);
        $width = 1 << ($first >> 6);

        if ($offset + $width > $length) {
            $offset = $start;

            return null;
        }

        $valueLength = $first & 0x3F;

        for ($index = 1; $index < $width; $index++) {
            $valueLength = ($valueLength << 8) | \ord($buffer[$offset + $index]);
        }

        $offset += $width;

        if ($valueLength > $maxSize) {
            $offset = $start;

            throw new Http3Exception('Capsule length exceeds maximum allowed size');
        }

        if ($valueLength > $length - $offset) {
            $offset = $start;

            return null;
        }

        $value = $valueLength === 0 ? '' : \substr($buffer, $offset, $valueLength);
        $offset += $valueLength;

        return new Capsule($type, $value);
    }

    private static function readVarInt(string $buffer, int &$offset): ?int
    {
        $length = \strlen($buffer);

        if ($offset < 0 || $offset >= $length) {
            return null;
        }

        $first = \ord($buffer[$offset]);
        $width = 1 << ($first >> 6);

        if ($offset + $width > $length) {
            return null;
        }

        if ($width === 1) {
            $offset++;

            return $first;
        }

        if ($width === 2) {
            /** @var array{1: int} $unpacked */
            $unpacked = \unpack('n', $buffer, $offset);
            $offset += 2;

            return $unpacked[1] & 0x3FFF;
        }

        if ($width === 4) {
            /** @var array{1: int} $unpacked */
            $unpacked = \unpack('N', $buffer, $offset);
            $offset += 4;

            return $unpacked[1] & 0x3FFF_FFFF;
        }

        /** @var array{1: int} $unpacked */
        $unpacked = \unpack('J', $buffer, $offset);
        $offset += 8;

        return $unpacked[1] & 0x3FFF_FFFF_FFFF_FFFF;
    }
}
