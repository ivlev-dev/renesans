<?php

declare(strict_types=1);

namespace Renesans\Http2\Connection;

use Renesans\Http2\ErrorCode;

/**
 * Lightweight HPACK block scanner that counts header fields before the
 * decoder allocates header arrays, bounding indexed-reference amplification
 * and rejecting truncated representations early.
 */
final class HpackBlockScanner
{
    public static function validate(string $block, int $maxFieldCount): void
    {
        $length = \strlen($block);
        $offset = 0;
        $fieldCount = 0;

        while ($offset < $length) {
            $byte = \ord($block[$offset]);

            if (($byte & 0x80) !== 0) {
                self::readInteger($block, $offset, 7);
                $fieldCount++;
            } elseif (($byte & 0x40) !== 0) {
                $nameIndex = self::readInteger($block, $offset, 6);

                if ($nameIndex === 0) {
                    self::skipString($block, $offset);
                }

                self::skipString($block, $offset);
                $fieldCount++;
            } elseif (($byte & 0x20) !== 0) {
                self::readInteger($block, $offset, 5);
            } else {
                $nameIndex = self::readInteger($block, $offset, 4);

                if ($nameIndex === 0) {
                    self::skipString($block, $offset);
                }

                self::skipString($block, $offset);
                $fieldCount++;
            }

            if ($maxFieldCount > 0 && $fieldCount > $maxFieldCount) {
                throw ConnectionError::connection(
                    ErrorCode::ENHANCE_YOUR_CALM,
                    'Header list exceeds maximum header count',
                );
            }
        }
    }

    private static function readInteger(string $block, int &$offset, int $prefixBits): int
    {
        $length = \strlen($block);

        if ($offset < 0 || $offset >= $length) {
            throw ConnectionError::connection(
                ErrorCode::COMPRESSION_ERROR,
                'Unexpected end of HPACK data while decoding integer',
            );
        }

        $max = (1 << $prefixBits) - 1;
        $value = \ord($block[$offset++]) & $max;

        if ($value < $max) {
            return $value;
        }

        $shift = 0;

        while (true) {
            if ($offset >= $length) {
                throw ConnectionError::connection(
                    ErrorCode::COMPRESSION_ERROR,
                    'Unexpected end of HPACK data while decoding integer',
                );
            }

            if ($shift > 56) {
                throw ConnectionError::connection(ErrorCode::COMPRESSION_ERROR, 'HPACK integer overflow');
            }

            $byte = \ord($block[$offset++]);
            $chunk = $byte & 0x7F;
            $increment = $chunk << $shift;

            if ($increment > PHP_INT_MAX - $value) {
                throw ConnectionError::connection(ErrorCode::COMPRESSION_ERROR, 'HPACK integer overflow');
            }

            $value += $increment;

            if (($byte & 0x80) === 0) {
                return $value;
            }

            $shift += 7;
        }
    }

    private static function skipString(string $block, int &$offset): void
    {
        $length = \strlen($block);

        if ($offset >= $length) {
            throw ConnectionError::connection(
                ErrorCode::COMPRESSION_ERROR,
                'Unexpected end of HPACK data while decoding string',
            );
        }

        $byte = \ord($block[$offset]);
        $low = $byte & 0x7F;

        if ($low !== 0x7F) {
            $stringLength = $low;
            $offset++;
        } else {
            $stringLength = self::readInteger($block, $offset, 7);
        }

        if ($stringLength > $length - $offset) {
            throw ConnectionError::connection(
                ErrorCode::COMPRESSION_ERROR,
                'HPACK string length exceeds remaining data',
            );
        }

        $offset += $stringLength;
    }
}
