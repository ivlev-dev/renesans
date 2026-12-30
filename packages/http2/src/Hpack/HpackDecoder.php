<?php

declare(strict_types=1);

namespace Renesans\Http2\Hpack;

use InvalidArgumentException;
use Renesans\Http2\Exception\CompressionException;
use Renesans\Http2\Exception\HeaderListLimitException;

final class HpackDecoder
{
    public const int DEFAULT_MAX_TABLE_SIZE = 4096;
    public const int DEFAULT_MAX_FIELD_COUNT = 65_536;
    public const int DEFAULT_MAX_HEADER_LIST_BYTES = 16_777_216;
    public const int ENTRY_OVERHEAD = 32;

    /**
     * @var array<int, array{0: string, 1: string, 2: int}>
     */
    private array $entries = [];

    private int $count = 0;
    private int $sequence = 0;
    private int $tableSize = 0;
    private int $maxTableSize;
    private int $tableMaxSize;
    private int $maxFieldCount;
    private int $maxHeaderListBytes;
    private int $lastHeaderCount = 0;
    private int $lastHeaderSize = 0;

    /**
     * @var list<array{0: string, 1: string}>|null
     */
    private static ?array $staticEntries = null;

    /**
     * @var list<int>|null
     */
    private static ?array $staticSizes = null;

    public function __construct(
        int $maxTableSize = self::DEFAULT_MAX_TABLE_SIZE,
        int $maxFieldCount = self::DEFAULT_MAX_FIELD_COUNT,
        int $maxHeaderListBytes = self::DEFAULT_MAX_HEADER_LIST_BYTES,
    ) {
        if ($maxTableSize < 0) {
            throw new InvalidArgumentException('Max table size must not be negative');
        }
        if ($maxFieldCount < 0) {
            throw new InvalidArgumentException('Max field count must not be negative');
        }
        if ($maxHeaderListBytes < 0) {
            throw new InvalidArgumentException('Max header list size must not be negative');
        }
        $this->maxTableSize = $maxTableSize;
        $this->tableMaxSize = $maxTableSize;
        $this->maxFieldCount = $maxFieldCount;
        $this->maxHeaderListBytes = $maxHeaderListBytes;
    }

    public function setMaxTableSize(int $size): void
    {
        if ($size < 0) {
            throw new InvalidArgumentException('Max table size must not be negative');
        }
        $this->maxTableSize = $size;
        if ($this->tableMaxSize > $size) {
            $this->tableMaxSize = $size;
            $this->evictTo($size);
        } else {
            $this->tableMaxSize = $size;
        }
    }

    public function setLimits(int $maxFieldCount, int $maxHeaderListBytes): void
    {
        if ($maxFieldCount < 0) {
            throw new InvalidArgumentException('Max field count must not be negative');
        }
        if ($maxHeaderListBytes < 0) {
            throw new InvalidArgumentException('Max header list size must not be negative');
        }
        $this->maxFieldCount = $maxFieldCount;
        $this->maxHeaderListBytes = $maxHeaderListBytes;
    }

    public function getMaxTableSize(): int
    {
        return $this->tableMaxSize;
    }

    public function getTableSize(): int
    {
        return $this->tableSize;
    }

    public function getMaxFieldCount(): int
    {
        return $this->maxFieldCount;
    }

    public function getMaxHeaderListBytes(): int
    {
        return $this->maxHeaderListBytes;
    }

    public function getLastHeaderCount(): int
    {
        return $this->lastHeaderCount;
    }

    public function getLastHeaderSize(): int
    {
        return $this->lastHeaderSize;
    }

    /**
     * @return list<array{0: string, 1: string}>
     */
    public function getDynamicTable(): array
    {
        $table = [];
        $oldest = $this->sequence - $this->count + 1;
        for ($seq = $this->sequence; $seq >= $oldest; $seq--) {
            $entry = $this->entries[$seq];
            $table[] = [$entry[0], $entry[1]];
        }

        return $table;
    }

    public function reset(): void
    {
        $this->entries = [];
        $this->count = 0;
        $this->sequence = 0;
        $this->tableSize = 0;
    }

    /**
     * @return list<array{0: string, 1: string}>
     */
    public function decode(
        string $headerBlock,
        ?int $maxFieldCount = null,
        ?int $maxHeaderListBytes = null,
    ): array {
        $fieldLimit = $maxFieldCount ?? $this->maxFieldCount;
        $byteLimit = $maxHeaderListBytes ?? $this->maxHeaderListBytes;

        if ($fieldLimit < 0) {
            throw new InvalidArgumentException('Max field count must not be negative');
        }
        if ($byteLimit < 0) {
            throw new InvalidArgumentException('Max header list size must not be negative');
        }

        $countBackup = $this->count;
        $sequenceBackup = $this->sequence;
        $tableSizeBackup = $this->tableSize;
        $tableMaxSizeBackup = $this->tableMaxSize;

        $headers = [];
        $offset = 0;
        $length = \strlen($headerBlock);
        $seenHeader = false;
        if (self::$staticEntries === null) {
            self::initStatic();
        }
        $static = self::$staticEntries ?? [];
        $staticSizes = self::$staticSizes ?? [];
        $headerCount = 0;
        $headerSize = 0;

        try {
            while ($offset < $length) {
                $byte = \ord($headerBlock[$offset]);
                if (($byte & 0x80) !== 0) {
                    $low = $byte & 0x7F;
                    if ($low !== 0x7F) {
                        $index = $low;
                        $offset++;
                    } else {
                        $index = HpackInteger::decode($headerBlock, $offset, 7);
                    }
                    if ($index <= 0) {
                        throw new CompressionException('HPACK index 0 is invalid');
                    }
                    if ($index <= HpackStaticTable::SIZE) {
                        $headerSize += $staticSizes[$index - 1];
                        $headerCount++;
                        $this->assertListLimits($headerCount, $headerSize, $fieldLimit, $byteLimit);
                        $headers[] = $static[$index - 1];
                    } else {
                        $dynamicOffset = $index - HpackStaticTable::SIZE - 1;
                        if ($dynamicOffset >= $this->count) {
                            throw new CompressionException(\sprintf('HPACK index %d is out of range', $index));
                        }
                        $entry = $this->entries[$this->sequence - $dynamicOffset];
                        $headerSize += $entry[2];
                        $headerCount++;
                        $this->assertListLimits($headerCount, $headerSize, $fieldLimit, $byteLimit);
                        $headers[] = [$entry[0], $entry[1]];
                    }
                    $seenHeader = true;
                } elseif (($byte & 0x40) !== 0) {
                    $low = $byte & 0x3F;
                    if ($low !== 0x3F) {
                        $index = $low;
                        $offset++;
                    } else {
                        $index = HpackInteger::decode($headerBlock, $offset, 6);
                    }
                    $name = $index === 0 ? $this->decodeString($headerBlock, $offset, $length) : $this->resolveName($index);
                    $value = $this->decodeString($headerBlock, $offset, $length);
                    $entrySize = \strlen($name) + \strlen($value) + self::ENTRY_OVERHEAD;
                    $headerSize += $entrySize;
                    $headerCount++;
                    $this->assertListLimits($headerCount, $headerSize, $fieldLimit, $byteLimit);
                    $headers[] = [$name, $value];
                    $this->add($name, $value, $entrySize, true);
                    $seenHeader = true;
                } elseif (($byte & 0x20) !== 0) {
                    if ($seenHeader) {
                        throw new CompressionException('Dynamic table size update is only allowed at the start of a header block');
                    }
                    $low = $byte & 0x1F;
                    if ($low !== 0x1F) {
                        $size = $low;
                        $offset++;
                    } else {
                        $size = HpackInteger::decode($headerBlock, $offset, 5);
                    }
                    if ($size > $this->maxTableSize) {
                        throw new CompressionException('Dynamic table size update exceeds allowed maximum');
                    }
                    $this->tableMaxSize = $size;
                    $this->evictTo($size, true);
                } else {
                    $low = $byte & 0x0F;
                    if ($low !== 0x0F) {
                        $index = $low;
                        $offset++;
                    } else {
                        $index = HpackInteger::decode($headerBlock, $offset, 4);
                    }
                    $name = $index === 0 ? $this->decodeString($headerBlock, $offset, $length) : $this->resolveName($index);
                    $value = $this->decodeString($headerBlock, $offset, $length);
                    $headerSize += \strlen($name) + \strlen($value) + self::ENTRY_OVERHEAD;
                    $headerCount++;
                    $this->assertListLimits($headerCount, $headerSize, $fieldLimit, $byteLimit);
                    $headers[] = [$name, $value];
                    $seenHeader = true;
                }
            }
        } catch (\Throwable $error) {
            for ($seq = $sequenceBackup + 1; $seq <= $this->sequence; $seq++) {
                unset($this->entries[$seq]);
            }
            $this->count = $countBackup;
            $this->sequence = $sequenceBackup;
            $this->tableSize = $tableSizeBackup;
            $this->tableMaxSize = $tableMaxSizeBackup;

            throw $error;
        }

        if ($this->count === 0) {
            $this->entries = [];
        } else {
            $oldestLive = $this->sequence - $this->count + 1;
            while (($oldestKey = \array_key_first($this->entries)) !== null && $oldestKey < $oldestLive) {
                unset($this->entries[$oldestKey]);
            }
        }

        $this->lastHeaderCount = $headerCount;
        $this->lastHeaderSize = $headerSize;

        return $headers;
    }

    private function assertListLimits(int $headerCount, int $headerSize, int $fieldLimit, int $byteLimit): void
    {
        if ($fieldLimit > 0 && $headerCount > $fieldLimit) {
            throw new HeaderListLimitException('HPACK header count exceeds limit', true);
        }
        if ($byteLimit > 0 && $headerSize > $byteLimit) {
            throw new HeaderListLimitException('HPACK header list size exceeds limit', false);
        }
    }

    private function decodeString(string $data, int &$offset, int $dataLength): string
    {
        if ($offset >= $dataLength) {
            throw new CompressionException('Unexpected end of HPACK data while decoding string');
        }
        $byte = \ord($data[$offset]);
        $huffman = ($byte & 0x80) !== 0;
        $low = $byte & 0x7F;
        if ($low !== 0x7F) {
            $length = $low;
            $offset++;
        } else {
            $length = HpackInteger::decode($data, $offset, 7);
        }
        if ($length > $dataLength - $offset) {
            throw new CompressionException('HPACK string length exceeds remaining data');
        }
        if ($length === 0) {
            return '';
        }
        $rawOffset = $offset;
        $offset += $length;

        if (!$huffman) {
            return \substr($data, $rawOffset, $length);
        }

        if ($length <= HpackHuffman::DECODE_CACHE_MAX_INPUT) {
            return HpackHuffman::decode(\substr($data, $rawOffset, $length));
        }

        return HpackHuffman::decodeSlice($data, $rawOffset, $length);
    }

    private function resolveName(int $index): string
    {
        if ($index <= HpackStaticTable::SIZE) {
            $static = self::$staticEntries ??= HpackStaticTable::entries();

            return $static[$index - 1][0];
        }
        $dynamicOffset = $index - HpackStaticTable::SIZE - 1;
        if ($dynamicOffset >= $this->count) {
            throw new CompressionException(\sprintf('HPACK name index %d is out of range', $index));
        }

        return $this->entries[$this->sequence - $dynamicOffset][0];
    }

    private function add(string $name, string $value, int $size, bool $deferPrune = false): void
    {
        if ($size > $this->tableMaxSize) {
            if (!$deferPrune) {
                $this->entries = [];
            }
            $this->count = 0;
            $this->tableSize = 0;

            return;
        }
        $this->evictTo($this->tableMaxSize - $size, $deferPrune);
        $seq = ++$this->sequence;
        $this->entries[$seq] = [$name, $value, $size];
        $this->count++;
        $this->tableSize += $size;
    }

    private static function initStatic(): void
    {
        $entries = HpackStaticTable::entries();
        $sizes = [];
        foreach ($entries as $entry) {
            $sizes[] = \strlen($entry[0]) + \strlen($entry[1]) + self::ENTRY_OVERHEAD;
        }
        self::$staticEntries = $entries;
        self::$staticSizes = $sizes;
    }

    private function evictTo(int $limit, bool $deferPrune = false): void
    {
        while ($this->tableSize > $limit && $this->count > 0) {
            $oldestSeq = $this->sequence - $this->count + 1;
            $entry = $this->entries[$oldestSeq];
            if (!$deferPrune) {
                unset($this->entries[$oldestSeq]);
            }
            $this->count--;
            $this->tableSize -= $entry[2];
        }
    }
}
