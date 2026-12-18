<?php

declare(strict_types=1);

namespace Renesans\Http2\Hpack;

use InvalidArgumentException;
use Renesans\Http2\Exception\CompressionException;

final class HpackInteger
{
    public static function encode(int $value, int $prefixBits, int $prefix = 0): string
    {
        if ($prefixBits < 1 || $prefixBits > 8) {
            throw new InvalidArgumentException('Prefix bits must be in range 1..8');
        }
        if ($value < 0) {
            throw new InvalidArgumentException('Integer value must not be negative');
        }
        $max = (1 << $prefixBits) - 1;
        $high = $prefix & (0xFF ^ $max);
        if ($value < $max) {
            return chr(($high | $value) & 0xFF);
        }
        $output = chr(($high | $max) & 0xFF);
        $value -= $max;
        while ($value >= 128) {
            $output .= chr(($value & 0x7F) | 0x80);
            $value >>= 7;
        }
        $output .= chr($value & 0x7F);

        return $output;
    }

    public static function decode(string $data, int &$offset, int $prefixBits): int
    {
        if ($prefixBits < 1 || $prefixBits > 8) {
            throw new InvalidArgumentException('Prefix bits must be in range 1..8');
        }
        $length = strlen($data);
        if ($offset < 0 || $offset >= $length) {
            throw new CompressionException('Unexpected end of HPACK data while decoding integer');
        }
        $max = (1 << $prefixBits) - 1;
        $value = ord($data[$offset++]) & $max;
        if ($value < $max) {
            return $value;
        }
        $shift = 0;
        while (true) {
            if ($offset >= $length) {
                throw new CompressionException('Unexpected end of HPACK data while decoding integer');
            }
            if ($shift > 56) {
                throw new CompressionException('HPACK integer overflow');
            }
            $byte = ord($data[$offset++]);
            $chunk = $byte & 0x7F;
            $increment = $chunk << $shift;
            if ($increment > PHP_INT_MAX - $value) {
                throw new CompressionException('HPACK integer overflow');
            }
            $value += $increment;
            if (($byte & 0x80) === 0) {
                return $value;
            }
            $shift += 7;
        }
    }
}
