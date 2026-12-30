<?php

declare(strict_types=1);

namespace Renesans\Orm;

use Closure;
use Renesans\Orm\Internal\TypeConverter;
use Renesans\Orm\Metadata\ClassMetadata;

final class Query
{
    /**
     * @param list<mixed> $parameters
     * @param (Closure(): int)|null $countProvider
     * @param (Closure(int, int): array{0: string, 1: list<mixed>, 2: bool})|null $pageProvider
     */
    public function __construct(
        private readonly EntityManager $entityManager,
        private readonly ClassMetadata $metadata,
        private readonly string $sql,
        private readonly array $parameters = [],
        private readonly bool $entitySelect = true,
        private readonly ?Closure $countProvider = null,
        private readonly ?Closure $pageProvider = null,
    ) {
    }

    public function getSQL(): string
    {
        return $this->sql;
    }

    /**
     * @return list<mixed>
     */
    public function getParameters(): array
    {
        return $this->parameters;
    }

    /**
     * @return array<int, mixed>
     */
    public function execute(): array
    {
        return $this->getResult();
    }

    /**
     * @return array<int, mixed>
     */
    public function getResult(): array
    {
        return $this->executeResult($this->sql, $this->parameters, $this->entitySelect);
    }

    /**
     * @param list<mixed> $parameters
     * @return array<int, mixed>
     */
    private function executeResult(string $sql, array $parameters, bool $entitySelect): array
    {
        $rows = $this->entityManager->getConnection()->query($sql, $parameters)->rows();

        if (!$entitySelect) {
            return $rows;
        }

        return $this->entityManager->hydrateEntities($this->metadata, $rows);
    }

    public function getOneOrNullResult(): ?object
    {
        $result = $this->executeResult($this->limitOneSql(), $this->parameters, $this->entitySelect);
        $first = $result[0] ?? null;

        return is_object($first) ? $first : null;
    }

    private function limitOneSql(): string
    {
        if (preg_match('/\bLIMIT\s+(\d+)/i', $this->sql, $matches, PREG_OFFSET_CAPTURE) === 1) {
            $value = (int) $matches[1][0];

            if ($value === 0 || $value === 1) {
                return $this->sql;
            }

            $offset = $matches[1][1];

            return substr($this->sql, 0, $offset) . '1' . substr($this->sql, $offset + strlen($matches[1][0]));
        }

        return $this->sql . ' LIMIT 1';
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getArrayResult(): array
    {
        $rows = $this->entityManager->getConnection()->query($this->sql, $this->parameters)->rows();

        if (!$this->entitySelect) {
            return $rows;
        }

        $result = [];

        foreach ($rows as $row) {
            $converted = [];
            $matched = false;

            foreach ($this->metadata->properties as $property) {
                if (!array_key_exists($property->columnName, $row)) {
                    continue;
                }

                $matched = true;
                $converted[$property->propertyName] = TypeConverter::hydrateValue(
                    $row[$property->columnName],
                    $property->type,
                    $property->enumClass,
                );
            }

            if (!$matched) {
                $converted = $row;
            }

            $result[] = $converted;
        }

        return $result;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getScalarResult(): array
    {
        return $this->entityManager->getConnection()->query($this->sql, $this->parameters)->rows();
    }

    public function getSingleScalarResult(): mixed
    {
        return $this->entityManager->getConnection()->query($this->sql, $this->parameters)->scalar();
    }

    /**
     * @param array<string, mixed> $options maxPerPage, path, query, pageParameter
     */
    public function paginate(
        int $page = 1,
        int $perPage = Paginator::DEFAULT_PER_PAGE,
        array $options = [],
    ): Paginator {
        Paginator::validatePagination($page, $perPage, $options);

        if ($this->countProvider !== null) {
            $total = ($this->countProvider)();
        } else {
            $countSql = 'SELECT COUNT(*) FROM (' . $this->sql . ') AS __renesans_count';
            $total = (int) $this->entityManager->getConnection()
                ->query($countSql, $this->parameters)
                ->scalar();
        }

        if ($total === 0) {
            $items = [];
        } elseif ($this->pageProvider !== null) {
            [$sql, $parameters, $entitySelect] = ($this->pageProvider)($page, $perPage);
            $items = $this->executeResult($sql, $parameters, $entitySelect);
        } else {
            $offset = ($page - 1) * $perPage;
            $sql = $this->sql
                . ' LIMIT ' . $perPage
                . ($offset > 0 ? ' OFFSET ' . $offset : '');
            $items = $this->executeResult($sql, $this->parameters, $this->entitySelect);
        }

        return Paginator::fromOptions($items, $total, $page, $perPage, $options);
    }
}
