<?php

declare(strict_types=1);

namespace Renesans\Orm;

use Renesans\Orm\Metadata\ClassMetadata;

final class EntityRepository
{
    public function __construct(
        private readonly EntityManager $entityManager,
        private readonly string $className,
    ) {
        $this->entityManager->getClassMetadata($className);
    }

    public function getEntityManager(): EntityManager
    {
        return $this->entityManager;
    }

    public function getClassName(): string
    {
        return $this->className;
    }

    public function find(mixed $id): ?object
    {
        return $this->entityManager->find($this->className, $id);
    }

    /**
     * @return list<object>
     */
    public function findAll(): array
    {
        return $this->entityManager->findAll($this->className);
    }

    /**
     * @param array<string, mixed> $criteria
     * @param array<string, string>|null $orderBy
     * @return list<object>
     */
    public function findBy(array $criteria, ?array $orderBy = null, ?int $limit = null, ?int $offset = null): array
    {
        return $this->entityManager->findBy($this->className, $criteria, $orderBy, $limit, $offset);
    }

    /**
     * @param array<string, mixed> $criteria
     * @param array<string, string>|null $orderBy
     */
    public function findOneBy(array $criteria, ?array $orderBy = null): ?object
    {
        return $this->entityManager->findOneBy($this->className, $criteria, $orderBy);
    }

    /**
     * @param array<string, mixed> $criteria
     */
    public function count(array $criteria = []): int
    {
        $metadata = $this->entityManager->getClassMetadata($this->className);
        $alias = 'e';
        $qb = new QueryBuilder($this->entityManager, $metadata->className, $alias);
        $qb->select('COUNT(*)');

        if ($criteria !== []) {
            $params = [];
            $index = 0;

            foreach ($criteria as $field => $value) {
                $property = $metadata->getProperty($field);
                $column = $metadata->getColumnName($field);

                if ($column === null) {
                    throw new \Renesans\Orm\Exception\MappingException(
                        "Unknown field '$field' for entity '{$metadata->className}'",
                    );
                }

                $placeholder = 'p' . $index++;

                if ($value === null) {
                    $qb->andWhere($alias . '.' . $field . ' IS NULL');
                    continue;
                }

                if (is_array($value)) {
                    if ($value === []) {
                        return 0;
                    }

                    $placeholders = [];

                    foreach ($value as $item) {
                        $key = 'p' . $index++;
                        $placeholders[] = ':' . $key;
                        $qb->setParameter($key, $item);
                    }

                    $qb->andWhere($alias . '.' . $field . ' IN (' . implode(', ', $placeholders) . ')');
                    continue;
                }

                $qb->andWhere($alias . '.' . $field . ' = :' . $placeholder);
                $qb->setParameter($placeholder, $value);
            }
        }

        return (int) $qb->getSingleScalarResult();
    }
}
