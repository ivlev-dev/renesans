<?php

declare(strict_types=1);

namespace Renesans\Orm;

use ArrayIterator;
use Renesans\Orm\Exception\OrmException;
use Traversable;

final class Paginator implements PaginatorInterface
{
    public const DEFAULT_PER_PAGE = 20;

    public const MAX_PER_PAGE = 100;

    /** @var list<mixed> */
    private readonly array $items;

    /**
     * @param array<array-key, mixed> $items
     * @param array<string, mixed> $query
     */
    public function __construct(
        array $items,
        private readonly int $total,
        private readonly int $page,
        private readonly int $perPage,
        private readonly ?string $path = null,
        private readonly array $query = [],
        private readonly string $pageParameter = 'page',
    ) {
        if ($page < 1) {
            throw new OrmException('Pagination page must be greater than or equal to 1');
        }

        if ($perPage < 1) {
            throw new OrmException('Pagination perPage must be greater than or equal to 1');
        }

        if ($total < 0) {
            throw new OrmException('Pagination total must not be negative');
        }

        if (trim($this->pageParameter) === '') {
            throw new OrmException('Pagination pageParameter must not be empty');
        }

        $this->items = array_values($items);
    }

    /**
     * @param array<string, mixed> $options
     */
    public static function validatePagination(int $page, int $perPage, array $options = []): void
    {
        $maxPerPage = $options['maxPerPage'] ?? self::MAX_PER_PAGE;

        if (!is_int($maxPerPage) || $maxPerPage < 1 || $maxPerPage > self::MAX_PER_PAGE) {
            throw new OrmException(
                'Pagination option maxPerPage must be an integer between 1 and ' . self::MAX_PER_PAGE,
            );
        }

        if ($page < 1) {
            throw new OrmException('Pagination page must be greater than or equal to 1');
        }

        if ($perPage < 1) {
            throw new OrmException('Pagination perPage must be greater than or equal to 1');
        }

        if ($perPage > $maxPerPage) {
            throw new OrmException("Pagination perPage must not exceed $maxPerPage");
        }
    }

    /**
     * @param array<array-key, mixed> $items
     * @param array<string, mixed> $options
     */
    public static function fromOptions(
        array $items,
        int $total,
        int $page,
        int $perPage,
        array $options = [],
    ): self {
        $path = $options['path'] ?? null;

        if ($path !== null && (!is_string($path) || trim($path) === '')) {
            throw new OrmException('Pagination option path must be a non-empty string');
        }

        $query = $options['query'] ?? [];

        if (!is_array($query)) {
            throw new OrmException('Pagination option query must be an array');
        }

        $normalizedQuery = [];

        foreach ($query as $key => $value) {
            $normalizedQuery[(string) $key] = $value;
        }

        $pageParameter = $options['pageParameter'] ?? 'page';

        if (!is_string($pageParameter) || trim($pageParameter) === '') {
            throw new OrmException('Pagination option pageParameter must be a non-empty string');
        }

        return new self(
            $items,
            $total,
            $page,
            $perPage,
            $path,
            $normalizedQuery,
            $pageParameter,
        );
    }

    /**
     * @return list<mixed>
     */
    public function getItems(): array
    {
        return $this->items;
    }

    /**
     * @return list<mixed>
     */
    public function items(): array
    {
        return $this->items;
    }

    public function getTotal(): int
    {
        return $this->total;
    }

    public function getPage(): int
    {
        return $this->page;
    }

    public function getPerPage(): int
    {
        return $this->perPage;
    }

    public function getLastPage(): int
    {
        return max(1, (int) ceil($this->total / $this->perPage));
    }

    public function getOffset(): int
    {
        return ($this->page - 1) * $this->perPage;
    }

    public function hasNextPage(): bool
    {
        return $this->page < $this->getLastPage();
    }

    public function hasPreviousPage(): bool
    {
        return $this->page > 1;
    }

    public function hasNext(): bool
    {
        return $this->hasNextPage();
    }

    public function hasPrev(): bool
    {
        return $this->hasPreviousPage();
    }

    public function getNextPage(): ?int
    {
        return $this->hasNextPage() ? $this->page + 1 : null;
    }

    public function getPreviousPage(): ?int
    {
        return $this->hasPreviousPage() ? $this->page - 1 : null;
    }

    public function isEmpty(): bool
    {
        return $this->items === [];
    }

    public function count(): int
    {
        return count($this->items);
    }

    public function getPath(): ?string
    {
        return $this->path;
    }

    /**
     * @return array<string, mixed>
     */
    public function getQuery(): array
    {
        return $this->query;
    }

    public function getPageParameter(): string
    {
        return $this->pageParameter;
    }

    public function getPageUrl(int $page): ?string
    {
        if ($page < 1) {
            throw new OrmException('Pagination page must be greater than or equal to 1');
        }

        if ($this->path === null) {
            return null;
        }

        $query = $this->query;
        $query[$this->pageParameter] = $page;
        $queryString = http_build_query($query);

        return $queryString === '' ? $this->path : $this->path . '?' . $queryString;
    }

    /**
     * @return array{first: ?string, previous: ?string, next: ?string, last: ?string}
     */
    public function getUrls(): array
    {
        $previous = $this->getPreviousPage();
        $next = $this->getNextPage();

        return [
            'first' => $this->getPageUrl(1),
            'previous' => $previous === null ? null : $this->getPageUrl($previous),
            'next' => $next === null ? null : $this->getPageUrl($next),
            'last' => $this->getPageUrl($this->getLastPage()),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'items' => $this->items,
            'total' => $this->total,
            'page' => $this->page,
            'perPage' => $this->perPage,
            'lastPage' => $this->getLastPage(),
            'hasNext' => $this->hasNextPage(),
            'hasPrev' => $this->hasPreviousPage(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /**
     * @return Traversable<int, mixed>
     */
    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->items);
    }
}
