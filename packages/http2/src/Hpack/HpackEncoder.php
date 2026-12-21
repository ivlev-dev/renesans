<?php

declare(strict_types=1);

namespace Renesans\Http2\Hpack;

use InvalidArgumentException;

final class HpackEncoder
{
    public const int DEFAULT_MAX_TABLE_SIZE = 4096;
    public const int ENTRY_OVERHEAD = 32;

    private const array NEVER_INDEXED = [
        'authorization' => true,
        'proxy-authorization' => true,
        'cookie' => true,
    ];

    private const array SENSITIVE_HEADERS = [
        'authorization' => true,
        'proxy-authorization' => true,
        'cookie' => true,
        'set-cookie' => true,
    ];

    /**
     * @var array<int, array{0: string, 1: string, 2: int}>
     */
    private array $entries = [];

    /**
     * @var array<string, int>
     */
    private array $nameIndex = [];

    /**
     * @var array<string, array<string, int>>
     */
    private array $exactIndex = [];

    private int $count = 0;
    private int $sequence = 0;
    private int $tableSize = 0;
    private int $maxTableSize;
    private bool $pendingSizeUpdate;

    /**
     * @var array<string, string>
     */
    private static array $stringCache = [];

    /**
     * @var array<string, int>|null
     */
    private static ?array $staticNames = null;

    /**
     * @var array<string, array<string, int>>|null
     */
    private static ?array $staticExact = null;

    private const int STRING_CACHE_LIMIT = 4096;

    private const int STRING_CACHE_MAX_LENGTH = 256;

    public function __construct(int $maxTableSize = self::DEFAULT_MAX_TABLE_SIZE)
    {
        if ($maxTableSize < 0) {
            throw new InvalidArgumentException('Max table size must not be negative');
        }
        $this->maxTableSize = $maxTableSize;
        $this->pendingSizeUpdate = $maxTableSize !== self::DEFAULT_MAX_TABLE_SIZE;
    }

    public function setMaxTableSize(int $size): void
    {
        if ($size < 0) {
            throw new InvalidArgumentException('Max table size must not be negative');
        }
        if ($size === $this->maxTableSize) {
            return;
        }
        $this->maxTableSize = $size;
        $this->evictTo($size);
        $this->pendingSizeUpdate = true;
    }

    /**
     * @param list<array{0: string, 1: string}> $headers
     */
    public function encode(array $headers): string
    {
        $output = $this->beginBlock();
        foreach ($headers as $header) {
            $output .= $this->encodeHeader($header[0], $header[1]);
        }

        return $output;
    }

    public function beginBlock(): string
    {
        if (!$this->pendingSizeUpdate) {
            return '';
        }
        $this->pendingSizeUpdate = false;

        return HpackInteger::encode($this->maxTableSize, 5, 0x20);
    }

    public function encodeHeader(string $name, string $value): string
    {
        $prefix = $this->pendingSizeUpdate ? $this->beginBlock() : '';
        $lowerName = \strtolower($name);
        $sensitive = isset(self::SENSITIVE_HEADERS[$lowerName]);
        if (isset(self::NEVER_INDEXED[$lowerName])) {
            return $prefix . $this->encodeLiteralWithoutIndexing($name, $value, $sensitive);
        }
        $staticExact = self::$staticExact ??= HpackStaticTable::exactMap();
        $index = $staticExact[$name][$value] ?? null;
        if ($index === null) {
            $index = $this->findDynamicExact($name, $value);
        }
        if ($index !== null) {
            return $prefix . ($index < 127 ? \chr(0x80 | ($index & 0x7F)) : HpackInteger::encode($index, 7, 0x80));
        }
        $staticNames = self::$staticNames ??= HpackStaticTable::nameMap();
        $nameIndex = $staticNames[$name] ?? null;
        if ($nameIndex === null) {
            $nameIndex = $this->findDynamicName($name);
        }
        if ($nameIndex !== null) {
            $encoded = $nameIndex < 63 ? \chr(0x40 | ($nameIndex & 0x3F)) : HpackInteger::encode($nameIndex, 6, 0x40);
        } else {
            $encoded = "\x40" . $this->encodeString($name);
        }
        $encoded .= $this->encodeString($value, !$sensitive);
        $this->add($name, $value);

        return $prefix . $encoded;
    }

    public function getTableSize(): int
    {
        return $this->tableSize;
    }

    public function getMaxTableSize(): int
    {
        return $this->maxTableSize;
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

    private function encodeLiteralWithoutIndexing(string $name, string $value, bool $sensitive = false): string
    {
        $staticNames = self::$staticNames ??= HpackStaticTable::nameMap();
        $nameIndex = $staticNames[$name] ?? null;
        if ($nameIndex === null) {
            $nameIndex = $this->findDynamicName($name);
        }
        if ($nameIndex !== null) {
            $prefix = $nameIndex < 15 ? \chr(0x10 | ($nameIndex & 0x0F)) : HpackInteger::encode($nameIndex, 4, 0x10);

            return $prefix . $this->encodeString($value, !$sensitive);
        }

        return "\x10" . $this->encodeString($name) . $this->encodeString($value, !$sensitive);
    }

    private function encodeString(string $value, bool $cache = true): string
    {
        $length = \strlen($value);
        if ($length === 0) {
            return "\x00";
        }
        if ($cache && $length <= self::STRING_CACHE_MAX_LENGTH) {
            $cached = self::$stringCache[$value] ?? null;
            if ($cached !== null) {
                return $cached;
            }
        }
        $encoded = HpackHuffman::encode($value);
        $encodedLength = \strlen($encoded);
        if ($encodedLength < $length) {
            $result = ($encodedLength < 127 ? \chr(0x80 | $encodedLength) : HpackInteger::encode($encodedLength, 7, 0x80)) . $encoded;
        } else {
            $result = ($length < 127 ? \chr($length) : HpackInteger::encode($length, 7, 0x00)) . $value;
        }
        if ($cache && $length <= self::STRING_CACHE_MAX_LENGTH) {
            if (\count(self::$stringCache) >= self::STRING_CACHE_LIMIT) {
                self::$stringCache = [];
            }
            self::$stringCache[$value] = $result;
        }

        return $result;
    }

    private function findDynamicExact(string $name, string $value): ?int
    {
        $seq = $this->exactIndex[$name][$value] ?? null;
        if ($seq === null) {
            return null;
        }

        return HpackStaticTable::SIZE + 1 + ($this->sequence - $seq);
    }

    private function findDynamicName(string $name): ?int
    {
        $seq = $this->nameIndex[$name] ?? null;
        if ($seq === null) {
            return null;
        }

        return HpackStaticTable::SIZE + 1 + ($this->sequence - $seq);
    }

    private function add(string $name, string $value): void
    {
        $size = strlen($name) + strlen($value) + self::ENTRY_OVERHEAD;
        if ($size > $this->maxTableSize) {
            $this->clear();

            return;
        }
        $this->evictTo($this->maxTableSize - $size);
        $seq = ++$this->sequence;
        $this->entries[$seq] = [$name, $value, $size];
        $this->nameIndex[$name] = $seq;
        $this->exactIndex[$name][$value] = $seq;
        $this->count++;
        $this->tableSize += $size;
    }

    private function clear(): void
    {
        $this->entries = [];
        $this->nameIndex = [];
        $this->exactIndex = [];
        $this->count = 0;
        $this->sequence = 0;
        $this->tableSize = 0;
    }

    private function evictTo(int $limit): void
    {
        while ($this->tableSize > $limit && $this->count > 0) {
            $oldestSeq = $this->sequence - $this->count + 1;
            $entry = $this->entries[$oldestSeq];
            unset($this->entries[$oldestSeq]);
            $this->count--;
            $this->tableSize -= $entry[2];
            $name = $entry[0];
            $value = $entry[1];
            if (($this->nameIndex[$name] ?? null) === $oldestSeq) {
                unset($this->nameIndex[$name]);
            }
            if (($this->exactIndex[$name][$value] ?? null) === $oldestSeq) {
                unset($this->exactIndex[$name][$value]);
                if (isset($this->exactIndex[$name]) && $this->exactIndex[$name] === []) {
                    unset($this->exactIndex[$name]);
                }
            }
        }
    }
}
