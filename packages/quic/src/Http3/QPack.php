<?php

declare(strict_types=1);

namespace Renesans\Quic\Http3;

/**
 * QPACK codec (RFC 9204) with static table, Huffman strings and optional
 * stateful dynamic table support through QPackEncoder/QPackDecoder.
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
        30 => ['accept', 'application/dns-message'],
        31 => ['accept-encoding', 'gzip, deflate, br'],
        32 => ['accept-ranges', 'bytes'],
        33 => ['access-control-allow-headers', 'cache-control'],
        34 => ['access-control-allow-headers', 'content-type'],
        35 => ['access-control-allow-origin', '*'],
        36 => ['cache-control', 'max-age=0'],
        37 => ['cache-control', 'max-age=2592000'],
        38 => ['cache-control', 'max-age=604800'],
        39 => ['cache-control', 'no-cache'],
        40 => ['cache-control', 'no-store'],
        41 => ['cache-control', 'public, max-age=31536000'],
        42 => ['content-encoding', 'br'],
        43 => ['content-encoding', 'gzip'],
        44 => ['content-type', 'application/dns-message'],
        45 => ['content-type', 'application/javascript'],
        46 => ['content-type', 'application/json'],
        47 => ['content-type', 'application/x-www-form-urlencoded'],
        48 => ['content-type', 'image/gif'],
        49 => ['content-type', 'image/jpeg'],
        50 => ['content-type', 'image/png'],
        51 => ['content-type', 'text/css'],
        52 => ['content-type', 'text/html; charset=utf-8'],
        53 => ['content-type', 'text/plain'],
        54 => ['content-type', 'text/plain;charset=utf-8'],
        55 => ['range', 'bytes=0-'],
        56 => ['strict-transport-security', 'max-age=31536000'],
        57 => ['strict-transport-security', 'max-age=31536000; includesubdomains'],
        58 => ['strict-transport-security', 'max-age=31536000; includesubdomains; preload'],
        59 => ['vary', 'accept-encoding'],
        60 => ['vary', 'origin'],
        61 => ['x-content-type-options', 'nosniff'],
        62 => ['x-xss-protection', '1; mode=block'],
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
        73 => ['access-control-allow-credentials', 'FALSE'],
        74 => ['access-control-allow-credentials', 'TRUE'],
        75 => ['access-control-allow-headers', '*'],
        76 => ['access-control-allow-methods', 'get'],
        77 => ['access-control-allow-methods', 'get, post, options'],
        78 => ['access-control-allow-methods', 'options'],
        79 => ['access-control-expose-headers', 'content-length'],
        80 => ['access-control-request-headers', 'content-type'],
        81 => ['access-control-request-method', 'get'],
        82 => ['access-control-request-method', 'post'],
        83 => ['alt-svc', 'clear'],
        84 => ['authorization', ''],
        85 => ['content-security-policy', "script-src 'none'; object-src 'none'; base-uri 'none'"],
        86 => ['early-data', '1'],
        87 => ['expect-ct', ''],
        88 => ['forwarded', ''],
        89 => ['if-range', ''],
        90 => ['origin', ''],
        91 => ['purpose', 'prefetch'],
        92 => ['server', ''],
        93 => ['timing-allow-origin', '*'],
        94 => ['upgrade-insecure-requests', '1'],
        95 => ['user-agent', ''],
        96 => ['x-forwarded-for', ''],
        97 => ['x-frame-options', 'deny'],
        98 => ['x-frame-options', 'sameorigin'],
    ];

    /** @var array<string, int>|null */
    private static ?array $staticExact = null;

    /** @var array<string, int>|null */
    private static ?array $staticNames = null;

    /**
     * @param list<array{0: string, 1: string}> $headers
     * @param QPackEncoder|bool|null $encoder Encoder instance, or a boolean enabling Huffman literals.
     */
    public static function encode(array $headers, QPackEncoder|bool|null $encoder = null, bool $huffman = true): string
    {
        if (\is_bool($encoder)) {
            $huffman = $encoder;
            $encoder = null;
        }

        if ($encoder !== null) {
            return $encoder->encode($headers);
        }

        $bytes = "\x00\x00";

        foreach ($headers as [$name, $value]) {
            $bytes .= self::encodeString($name, 3, 0x20, $huffman, 0x08);
            $bytes .= self::encodeString($value, 7, 0x00, $huffman, 0x80);
        }

        return $bytes;
    }

    /**
     * @param QPackDecoder|null $decoder Optional stateful decoder for dynamic table and blocked streams.
     * @return list<array{0: string, 1: string}>
     */
    public static function decode(string $block, ?QPackDecoder $decoder = null): array
    {
        $decoder ??= new QPackDecoder(0);

        return $decoder->decode($block);
    }

    /**
     * @param list<array{0: string, 1: string}> $headers
     */
    public static function encodeLiteralSection(array $headers, bool $huffman = true): string
    {
        return self::encode($headers, null, $huffman);
    }

    public static function encodeInt(int $value, int $prefixBits, int $firstByte = 0): string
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

    public static function decodeInt(string $data, int &$offset, int $prefixBits): int
    {
        if ($offset >= \strlen($data)) {
            throw new Http3Exception('Truncated QPACK integer');
        }

        $first = \ord($data[$offset++]);

        return self::decodeIntFromByte($data, $offset, $prefixBits, $first);
    }

    public static function decodeIntFromByte(string $data, int &$offset, int $prefixBits, int $firstByte): int
    {
        $max = (1 << $prefixBits) - 1;
        $value = $firstByte & $max;

        if ($value < $max) {
            return $value;
        }

        $shift = 0;
        $length = \strlen($data);

        while (true) {
            if ($offset >= $length) {
                throw new Http3Exception('Truncated QPACK integer');
            }

            $byte = \ord($data[$offset++]);
            $value += ($byte & 0x7F) << $shift;

            if (($byte & 0x80) === 0) {
                return $value;
            }

            $shift += 7;

            if ($shift > 56) {
                throw new Http3Exception('QPACK integer is too large');
            }
        }
    }

    public static function encodeString(
        string $value,
        int $prefixBits,
        int $firstByte,
        bool $huffman = true,
        int $huffmanBit = 0x80,
    ): string {
        if ($huffman) {
            $encoded = QPackHuffman::encode($value);

            if (\strlen($encoded) < \strlen($value)) {
                return self::encodeInt(\strlen($encoded), $prefixBits, $firstByte | $huffmanBit) . $encoded;
            }
        }

        return self::encodeInt(\strlen($value), $prefixBits, $firstByte) . $value;
    }

    public static function decodeString(string $data, int &$offset, int $prefixBits, int $huffmanBit = 0x80): string
    {
        if ($offset >= \strlen($data)) {
            throw new Http3Exception('Truncated QPACK string');
        }

        $first = \ord($data[$offset++]);
        $huffman = ($first & $huffmanBit) !== 0;
        $length = self::decodeIntFromByte($data, $offset, $prefixBits, $first);

        if ($offset + $length > \strlen($data)) {
            throw new Http3Exception('Truncated QPACK string');
        }

        $string = \substr($data, $offset, $length);
        $offset += $length;

        return $huffman ? QPackHuffman::decode($string) : $string;
    }

    /**
     * @return array{0: string, 1: string}
     */
    public static function staticEntry(int $index): array
    {
        if (!isset(self::STATIC_TABLE[$index])) {
            throw new Http3Exception('Unknown QPACK static table index: ' . $index);
        }

        return self::STATIC_TABLE[$index];
    }

    public static function staticIndex(string $name, string $value): ?int
    {
        if (self::$staticExact === null) {
            self::$staticExact = [];

            foreach (self::STATIC_TABLE as $index => [$entryName, $entryValue]) {
                $key = $entryName . "\0" . $entryValue;

                if (!isset(self::$staticExact[$key])) {
                    self::$staticExact[$key] = $index;
                }
            }
        }

        return self::$staticExact[$name . "\0" . $value] ?? null;
    }

    public static function staticNameIndex(string $name): ?int
    {
        if (self::$staticNames === null) {
            self::$staticNames = [];

            foreach (self::STATIC_TABLE as $index => [$entryName]) {
                if (!isset(self::$staticNames[$entryName])) {
                    self::$staticNames[$entryName] = $index;
                }
            }
        }

        return self::$staticNames[$name] ?? null;
    }

    /**
     * @return array<int, array{0: string, 1: string}>
     */
    public static function staticTable(): array
    {
        return self::STATIC_TABLE;
    }
}
