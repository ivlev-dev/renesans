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

    public static function encodedLength(int $value): int
    {
        if ($value < 0 || $value > self::MAX) {
            throw new InvalidArgumentException('QUIC varint must be between 0 and 2^62 - 1');
        }

        if ($value <= 0x3F) {
            return 1;
        }

        if ($value <= 0x3FFF) {
            return 2;
        }

        if ($value <= 0x3FFF_FFFF) {
            return 4;
        }

        return 8;
    }

    public static function decode(string $data, int &$offset = 0): int
    {
        $length = \strlen($data);

        if ($offset < 0 || $offset >= $length) {
            throw new QuicException('Truncated QUIC varint');
        }

        $first = \ord($data[$offset]);
        $prefix = $first >> 6;

        if ($prefix === 0) {
            $offset++;

            return $first;
        }

        if ($prefix === 1) {
            if ($offset + 2 > $length) {
                throw new QuicException('Truncated QUIC varint');
            }

            $value = (($first & 0x3F) << 8) | \ord($data[$offset + 1]);
            $offset += 2;

            return $value;
        }

        if ($prefix === 2) {
            if ($offset + 4 > $length) {
                throw new QuicException('Truncated QUIC varint');
            }

            /** @var array{1: int} $unpacked */
            $unpacked = \unpack('N', $data, $offset);
            $offset += 4;

            return $unpacked[1] & 0x3FFF_FFFF;
        }

        if ($offset + 8 > $length) {
            throw new QuicException('Truncated QUIC varint');
        }

        /** @var array{1: int} $unpacked */
        $unpacked = \unpack('J', $data, $offset);
        $offset += 8;

        return $unpacked[1] & 0x3FFF_FFFF_FFFF_FFFF;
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
        $prefix = $first >> 6;

        if ($prefix === 0) {
            return ['value' => $first, 'next' => $offset + 1];
        }

        if ($prefix === 1) {
            if ($offset + 2 > $length) {
                throw new QuicException('Truncated QUIC varint');
            }

            return [
                'value' => (($first & 0x3F) << 8) | \ord($data[$offset + 1]),
                'next' => $offset + 2,
            ];
        }

        if ($prefix === 2) {
            if ($offset + 4 > $length) {
                throw new QuicException('Truncated QUIC varint');
            }

            /** @var array{1: int} $unpacked */
            $unpacked = \unpack('N', $data, $offset);

            return ['value' => $unpacked[1] & 0x3FFF_FFFF, 'next' => $offset + 4];
        }

        if ($offset + 8 > $length) {
            throw new QuicException('Truncated QUIC varint');
        }

        /** @var array{1: int} $unpacked */
        $unpacked = \unpack('J', $data, $offset);

        return ['value' => $unpacked[1] & 0x3FFF_FFFF_FFFF_FFFF, 'next' => $offset + 8];
    }

    /**
     * @return array{value: int, next: int}
     */
    public static function read(string $data, int $offset): array
    {
        return self::decodeAt($data, $offset);
    }

}
