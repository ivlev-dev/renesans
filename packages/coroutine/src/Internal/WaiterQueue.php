<?php

declare(strict_types=1);

namespace Renesans\Coroutine\Internal;

/**
 * @internal
 */
final class WaiterQueue
{
    /** @var array<int, mixed> */
    private array $items = [];

    /** @var list<int> */
    private array $order = [];

    private int $head = 0;

    private int $size = 0;

    public function push(int $id, mixed $value): void
    {
        $this->items[$id] = $value;
        $this->order[] = $id;
        $this->size++;
    }

    public function has(int $id): bool
    {
        return isset($this->items[$id]);
    }

    public function get(int $id): mixed
    {
        return $this->items[$id] ?? null;
    }

    /**
     * @return array{0: int, 1: mixed}|null
     */
    public function peek(): ?array
    {
        $order = $this->order;
        $count = \count($order);

        while ($this->head < $count) {
            $id = $order[$this->head];

            if (isset($this->items[$id])) {
                return [$id, $this->items[$id]];
            }

            $this->head++;
        }

        $this->resetOrder();

        return null;
    }

    /**
     * @return array{0: int, 1: mixed}|null
     */
    public function pop(): ?array
    {
        $entry = $this->peek();

        if ($entry === null) {
            return null;
        }

        [$id, $value] = $entry;
        unset($this->items[$id]);
        $this->size--;
        $this->head++;
        $this->compactIfNeeded();

        return [$id, $value];
    }

    public function remove(int $id): mixed
    {
        if (!isset($this->items[$id])) {
            return null;
        }

        $value = $this->items[$id];
        unset($this->items[$id]);
        $this->size--;
        $this->compactIfNeeded();

        return $value;
    }

    public function isEmpty(): bool
    {
        return $this->size === 0;
    }

    public function count(): int
    {
        return $this->size;
    }

    /**
     * @return list<mixed>
     */
    public function drain(): array
    {
        if ($this->size === 0) {
            $this->reset();

            return [];
        }

        $values = [];

        foreach ($this->order as $id) {
            if (isset($this->items[$id])) {
                $values[] = $this->items[$id];
            }
        }

        $this->reset();

        return $values;
    }

    private function compactIfNeeded(): void
    {
        if ($this->size === 0) {
            $this->reset();

            return;
        }

        if ($this->head >= 1024 && $this->head * 2 >= \count($this->order)) {
            $this->order = \array_slice($this->order, $this->head);
            $this->head = 0;
        }
    }

    private function resetOrder(): void
    {
        if ($this->order !== []) {
            $this->order = [];
            $this->head = 0;
        }
    }

    private function reset(): void
    {
        $this->items = [];
        $this->order = [];
        $this->head = 0;
        $this->size = 0;
    }
}
