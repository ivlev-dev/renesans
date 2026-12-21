<?php

declare(strict_types=1);

namespace Renesans\Jwt\Key;

use Renesans\Jwt\Exception\InvalidTokenException;
use Renesans\Jwt\Exception\JwtException;

final class Asn1
{
    public static function encodeLength(int $length): string
    {
        if ($length < 0) {
            throw new JwtException('Negative ASN.1 length');
        }

        if ($length < 0x80) {
            return chr($length);
        }

        $bytes = '';

        while ($length > 0) {
            $bytes = pack('C', $length & 0xFF) . $bytes;
            $length >>= 8;
        }

        return pack('C', 0x80 | strlen($bytes)) . $bytes;
    }

    public static function encode(int $tag, string $value): string
    {
        return pack('C', $tag) . self::encodeLength(strlen($value)) . $value;
    }

    public static function sequence(string $content): string
    {
        return self::encode(0x30, $content);
    }

    public static function octetString(string $value): string
    {
        return self::encode(0x04, $value);
    }

    public static function bitString(string $value): string
    {
        return self::encode(0x03, "\x00" . $value);
    }

    public static function nullValue(): string
    {
        return "\x05\x00";
    }

    public static function integer(string $unsignedBigEndian): string
    {
        $value = ltrim($unsignedBigEndian, "\x00");

        if ($value === '') {
            return self::encode(0x02, "\x00");
        }

        if ((ord($value[0]) & 0x80) !== 0) {
            $value = "\x00" . $value;
        }

        return self::encode(0x02, $value);
    }

    public static function integerValue(int $value): string
    {
        if ($value < 0) {
            throw new JwtException('Negative ASN.1 integer value');
        }

        if ($value === 0) {
            return self::encode(0x02, "\x00");
        }

        $bytes = '';

        while ($value > 0) {
            $bytes = chr($value & 0xFF) . $bytes;
            $value >>= 8;
        }

        return self::integer($bytes);
    }

    public static function oid(string $oid): string
    {
        $parts = explode('.', $oid);

        if (count($parts) < 2) {
            throw new JwtException('Invalid ASN.1 OID');
        }

        $numbers = [];

        foreach ($parts as $part) {
            if ($part === '' || preg_match('/^\d+$/', $part) !== 1) {
                throw new JwtException('Invalid ASN.1 OID');
            }

            $numbers[] = (int) $part;
        }

        $first = $numbers[0];
        $second = $numbers[1];
        $remaining = \array_slice($numbers, 2);

        if ($first > 2 || ($first < 2 && $second > 39)) {
            throw new JwtException('Invalid ASN.1 OID');
        }

        $content = self::base128($first * 40 + $second);

        foreach ($remaining as $number) {
            $content .= self::base128($number);
        }

        return self::encode(0x06, $content);
    }

    public static function context(int $tag, string $content, bool $constructed = true): string
    {
        return self::encode(($constructed ? 0xA0 : 0x80) | $tag, $content);
    }

    public static function pem(string $label, string $der): string
    {
        $body = chunk_split(base64_encode($der), 64, "\n");

        return "-----BEGIN {$label}-----\n{$body}-----END {$label}-----\n";
    }

    public static function pemToDer(string $pem): string
    {
        if (preg_match('/-----BEGIN ([A-Z0-9 ]+)-----\s*(.+?)\s*-----END \1-----/s', $pem, $matches) !== 1) {
            throw new JwtException('Invalid PEM block');
        }

        $body = preg_replace('/\s+/', '', $matches[2]);

        if ($body === null) {
            throw new JwtException('Invalid PEM body');
        }

        $der = base64_decode($body, true);

        if ($der === false) {
            throw new JwtException('Invalid PEM base64');
        }

        return $der;
    }

    /**
     * @return array{tag: int, value: string}
     */
    public static function readTlv(string $der, int &$offset): array
    {
        $length = strlen($der);

        if ($offset < 0 || $offset >= $length) {
            throw new JwtException('Unexpected end of ASN.1 data');
        }

        $tag = ord($der[$offset]);
        $offset++;

        if ($offset >= $length) {
            throw new JwtException('Unexpected end of ASN.1 length');
        }

        $first = ord($der[$offset]);
        $offset++;

        if ($first < 0x80) {
            $contentLength = $first;
        } else {
            $count = $first & 0x7F;

            if ($count === 0 || $count > 4 || $offset + $count > $length) {
                throw new JwtException('Unsupported ASN.1 length');
            }

            $contentLength = 0;

            for ($i = 0; $i < $count; $i++) {
                $contentLength = ($contentLength << 8) | ord($der[$offset]);
                $offset++;
            }
        }

        if ($offset + $contentLength > $length) {
            throw new JwtException('Truncated ASN.1 value');
        }

        $value = substr($der, $offset, $contentLength);
        $offset += $contentLength;

        return ['tag' => $tag, 'value' => $value];
    }

    /**
     * @return list<array{tag: int, value: string}>
     */
    public static function children(string $der): array
    {
        $result = [];
        $offset = 0;
        $length = strlen($der);

        while ($offset < $length) {
            $result[] = self::readTlv($der, $offset);
        }

        return $result;
    }

    public static function assertDecoded(string $der, string $label = 'JWK'): void
    {
        if ($der === '') {
            throw new InvalidTokenException('Empty ' . $label . ' value');
        }
    }

    private static function base128(int $number): string
    {
        $bytes = chr($number & 0x7F);
        $number >>= 7;

        while ($number > 0) {
            $bytes = chr(($number & 0x7F) | 0x80) . $bytes;
            $number >>= 7;
        }

        return $bytes;
    }
}
