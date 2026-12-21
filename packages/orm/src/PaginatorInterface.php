<?php

declare(strict_types=1);

namespace Renesans\Orm;

use Countable;
use IteratorAggregate;
use JsonSerializable;
use Traversable;

/**
 * @extends IteratorAggregate<int, mixed>
 */
interface PaginatorInterface extends Countable, IteratorAggregate, JsonSerializable
{
    /**
     * @return list<mixed>
     */
    public function getItems(): array;

    public function getTotal(): int;

    public function getPage(): int;

    public function getPerPage(): int;

    public function getLastPage(): int;

    public function getOffset(): int;

    public function hasNextPage(): bool;

    public function hasPreviousPage(): bool;

    public function hasNext(): bool;

    public function hasPrev(): bool;

    public function getNextPage(): ?int;

    public function getPreviousPage(): ?int;

    public function isEmpty(): bool;

    public function getPageUrl(int $page): ?string;

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array;

    /**
     * @return Traversable<int, mixed>
     */
    public function getIterator(): Traversable;
}
