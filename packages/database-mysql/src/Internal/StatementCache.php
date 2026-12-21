<?php

declare(strict_types=1);

namespace Renesans\Database\Mysql\Internal;

final class StatementCache
{
    /** @var array<string, int> */
    private array $entries = [];

    public function __construct(private readonly int $capacity)
    {
        if ($capacity < 0) {
            throw new \InvalidArgumentException('Statement cache capacity must not be negative');
        }
    }

    public function capacity(): int
    {
        return $this->capacity;
    }

    public function count(): int
    {
        return \count($this->entries);
    }

    public function get(string $sql): ?int
    {
        if (!isset($this->entries[$sql])) {
            return null;
        }

        $id = $this->entries[$sql];
        unset($this->entries[$sql]);
        $this->entries[$sql] = $id;

        return $id;
    }

    public function put(string $sql, int $statementId): ?int
    {
        if ($this->capacity === 0) {
            return null;
        }

        if (isset($this->entries[$sql])) {
            unset($this->entries[$sql]);
        }

        $evicted = null;

        while (\count($this->entries) >= $this->capacity) {
            $oldest = \array_key_first($this->entries);

            if ($oldest === null) {
                break;
            }

            $evicted = $this->entries[$oldest];
            unset($this->entries[$oldest]);
        }

        $this->entries[$sql] = $statementId;

        return $evicted;
    }

    public function remove(string $sql): ?int
    {
        if (!isset($this->entries[$sql])) {
            return null;
        }

        $id = $this->entries[$sql];
        unset($this->entries[$sql]);

        return $id;
    }

    public function removeIf(string $sql, int $statementId): bool
    {
        if (!isset($this->entries[$sql]) || $this->entries[$sql] !== $statementId) {
            return false;
        }

        unset($this->entries[$sql]);

        return true;
    }

    public function clear(): void
    {
        $this->entries = [];
    }

    /**
     * @return list<int>
     */
    public function values(): array
    {
        return \array_values($this->entries);
    }
}
