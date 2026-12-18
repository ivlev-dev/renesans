<?php

declare(strict_types=1);

namespace Renesans\EventLoop\Internal;

final class CallbackQueue
{
    /** @var array<int, callable|null> */
    public array $items = [];

    /** @var array<int, array<int, mixed>> */
    public array $arguments = [];

    public int $head = 0;

    public int $size = 0;

    public function push(callable $callback): void
    {
        $this->items[] = $callback;
        $this->size++;
    }

    /**
     * @param array<int, mixed> $arguments
     */
    public function pushWithArguments(callable $callback, array $arguments): void
    {
        $index = \count($this->items);
        $this->items[$index] = $callback;
        $this->arguments[$index] = $arguments;
        $this->size++;
    }

    public function shift(): ?callable
    {
        if ($this->size === 0) {
            return null;
        }

        $head = $this->head;
        $callback = $this->items[$head];
        $this->items[$head] = null;
        unset($this->arguments[$head]);
        $this->head = $head + 1;
        $this->size--;
        $this->afterDrain();

        return $callback;
    }

    public function afterDrain(): void
    {
        if ($this->size === 0) {
            if ($this->items !== []) {
                $this->items = [];
                $this->arguments = [];
                $this->head = 0;
            }

            return;
        }

        if ($this->head >= 4096 && $this->head >= $this->size) {
            $this->compact();
        }
    }

    public function isEmpty(): bool
    {
        return $this->size === 0;
    }

    public function count(): int
    {
        return $this->size;
    }

    public function clear(): void
    {
        $this->items = [];
        $this->arguments = [];
        $this->head = 0;
        $this->size = 0;
    }

    private function compact(): void
    {
        $head = $this->head;
        $this->items = \array_slice($this->items, $head);
        $arguments = [];

        foreach ($this->arguments as $index => $values) {
            if ($index >= $head) {
                $arguments[$index - $head] = $values;
            }
        }

        $this->arguments = $arguments;
        $this->head = 0;
    }
}
