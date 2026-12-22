<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls\Internal;

use DateTimeImmutable;
use DateTimeZone;
use Renesans\Quic\QuicException;

final class Der
{
    /**
     * @return array{tag: int, value: string, raw: string, next: int}
     */
    public static function read(string $data, int &$offset): array
    {
        $length = \strlen($data);

        if ($offset < 0 || $offset + 2 > $length) {
            throw new QuicException('Truncated DER value');
        }

        $start = $offset;
        $tag = \ord($data[$offset++]);
        $lengthByte = \ord($data[$offset++]);

        if (($lengthByte & 0x80) === 0) {
            $contentLength = $lengthByte;
        } else {
            $count = $lengthByte & 0x7F;

            if ($count === 0 || $count > 4 || $offset + $count > $length) {
                throw new QuicException('Invalid DER length');
            }

            $contentLength = 0;

            for ($i = 0; $i < $count; $i++) {
                $contentLength = ($contentLength << 8) | \ord($data[$offset++]);
            }
        }

        if ($offset + $contentLength > $length) {
            throw new QuicException('Truncated DER content');
        }

        $value = \substr($data, $offset, $contentLength);
        $next = $offset + $contentLength;
        $offset = $next;

        return [
            'tag' => $tag,
            'value' => $value,
            'raw' => \substr($data, $start, $next - $start),
            'next' => $next,
        ];
    }

    /**
     * @return list<array{tag: int, value: string, raw: string, next: int}>
     */
    public static function children(string $value): array
    {
        $offset = 0;
        $length = \strlen($value);
        $result = [];

        while ($offset < $length) {
            $result[] = self::read($value, $offset);
        }

        return $result;
    }

    public static function oidHex(string $derValue): string
    {
        return \bin2hex($derValue);
    }

    public static function decodeOid(string $derValue): string
    {
        if ($derValue === '') {
            throw new QuicException('Invalid OBJECT IDENTIFIER');
        }

        $subidentifiers = [];
        $current = 0;
        $length = \strlen($derValue);

        for ($i = 0; $i < $length; $i++) {
            $byte = \ord($derValue[$i]);
            $current = ($current << 7) | ($byte & 0x7F);

            if (($byte & 0x80) === 0) {
                $subidentifiers[] = $current;
                $current = 0;
            } elseif ($i === $length - 1) {
                throw new QuicException('Truncated OBJECT IDENTIFIER');
            }
        }

        if ($subidentifiers === []) {
            throw new QuicException('Invalid OBJECT IDENTIFIER');
        }

        $firstCombined = $subidentifiers[0];

        if ($firstCombined < 40) {
            $parts = [0, $firstCombined];
        } elseif ($firstCombined < 80) {
            $parts = [1, $firstCombined - 40];
        } else {
            $parts = [2, $firstCombined - 80];
        }

        foreach (\array_slice($subidentifiers, 1) as $value) {
            $parts[] = $value;
        }

        return \implode('.', \array_map(static fn (int $part): string => (string) $part, $parts));
    }

    public static function decodeUnsignedInt(string $bytes): int
    {
        if ($bytes === '') {
            throw new QuicException('Invalid DER INTEGER');
        }

        $value = 0;
        $length = \strlen($bytes);

        for ($i = 0; $i < $length; $i++) {
            $byte = \ord($bytes[$i]);

            if ($value > (\PHP_INT_MAX >> 8)) {
                throw new QuicException('DER INTEGER is too large');
            }

            $value = ($value << 8) | $byte;
        }

        return $value;
    }

    public static function parseTime(int $tag, string $value): int
    {
        if (!\in_array($tag, [0x17, 0x18], true)) {
            throw new QuicException('Invalid ASN.1 time');
        }

        if ($tag === 0x17) {
            if (\preg_match('/^(\d{12})Z$/', $value, $matches) !== 1) {
                throw new QuicException('Invalid ASN.1 time');
            }

            $format = 'ymdHis';
            $normalized = $matches[1];
        } else {
            if (\preg_match('/^(\d{14})(?:\.\d+)?Z$/', $value, $matches) !== 1) {
                throw new QuicException('Invalid ASN.1 time');
            }

            $format = 'YmdHis';
            $normalized = $matches[1];
        }

        $time = DateTimeImmutable::createFromFormat(
            '!' . $format,
            $normalized,
            new DateTimeZone('UTC'),
        );

        if ($time === false) {
            throw new QuicException('Invalid ASN.1 time');
        }

        return $time->getTimestamp();
    }

    public static function normalizeSerialHex(string $bytes): string
    {
        $hex = \strtolower(\bin2hex($bytes));
        $hex = \ltrim($hex, '0');

        return $hex === '' ? '0' : $hex;
    }
}
