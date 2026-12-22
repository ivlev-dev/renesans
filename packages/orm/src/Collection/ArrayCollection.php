<?php

declare(strict_types=1);

namespace Renesans\Orm\Collection;

use ArrayIterator;
use Renesans\Orm\Collection\Internal\ElementIndex;

final class ArrayCollection implements Collection
{
    /** @var list<mixed> */
    private array $elements = [];

    private readonly ElementIndex $index;

    /**
     * @param iterable<int, mixed> $elements
     */
    public function __construct(iterable $elements = [])
    {
        $this->index = new ElementIndex();

        foreach ($elements as $element) {
            $this->elements[] = $element;
            $this->index->add($element);
        }
    }

    public function add(mixed $element): bool
    {
        $this->elements[] = $element;
        $this->index->add($element);

        return true;
    }

    public function remove(mixed $element): mixed
    {
        foreach ($this->elements as $index => $candidate) {
            if ($candidate === $element) {
                $elements = $this->elements;
                unset($elements[$index]);
                $this->elements = array_values($elements);
                $this->index->remove($candidate);

                return $element;
            }
        }

        return null;
    }

    public function contains(mixed $element): bool
    {
        return $this->index->contains($element, $this->elements);
    }

    public function clear(): void
    {
        $this->elements = [];
        $this->index->clear();
    }

    /**
     * @return list<mixed>
     */
    public function toArray(): array
    {
        return $this->elements;
    }

    public function count(): int
    {
        return count($this->elements);
    }

    /**
     * @return ArrayIterator<int, mixed>
     */
    public function getIterator(): ArrayIterator
    {
        return new ArrayIterator($this->elements);
    }

    public function isEmpty(): bool
    {
        return $this->elements === [];
    }

    public function first(): mixed
    {
        return $this->elements[0] ?? null;
    }

    /**
     * @return list<mixed>
     */
    public function map(callable $callback): array
    {
        return array_map($callback, $this->elements);
    }

    public function filter(callable $callback): Collection
    {
        return new self(array_values(array_filter($this->elements, $callback)));
    }

    /**
     * @param mixed $offset
     */
    public function offsetExists(mixed $offset): bool
    {
        return is_int($offset) && isset($this->elements[$offset]);
    }

    /**
     * @param mixed $offset
     */
    public function offsetGet(mixed $offset): mixed
    {
        return is_int($offset) ? ($this->elements[$offset] ?? null) : null;
    }

    /**
     * @param mixed $offset
     * @param mixed $value
     */
    public function offsetSet(mixed $offset, mixed $value): void
    {
        if ($offset === null) {
            $this->elements[] = $value;
            $this->index->add($value);

            return;
        }

        if (is_int($offset)) {
            $hasReplaced = array_key_exists($offset, $this->elements);
            $replaced = $hasReplaced ? $this->elements[$offset] : null;
            $elements = $this->elements;
            $elements[$offset] = $value;
            ksort($elements);
            $this->elements = array_values($elements);

            if ($hasReplaced) {
                $this->index->remove($replaced);
            }

            $this->index->add($value);
        }
    }

    /**
     * @param mixed $offset
     */
    public function offsetUnset(mixed $offset): void
    {
        if (is_int($offset) && isset($this->elements[$offset])) {
            $removed = $this->elements[$offset];
            $elements = $this->elements;
            unset($elements[$offset]);
            $this->elements = array_values($elements);
            $this->index->remove($removed);
        }
    }
}
