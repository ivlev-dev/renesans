<?php

declare(strict_types=1);

namespace Renesans\Orm\Collection;

use ArrayAccess;
use Countable;
use IteratorAggregate;

/**
 * @extends ArrayAccess<int, mixed>
 * @extends IteratorAggregate<int, mixed>
 */
interface Collection extends ArrayAccess, Countable, IteratorAggregate
{
    public function add(mixed $element): bool;

    public function remove(mixed $element): mixed;

    public function contains(mixed $element): bool;

    public function clear(): void;

    /**
     * @return list<mixed>
     */
    public function toArray(): array;

    public function count(): int;

    public function isEmpty(): bool;

    public function first(): mixed;

    /**
     * @return list<mixed>
     */
    public function map(callable $callback): array;

    public function filter(callable $callback): Collection;
}
