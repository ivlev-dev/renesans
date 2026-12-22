<?php

declare(strict_types=1);

namespace Renesans\Quic\Http3;

use Renesans\Quic\QuicException;
use Renesans\Quic\VarInt;

final class CapsuleCodec
{
    public static function encode(Capsule $capsule): string
    {
        return VarInt::encode($capsule->type) . VarInt::encode(\strlen($capsule->value)) . $capsule->value;
    }

    /**
     * @return array{value: int, next: int}
     */
    public static function tryReadFrame(string $buffer, int $offset = 0): ?array
    {
        $length = \strlen($buffer);

        if ($offset >= $length) {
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
            return null;
        }

        $first = \ord($buffer[$offset]);
        $width = 1 << ($first >> 6);

        if ($offset + $width > $length) {
            return null;
        }

        $valueLength = $first & 0x3F;

        for ($index = 1; $index < $width; $index++) {
            $valueLength = ($valueLength << 8) | \ord($buffer[$offset + $index]);
        }

        $offset += $width;

        if ($offset + $valueLength > $length) {
            return null;
        }

        return [
            'value' => $type,
            'next' => $offset,
        ];
    }

    public static function decodeOne(string $buffer): ?Capsule
    {
        $offset = 0;
        $parsed = self::decodeFrom($buffer, $offset);

        return $parsed;
    }

    public static function decodeFrom(string $buffer, int &$offset): ?Capsule
    {
        $start = $offset;
        $length = \strlen($buffer);

        if ($offset >= $length) {
            return null;
        }

        $first = \ord($buffer[$offset]);
        $width = 1 << ($first >> 6);

        if ($offset + $width > $length) {
            return null;
        }

        try {
            $type = VarInt::decode($buffer, $offset);
            $valueLength = VarInt::decode($buffer, $offset);
        } catch (QuicException) {
            $offset = $start;

            return null;
        }

        if ($offset + $valueLength > $length) {
            $offset = $start;

            return null;
        }

        $value = \substr($buffer, $offset, $valueLength);
        $offset += $valueLength;

        return new Capsule($type, $value);
    }
}
