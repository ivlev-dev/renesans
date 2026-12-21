<?php

declare(strict_types=1);

namespace Renesans\Database\Postgres\Internal;

final class StatementCache
{
    /** @var array<string, string> */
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

    public function get(string $sql): ?string
    {
        if (!isset($this->entries[$sql])) {
            return null;
        }

        $name = $this->entries[$sql];
        unset($this->entries[$sql]);
        $this->entries[$sql] = $name;

        return $name;
    }

    public function put(string $sql, string $name): ?string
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

        $this->entries[$sql] = $name;

        return $evicted;
    }

    public function remove(string $sql): ?string
    {
        if (!isset($this->entries[$sql])) {
            return null;
        }

        $name = $this->entries[$sql];
        unset($this->entries[$sql]);

        return $name;
    }

    public function clear(): void
    {
        $this->entries = [];
    }

    /**
     * @return list<string>
     */
    public function values(): array
    {
        return \array_values($this->entries);
    }
}
