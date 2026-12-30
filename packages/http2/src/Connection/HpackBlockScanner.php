<?php

declare(strict_types=1);

namespace Renesans\Http2\Connection;

use Renesans\Http2\ErrorCode;
use Renesans\Http2\Hpack\HpackDecoder;
use Renesans\Http2\Hpack\HpackStaticTable;

final class HpackBlockScanner
{
    /** @var list<int>|null */
    private static ?array $staticSizes = null;

    /** @var list<int>|null */
    private static ?array $staticNameLengths = null;

    public static function validate(
        string $block,
        int $maxFieldCount,
        int $maxHeaderListBytes = HpackDecoder::DEFAULT_MAX_HEADER_LIST_BYTES,
        ?HpackDecoder $decoder = null,
    ): void {
        if ($maxHeaderListBytes < 0) {
            throw new \InvalidArgumentException('Max header list size must not be negative');
        }

        $staticSizes = self::$staticSizes ??= self::staticSizes();
        $staticNameLengths = self::$staticNameLengths ??= self::staticNameLengths();
        if ($maxFieldCount < 0) {
            throw new \InvalidArgumentException('Max field count must not be negative');
        }
        $length = \strlen($block);
        $offset = 0;
        $fieldCount = 0;
        $headerSize = 0;
        $tableMaxSize = $decoder !== null ? $decoder->getMaxTableSize() : HpackDecoder::DEFAULT_MAX_TABLE_SIZE;
        $tableSize = 0;
        $dynamicNames = [];
        $dynamicSizes = [];
        $dynamicHead = 0;
        $dynamicCount = 0;

        if ($decoder !== null) {
            $entries = $decoder->getDynamicTable();

            for ($i = \count($entries) - 1; $i >= 0; $i--) {
                [$name, $value] = $entries[$i];
                $nameLength = \strlen($name);
                $entrySize = $nameLength + \strlen($value) + HpackDecoder::ENTRY_OVERHEAD;
                $dynamicNames[] = $nameLength;
                $dynamicSizes[] = $entrySize;
                $dynamicCount++;
                $tableSize += $entrySize;
            }
        }

        while ($offset < $length) {
            $byte = \ord($block[$offset]);

            if (($byte & 0x80) !== 0) {
                $low = $byte & 0x7F;
                if ($low !== 0x7F) {
                    $index = $low;
                    $offset++;
                } else {
                    $index = self::readInteger($block, $offset, 7, $length);
                }
                if ($index <= 0) {
                    throw ConnectionError::connection(ErrorCode::COMPRESSION_ERROR, 'HPACK index 0 is invalid');
                }
                if ($index <= HpackStaticTable::SIZE) {
                    $headerSize += $staticSizes[$index - 1];
                } else {
                    $dynamicOffset = $index - HpackStaticTable::SIZE - 1;
                    if ($dynamicOffset < $dynamicCount) {
                        $headerSize += $dynamicSizes[$dynamicHead + $dynamicCount - 1 - $dynamicOffset];
                    } elseif ($decoder !== null) {
                        throw ConnectionError::connection(
                            ErrorCode::COMPRESSION_ERROR,
                            \sprintf('HPACK index %d is out of range', $index),
                        );
                    }
                }
                $fieldCount++;
            } elseif (($byte & 0x40) !== 0) {
                $low = $byte & 0x3F;
                if ($low !== 0x3F) {
                    $nameIndex = $low;
                    $offset++;
                } else {
                    $nameIndex = self::readInteger($block, $offset, 6, $length);
                }
                $nameLength = $nameIndex === 0
                    ? self::skipString($block, $offset, $length)
                    : self::resolveNameLength(
                        $nameIndex,
                        $dynamicNames,
                        $dynamicHead,
                        $dynamicCount,
                        $staticNameLengths,
                        $decoder !== null,
                    );
                $valueLength = self::skipString($block, $offset, $length);
                $entrySize = $nameLength + $valueLength + HpackDecoder::ENTRY_OVERHEAD;
                $headerSize += $entrySize;
                $fieldCount++;
                self::assertLimits($fieldCount, $headerSize, $maxFieldCount, $maxHeaderListBytes);

                if ($entrySize > $tableMaxSize) {
                    $dynamicNames = [];
                    $dynamicSizes = [];
                    $dynamicHead = 0;
                    $dynamicCount = 0;
                    $tableSize = 0;
                } else {
                    while ($tableSize + $entrySize > $tableMaxSize && $dynamicCount > 0) {
                        $tableSize -= $dynamicSizes[$dynamicHead];
                        $dynamicHead++;
                        $dynamicCount--;
                    }
                    if ($dynamicCount === 0) {
                        $dynamicNames = [];
                        $dynamicSizes = [];
                        $dynamicHead = 0;
                    } elseif ($dynamicHead >= 64 && $dynamicHead >= $dynamicCount) {
                        $dynamicNames = \array_slice($dynamicNames, $dynamicHead);
                        $dynamicSizes = \array_slice($dynamicSizes, $dynamicHead);
                        $dynamicHead = 0;
                    }
                    $dynamicNames[] = $nameLength;
                    $dynamicSizes[] = $entrySize;
                    $dynamicCount++;
                    $tableSize += $entrySize;
                }
                continue;
            } elseif (($byte & 0x20) !== 0) {
                $low = $byte & 0x1F;
                if ($low !== 0x1F) {
                    $size = $low;
                    $offset++;
                } else {
                    $size = self::readInteger($block, $offset, 5, $length);
                }
                $tableMaxSize = $size;
                while ($tableSize > $tableMaxSize && $dynamicCount > 0) {
                    $tableSize -= $dynamicSizes[$dynamicHead];
                    $dynamicHead++;
                    $dynamicCount--;
                }
                if ($dynamicCount === 0) {
                    $dynamicNames = [];
                    $dynamicSizes = [];
                    $dynamicHead = 0;
                } elseif ($dynamicHead >= 64 && $dynamicHead >= $dynamicCount) {
                    $dynamicNames = \array_slice($dynamicNames, $dynamicHead);
                    $dynamicSizes = \array_slice($dynamicSizes, $dynamicHead);
                    $dynamicHead = 0;
                }
                continue;
            } else {
                $low = $byte & 0x0F;
                if ($low !== 0x0F) {
                    $nameIndex = $low;
                    $offset++;
                } else {
                    $nameIndex = self::readInteger($block, $offset, 4, $length);
                }
                $nameLength = $nameIndex === 0
                    ? self::skipString($block, $offset, $length)
                    : self::resolveNameLength(
                        $nameIndex,
                        $dynamicNames,
                        $dynamicHead,
                        $dynamicCount,
                        $staticNameLengths,
                        $decoder !== null,
                    );
                $valueLength = self::skipString($block, $offset, $length);
                $headerSize += $nameLength + $valueLength + HpackDecoder::ENTRY_OVERHEAD;
                $fieldCount++;
            }

            self::assertLimits($fieldCount, $headerSize, $maxFieldCount, $maxHeaderListBytes);
        }
    }

    private static function assertLimits(
        int $fieldCount,
        int $headerSize,
        int $maxFieldCount,
        int $maxHeaderListBytes,
    ): void {
        if ($maxFieldCount > 0 && $fieldCount > $maxFieldCount) {
            throw ConnectionError::connection(
                ErrorCode::ENHANCE_YOUR_CALM,
                'Header list exceeds maximum header count',
            );
        }

        if ($maxHeaderListBytes > 0 && $headerSize > $maxHeaderListBytes) {
            throw ConnectionError::connection(
                ErrorCode::ENHANCE_YOUR_CALM,
                'Header list exceeds maximum size',
            );
        }
    }

    /**
     * @param list<int> $dynamicNames
     * @param list<int> $staticNameLengths
     */
    private static function resolveNameLength(
        int $index,
        array $dynamicNames,
        int $dynamicHead,
        int $dynamicCount,
        array $staticNameLengths,
        bool $strict,
    ): int {
        if ($index <= HpackStaticTable::SIZE) {
            return $index > 0 ? $staticNameLengths[$index - 1] : 0;
        }

        $dynamicOffset = $index - HpackStaticTable::SIZE - 1;

        if ($dynamicOffset < $dynamicCount) {
            return $dynamicNames[$dynamicHead + $dynamicCount - 1 - $dynamicOffset];
        }

        if ($strict) {
            throw ConnectionError::connection(
                ErrorCode::COMPRESSION_ERROR,
                \sprintf('HPACK name index %d is out of range', $index),
            );
        }

        return 0;
    }

    /**
     * @return list<int>
     */
    private static function staticSizes(): array
    {
        $sizes = [];

        foreach (HpackStaticTable::entries() as $entry) {
            $sizes[] = \strlen($entry[0]) + \strlen($entry[1]) + HpackDecoder::ENTRY_OVERHEAD;
        }

        return $sizes;
    }

    /**
     * @return list<int>
     */
    private static function staticNameLengths(): array
    {
        $lengths = [];

        foreach (HpackStaticTable::entries() as $entry) {
            $lengths[] = \strlen($entry[0]);
        }

        return $lengths;
    }

    private static function readInteger(string $block, int &$offset, int $prefixBits, int $length): int
    {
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

    private static function skipString(string $block, int &$offset, int $length): int
    {
        if ($offset >= $length) {
            throw ConnectionError::connection(
                ErrorCode::COMPRESSION_ERROR,
                'Unexpected end of HPACK data while decoding string',
            );
        }

        $byte = \ord($block[$offset]);
        $huffman = ($byte & 0x80) !== 0;
        $low = $byte & 0x7F;

        if ($low !== 0x7F) {
            $stringLength = $low;
            $offset++;
        } else {
            $stringLength = self::readInteger($block, $offset, 7, $length);
        }

        if ($stringLength > $length - $offset) {
            throw ConnectionError::connection(
                ErrorCode::COMPRESSION_ERROR,
                'HPACK string length exceeds remaining data',
            );
        }

        $offset += $stringLength;

        if (!$huffman) {
            return $stringLength;
        }

        return \intdiv($stringLength * 8, 5);
    }
}
