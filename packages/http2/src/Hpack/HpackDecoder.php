<?php

declare(strict_types=1);

namespace Renesans\Http2\Hpack;

use InvalidArgumentException;
use Renesans\Http2\Exception\CompressionException;

final class HpackDecoder
{
    public const int DEFAULT_MAX_TABLE_SIZE = 4096;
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

    public function __construct(int $maxTableSize = self::DEFAULT_MAX_TABLE_SIZE)
    {
        if ($maxTableSize < 0) {
            throw new InvalidArgumentException('Max table size must not be negative');
        }
        $this->maxTableSize = $maxTableSize;
        $this->tableMaxSize = $maxTableSize;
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

    public function getMaxTableSize(): int
    {
        return $this->tableMaxSize;
    }

    public function getTableSize(): int
    {
        return $this->tableSize;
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
    public function decode(string $headerBlock): array
    {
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
                    $headers[] = $static[$index - 1];
                    $headerSize += $staticSizes[$index - 1];
                } else {
                    $dynamicOffset = $index - HpackStaticTable::SIZE - 1;
                    if ($dynamicOffset >= $this->count) {
                        throw new CompressionException(\sprintf('HPACK index %d is out of range', $index));
                    }
                    $entry = $this->entries[$this->sequence - $dynamicOffset];
                    $headers[] = [$entry[0], $entry[1]];
                    $headerSize += $entry[2];
                }
                $headerCount++;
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
                $headers[] = [$name, $value];
                $entrySize = \strlen($name) + \strlen($value) + self::ENTRY_OVERHEAD;
                $this->add($name, $value, $entrySize);
                $headerCount++;
                $headerSize += $entrySize;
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
                $this->evictTo($size);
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
                $headers[] = [$name, $value];
                $headerCount++;
                $headerSize += \strlen($name) + \strlen($value) + self::ENTRY_OVERHEAD;
                $seenHeader = true;
            }
        }

        $this->lastHeaderCount = $headerCount;
        $this->lastHeaderSize = $headerSize;

        return $headers;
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
        $raw = \substr($data, $offset, $length);
        $offset += $length;

        return $huffman ? HpackHuffman::decode($raw) : $raw;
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

    private function add(string $name, string $value, int $size): void
    {
        if ($size > $this->tableMaxSize) {
            $this->entries = [];
            $this->count = 0;
            $this->sequence = 0;
            $this->tableSize = 0;

            return;
        }
        $this->evictTo($this->tableMaxSize - $size);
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

    private function evictTo(int $limit): void
    {
        while ($this->tableSize > $limit && $this->count > 0) {
            $oldestSeq = $this->sequence - $this->count + 1;
            $entry = $this->entries[$oldestSeq];
            unset($this->entries[$oldestSeq]);
            $this->count--;
            $this->tableSize -= $entry[2];
        }
    }
}
