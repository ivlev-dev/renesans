<?php

declare(strict_types=1);

namespace Renesans\Quic\Http3;

/**
 * Minimal QPACK codec: literal field lines without dynamic table or Huffman.
 * Supports static indexed references on decode for interoperability.
 */
final class QPack
{
    /** @var array<int, array{0: string, 1: string}> */
    private const array STATIC_TABLE = [
        0 => [':authority', ''],
        1 => [':path', '/'],
        2 => ['age', '0'],
        3 => ['content-disposition', ''],
        4 => ['content-length', '0'],
        5 => ['cookie', ''],
        6 => ['date', ''],
        7 => ['etag', ''],
        8 => ['if-modified-since', ''],
        9 => ['if-none-match', ''],
        10 => ['last-modified', ''],
        11 => ['link', ''],
        12 => ['location', ''],
        13 => ['referer', ''],
        14 => ['set-cookie', ''],
        15 => [':method', 'CONNECT'],
        16 => [':method', 'DELETE'],
        17 => [':method', 'GET'],
        18 => [':method', 'HEAD'],
        19 => [':method', 'OPTIONS'],
        20 => [':method', 'POST'],
        21 => [':method', 'PUT'],
        22 => [':scheme', 'http'],
        23 => [':scheme', 'https'],
        24 => [':status', '103'],
        25 => [':status', '200'],
        26 => [':status', '304'],
        27 => [':status', '404'],
        28 => [':status', '503'],
        29 => ['accept', '*/*'],
        31 => ['accept-encoding', 'gzip, deflate, br'],
        46 => ['content-type', 'application/json'],
        53 => ['content-type', 'text/plain'],
        63 => [':status', '100'],
        64 => [':status', '204'],
        65 => [':status', '206'],
        66 => [':status', '302'],
        67 => [':status', '400'],
        68 => [':status', '403'],
        69 => [':status', '421'],
        70 => [':status', '425'],
        71 => [':status', '500'],
        72 => ['accept-language', ''],
        84 => ['authorization', ''],
        90 => ['origin', ''],
        92 => ['server', ''],
        95 => ['user-agent', ''],
    ];

    /**
     * @param list<array{0: string, 1: string}> $headers
     */
    public static function encode(array $headers): string
    {
        $bytes = "\x00\x00";

        foreach ($headers as [$name, $value]) {
            $nameLength = \strlen($name);
            $bytes .= self::encodeInt($nameLength, 3, 0x20);
            $bytes .= $name;
            $bytes .= self::encodeInt(\strlen($value), 7, 0x00);
            $bytes .= $value;
        }

        return $bytes;
    }

    /**
     * @return list<array{0: string, 1: string}>
     */
    public static function decode(string $block): array
    {
        $offset = 0;
        $length = \strlen($block);

        if ($length < 1) {
            throw new Http3Exception('Empty QPACK field section');
        }

        $requiredInsertCount = self::decodeInt($block, $offset, 8);

        if ($requiredInsertCount !== 0) {
            throw new Http3Exception('Dynamic QPACK table is not supported');
        }

        if ($offset >= $length) {
            throw new Http3Exception('Truncated QPACK prefix');
        }

        $deltaByte = \ord($block[$offset++]);
        $deltaBase = self::decodeIntFromByte($block, $offset, 7, $deltaByte);

        if (($deltaByte & 0x80) !== 0 || $deltaBase !== 0) {
            throw new Http3Exception('Dynamic QPACK table is not supported');
        }

        $headers = [];

        while ($offset < $length) {
            $first = \ord($block[$offset]);

            if (($first & 0x80) !== 0) {
                $offset++;
                $isStatic = ($first & 0x40) !== 0;
                $index = self::decodeIntFromByte($block, $offset, 6, $first);

                if (!$isStatic) {
                    throw new Http3Exception('Dynamic QPACK table is not supported');
                }

                $headers[] = self::staticEntry($index);

                continue;
            }

            if (($first & 0xC0) === 0x40) {
                $offset++;
                $isStatic = ($first & 0x10) !== 0;
                $index = self::decodeIntFromByte($block, $offset, 4, $first);

                if (!$isStatic) {
                    throw new Http3Exception('Dynamic QPACK table is not supported');
                }

                $name = self::staticEntry($index)[0];
                $value = self::decodeString($block, $offset, 7);
                $headers[] = [$name, $value];

                continue;
            }

            if (($first & 0xE0) === 0x20) {
                $offset++;
                $huffmanName = ($first & 0x08) !== 0;
                $nameLength = self::decodeIntFromByte($block, $offset, 3, $first);

                if ($huffmanName) {
                    throw new Http3Exception('Huffman QPACK strings are not supported');
                }

                if ($offset + $nameLength > $length) {
                    throw new Http3Exception('Truncated QPACK field name');
                }

                $name = \substr($block, $offset, $nameLength);
                $offset += $nameLength;
                $value = self::decodeString($block, $offset, 7);
                $headers[] = [$name, $value];

                continue;
            }

            throw new Http3Exception('Unsupported QPACK field line representation');
        }

        return $headers;
    }

    private static function encodeInt(int $value, int $prefixBits, int $firstByte): string
    {
        $max = (1 << $prefixBits) - 1;

        if ($value < $max) {
            return \pack('C', $firstByte | $value);
        }

        $bytes = \pack('C', $firstByte | $max);
        $value -= $max;

        while ($value >= 128) {
            $bytes .= \pack('C', ($value % 128) | 128);
            $value = \intdiv($value, 128);
        }

        return $bytes . \pack('C', $value);
    }

    private static function decodeInt(string $data, int &$offset, int $prefixBits): int
    {
        if ($offset >= \strlen($data)) {
            throw new Http3Exception('Truncated QPACK integer');
        }

        $first = \ord($data[$offset++]);

        return self::decodeIntFromByte($data, $offset, $prefixBits, $first);
    }

    private static function decodeIntFromByte(string $data, int &$offset, int $prefixBits, int $firstByte): int
    {
        $max = (1 << $prefixBits) - 1;
        $value = $firstByte & $max;

        if ($value < $max) {
            return $value;
        }

        $shift = 0;

        while (true) {
            if ($offset >= \strlen($data)) {
                throw new Http3Exception('Truncated QPACK integer');
            }

            $byte = \ord($data[$offset++]);
            $value += ($byte & 0x7F) << $shift;

            if (($byte & 0x80) === 0) {
                return $value;
            }

            $shift += 7;
        }
    }

    private static function decodeString(string $data, int &$offset, int $prefixBits): string
    {
        if ($offset >= \strlen($data)) {
            throw new Http3Exception('Truncated QPACK string');
        }

        $first = \ord($data[$offset++]);

        if (($first & 0x80) !== 0) {
            throw new Http3Exception('Huffman QPACK strings are not supported');
        }

        $length = self::decodeIntFromByte($data, $offset, $prefixBits, $first);

        if ($offset + $length > \strlen($data)) {
            throw new Http3Exception('Truncated QPACK string');
        }

        $string = \substr($data, $offset, $length);
        $offset += $length;

        return $string;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private static function staticEntry(int $index): array
    {
        if (!isset(self::STATIC_TABLE[$index])) {
            throw new Http3Exception('Unknown QPACK static table index: ' . $index);
        }

        return self::STATIC_TABLE[$index];
    }
}
