<?php

declare(strict_types=1);

namespace Renesans\Quic;

use InvalidArgumentException;

/**
 * QUIC variable-length integer (RFC 9000 Section 16).
 */
final class VarInt
{
    public const int MAX = 4_611_686_018_427_387_903;

    public static function encode(int $value): string
    {
        if ($value < 0 || $value > self::MAX) {
            throw new InvalidArgumentException('QUIC varint must be between 0 and 2^62 - 1');
        }

        if ($value <= 0x3F) {
            return \chr($value);
        }

        if ($value <= 0x3FFF) {
            return \pack('n', 0x4000 | $value);
        }

        if ($value <= 0x3FFF_FFFF) {
            return \pack('N', 0x8000_0000 | $value);
        }

        return \chr(0xC0 | ($value >> 56)) . \substr(\pack('J', $value), 1);
    }

    public static function decode(string $data, int &$offset = 0): int
    {
        $length = \strlen($data);

        if ($offset < 0 || $offset >= $length) {
            throw new QuicException('Truncated QUIC varint');
        }

        $first = \ord($data[$offset]);
        $width = 1 << ($first >> 6);
        $next = $offset + $width;

        if ($next > $length) {
            throw new QuicException('Truncated QUIC varint');
        }

        $value = $first & 0x3F;

        for ($index = $offset + 1; $index < $next; $index++) {
            $value = ($value << 8) | \ord($data[$index]);
        }

        $offset = $next;

        return $value;
    }

    /**
     * @return array{value: int, next: int}
     */
    public static function decodeAt(string $data, int $offset): array
    {
        $length = \strlen($data);

        if ($offset < 0 || $offset >= $length) {
            throw new QuicException('Truncated QUIC varint');
        }

        $first = \ord($data[$offset]);
        $next = $offset + (1 << ($first >> 6));

        if ($next > $length) {
            throw new QuicException('Truncated QUIC varint');
        }

        $value = $first & 0x3F;

        for ($index = $offset + 1; $index < $next; $index++) {
            $value = ($value << 8) | \ord($data[$index]);
        }

        return ['value' => $value, 'next' => $next];
    }

    /**
     * @return array{value: int, next: int}
     */
    public static function read(string $data, int $offset): array
    {
        return self::decodeAt($data, $offset);
    }

}
