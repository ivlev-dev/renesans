<?php

declare(strict_types=1);

namespace Renesans\Quic\Http3;

/**
 * QPACK dynamic table (RFC 9204, section 3.2) with FIFO eviction.
 *
 * Absolute indices are zero-based and monotonically increasing: the entry
 * inserted first has absolute index 0. Insert count equals the number of
 * entries ever inserted, matching the QPACK Required Insert Count semantics.
 */
final class QPackDynamicTable
{
    public const int ENTRY_OVERHEAD = 32;

    /** @var array<int, array{name: string, value: string, size: int}> */
    private array $entries = [];

    private int $insertCount = 0;

    private int $droppedCount = 0;

    private int $size = 0;

    private int $capacity;

    public function __construct(int $capacity = 0)
    {
        if ($capacity < 0) {
            throw new Http3Exception('QPACK dynamic table capacity must not be negative');
        }

        $this->capacity = $capacity;
    }

    public function capacity(): int
    {
        return $this->capacity;
    }

    public function setCapacity(int $capacity): void
    {
        if ($capacity < 0) {
            throw new Http3Exception('QPACK dynamic table capacity must not be negative');
        }

        $this->capacity = $capacity;

        while ($this->size > $this->capacity && $this->entries !== []) {
            $this->evictOldest();
        }
    }

    public function size(): int
    {
        return $this->size;
    }

    public function count(): int
    {
        return $this->insertCount - $this->droppedCount;
    }

    public function insertCount(): int
    {
        return $this->insertCount;
    }

    public function droppedCount(): int
    {
        return $this->droppedCount;
    }

    public function clear(): void
    {
        while ($this->entries !== []) {
            $this->evictOldest();
        }
    }

    /**
     * @return array{0: string, 1: string}
     */
    public function get(int $absoluteIndex): array
    {
        if (!isset($this->entries[$absoluteIndex])) {
            throw new Http3Exception('Unknown or evicted QPACK dynamic table entry: ' . $absoluteIndex);
        }

        $entry = $this->entries[$absoluteIndex];

        return [$entry['name'], $entry['value']];
    }

    public function has(int $absoluteIndex): bool
    {
        return isset($this->entries[$absoluteIndex]);
    }

    public function entrySize(string $name, string $value): int
    {
        return \strlen($name) + \strlen($value) + self::ENTRY_OVERHEAD;
    }

    public function canInsert(string $name, string $value): bool
    {
        return $this->capacity > 0 && $this->entrySize($name, $value) <= $this->capacity;
    }

    /**
     * Returns absolute indices of entries that would be evicted by inserting
     * an entry of the given size.
     *
     * @return list<int>
     */
    public function evictionCandidates(int $newEntrySize): array
    {
        $remaining = $this->size + $newEntrySize;
        $candidates = [];

        foreach ($this->entries as $absoluteIndex => $entry) {
            if ($remaining <= $this->capacity) {
                break;
            }

            $candidates[] = $absoluteIndex;
            $remaining -= $entry['size'];
        }

        return $candidates;
    }

    /**
     * Inserts an entry and returns its absolute index.
     */
    public function insert(string $name, string $value): int
    {
        $entrySize = $this->entrySize($name, $value);

        if ($entrySize > $this->capacity) {
            throw new Http3Exception('QPACK dynamic table entry exceeds table capacity');
        }

        while ($this->size + $entrySize > $this->capacity && $this->entries !== []) {
            $this->evictOldest();
        }

        $absoluteIndex = $this->insertCount++;
        $this->entries[$absoluteIndex] = ['name' => $name, 'value' => $value, 'size' => $entrySize];
        $this->size += $entrySize;

        return $absoluteIndex;
    }

    /**
     * Returns the newest absolute index matching both name and value.
     */
    public function findExact(string $name, string $value): ?int
    {
        for ($absoluteIndex = $this->insertCount - 1; $absoluteIndex >= $this->droppedCount; $absoluteIndex--) {
            $entry = $this->entries[$absoluteIndex] ?? null;

            if ($entry !== null && $entry['name'] === $name && $entry['value'] === $value) {
                return $absoluteIndex;
            }
        }

        return null;
    }

    /**
     * Returns the newest absolute index matching the field name.
     */
    public function findName(string $name): ?int
    {
        for ($absoluteIndex = $this->insertCount - 1; $absoluteIndex >= $this->droppedCount; $absoluteIndex--) {
            $entry = $this->entries[$absoluteIndex] ?? null;

            if ($entry !== null && $entry['name'] === $name) {
                return $absoluteIndex;
            }
        }

        return null;
    }

    /**
     * @return list<array{0: string, 1: string}>
     */
    public function entries(): array
    {
        $result = [];

        foreach ($this->entries as $entry) {
            $result[] = [$entry['name'], $entry['value']];
        }

        return $result;
    }

    private function evictOldest(): void
    {
        $key = \array_key_first($this->entries);

        if ($key === null) {
            return;
        }

        $entry = $this->entries[$key];
        unset($this->entries[$key]);
        $this->size -= $entry['size'];
        $this->droppedCount++;
    }
}
