<?php

declare(strict_types=1);

namespace Renesans\Orm;

use Renesans\Orm\Internal\TypeConverter;
use Renesans\Orm\Metadata\ClassMetadata;

final class Query
{
    /**
     * @param list<mixed> $parameters
     */
    public function __construct(
        private readonly EntityManager $entityManager,
        private readonly ClassMetadata $metadata,
        private readonly string $sql,
        private readonly array $parameters = [],
        private readonly bool $entitySelect = true,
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
        $rows = $this->entityManager->getConnection()->query($this->sql, $this->parameters)->rows();

        if (!$this->entitySelect) {
            return $rows;
        }

        $entities = [];

        foreach ($rows as $row) {
            $entities[] = $this->entityManager->hydrateEntity($this->metadata, $row);
        }

        return $entities;
    }

    public function getOneOrNullResult(): ?object
    {
        $result = $this->getResult();
        $first = $result[0] ?? null;

        return is_object($first) ? $first : null;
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
                $converted[$property->propertyName] = TypeConverter::hydrateValue($row[$property->columnName], $property->type);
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
}
