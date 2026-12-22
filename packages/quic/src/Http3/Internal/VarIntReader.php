<?php

declare(strict_types=1);

namespace Renesans\Quic\Http3\Internal;

use Renesans\Quic\Http3\Http3Exception;
use Renesans\Quic\QuicException;
use Renesans\Quic\VarInt;

/**
 * Partial-buffer QUIC varint reader for HTTP/3 stream prefixes and frame payloads.
 *
 * @internal
 */
final class VarIntReader
{
    public static function tryRead(string $buffer, int $offset, int &$consumed): ?int
    {
        $length = \strlen($buffer);

        if ($offset >= $length) {
            $consumed = 0;

            return null;
        }

        $first = \ord($buffer[$offset]);
        $width = 1 << ($first >> 6);

        if ($offset + $width > $length) {
            $consumed = 0;

            return null;
        }

        $value = $first & 0x3F;

        for ($index = 1; $index < $width; $index++) {
            $value = ($value << 8) | \ord($buffer[$offset + $index]);
        }

        $consumed = $width;

        return $value;
    }

    public static function decodeSingle(string $payload, string $frameName): int
    {
        $offset = 0;

        try {
            $value = VarInt::decode($payload, $offset);
        } catch (QuicException) {
            throw new Http3Exception('Malformed HTTP/3 ' . $frameName . ' frame');
        }

        if ($offset !== \strlen($payload)) {
            throw new Http3Exception('Trailing bytes in HTTP/3 ' . $frameName . ' frame');
        }

        return $value;
    }
}
