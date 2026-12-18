<?php

declare(strict_types=1);

namespace Renesans\TwoFactor;

use InvalidArgumentException;

final class Base32
{
    private const string ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    private const string VALUE_BYTES = "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0a\x0b\x0c\x0d\x0e\x0f\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1a\x1b\x1c\x1d\x1e\x1f";

    private const string WHITESPACE = " \t\n\r\v\f";

    private const array WHITESPACE_MAP = [
        ' ' => '',
        "\t" => '',
        "\n" => '',
        "\r" => '',
        "\v" => '',
        "\f" => '',
    ];

    public static function encode(string $bytes): string
    {
        $length = strlen($bytes);

        if ($length === 0) {
            return '';
        }

        $alphabet = self::ALPHABET;
        $values = '';
        $full = intdiv($length, 5) * 5;

        for ($i = 0; $i < $full; $i += 5) {
            $b0 = ord($bytes[$i]);
            $b1 = ord($bytes[$i + 1]);
            $b2 = ord($bytes[$i + 2]);
            $b3 = ord($bytes[$i + 3]);
            $b4 = ord($bytes[$i + 4]);

            $values .= pack(
                'C8',
                $b0 >> 3,
                (($b0 & 7) << 2) | ($b1 >> 6),
                ($b1 >> 1) & 31,
                (($b1 & 1) << 4) | ($b2 >> 4),
                (($b2 & 15) << 1) | ($b3 >> 7),
                ($b3 >> 2) & 31,
                (($b3 & 3) << 3) | ($b4 >> 5),
                $b4 & 31,
            );
        }

        $output = $values === '' ? '' : strtr($values, self::VALUE_BYTES, $alphabet);

        if ($full === $length) {
            return $output;
        }

        $buffer = 0;
        $bits = 0;

        for ($i = $full; $i < $length; $i++) {
            $buffer = ($buffer << 8) | ord($bytes[$i]);
            $bits += 8;

            while ($bits >= 5) {
                $bits -= 5;
                $output .= $alphabet[($buffer >> $bits) & 31];
            }

            $buffer &= $bits > 0 ? (1 << $bits) - 1 : 0;
        }

        if ($bits > 0) {
            $output .= $alphabet[($buffer << (5 - $bits)) & 31];
        }

        return $output;
    }

    public static function decode(string $encoded): string
    {
        if ($encoded === '') {
            return '';
        }

        $clean = $encoded;

        if (strpbrk($clean, self::WHITESPACE) !== false) {
            $clean = strtr($clean, self::WHITESPACE_MAP);
        }

        $clean = strtoupper($clean);
        $body = rtrim($clean, '=');
        $length = strlen($body);

        if ($length === 0) {
            return '';
        }

        if (strspn($body, self::ALPHABET) !== $length) {
            throw new InvalidArgumentException('Base32 input contains invalid characters.');
        }

        $remainder = $length % 8;

        if ($remainder === 1 || $remainder === 3 || $remainder === 6) {
            throw new InvalidArgumentException('Base32 input has an invalid length.');
        }

        $raw = strtr($body, self::ALPHABET, self::VALUE_BYTES);
        $output = '';
        $full = $length - $remainder;

        if ($full > 0) {
            $words = unpack('N*', $raw);

            if ($words === false) {
                throw new InvalidArgumentException('Unable to decode base32 input.');
            }

            $wordCount = $full >> 2;

            for ($i = 1; $i <= $wordCount; $i += 2) {
                $a = $words[$i];
                $b = $words[$i + 1];
                $packed = ((($a >> 24) & 31) << 35)
                    | ((($a >> 16) & 31) << 30)
                    | ((($a >> 8) & 31) << 25)
                    | (($a & 31) << 20)
                    | ((($b >> 24) & 31) << 15)
                    | ((($b >> 16) & 31) << 10)
                    | ((($b >> 8) & 31) << 5)
                    | ($b & 31);

                $output .= pack(
                    'C5',
                    ($packed >> 32) & 0xFF,
                    ($packed >> 24) & 0xFF,
                    ($packed >> 16) & 0xFF,
                    ($packed >> 8) & 0xFF,
                    $packed & 0xFF,
                );
            }
        }

        if ($remainder === 0) {
            return $output;
        }

        return $output . self::decodeRemainder($raw, $full, $remainder);
    }

    private static function decodeRemainder(string $raw, int $offset, int $remainder): string
    {
        $v0 = ord($raw[$offset]);
        $v1 = ord($raw[$offset + 1]);

        if ($remainder === 2) {
            if (($v1 & 3) !== 0) {
                throw new InvalidArgumentException('Base32 input has non-zero padding bits.');
            }

            return chr((($v0 << 3) | ($v1 >> 2)) & 0xFF);
        }

        $v2 = ord($raw[$offset + 2]);
        $v3 = ord($raw[$offset + 3]);

        if ($remainder === 4) {
            if (($v3 & 15) !== 0) {
                throw new InvalidArgumentException('Base32 input has non-zero padding bits.');
            }

            return chr((($v0 << 3) | ($v1 >> 2)) & 0xFF)
                . chr(((($v1 & 3) << 6) | ($v2 << 1) | ($v3 >> 4)) & 0xFF);
        }

        $v4 = ord($raw[$offset + 4]);

        if ($remainder === 5) {
            if (($v4 & 1) !== 0) {
                throw new InvalidArgumentException('Base32 input has non-zero padding bits.');
            }

            return chr((($v0 << 3) | ($v1 >> 2)) & 0xFF)
                . chr(((($v1 & 3) << 6) | ($v2 << 1) | ($v3 >> 4)) & 0xFF)
                . chr(((($v3 & 15) << 4) | ($v4 >> 1)) & 0xFF);
        }

        $v5 = ord($raw[$offset + 5]);
        $v6 = ord($raw[$offset + 6]);

        if (($v6 & 7) !== 0) {
            throw new InvalidArgumentException('Base32 input has non-zero padding bits.');
        }

        return chr((($v0 << 3) | ($v1 >> 2)) & 0xFF)
            . chr(((($v1 & 3) << 6) | ($v2 << 1) | ($v3 >> 4)) & 0xFF)
            . chr(((($v3 & 15) << 4) | ($v4 >> 1)) & 0xFF)
            . chr(((($v4 & 1) << 7) | ($v5 << 2) | ($v6 >> 3)) & 0xFF);
    }
}
