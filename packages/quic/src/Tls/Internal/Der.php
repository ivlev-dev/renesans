<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls\Internal;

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

    public static function normalizeSerialHex(string $bytes): string
    {
        $hex = \strtolower(\bin2hex($bytes));
        $hex = \ltrim($hex, '0');

        return $hex === '' ? '0' : $hex;
    }
}
