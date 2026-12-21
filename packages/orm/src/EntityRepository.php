<?php

declare(strict_types=1);

namespace Renesans\Orm;

use Renesans\Orm\Metadata\ClassMetadata;

class EntityRepository implements EntityRepositoryInterface
{
    protected readonly ClassMetadata $metadata;

    public function __construct(
        protected readonly EntityManager $entityManager,
        protected readonly string $className,
    ) {
        $this->metadata = $this->entityManager->getClassMetadata($className);
    }

    public function getEntityManager(): EntityManager
    {
        return $this->entityManager;
    }

    public function getClassName(): string
    {
        return $this->className;
    }

    public function getMetadata(): ClassMetadata
    {
        return $this->metadata;
    }

    /**
     * @param array<string, mixed> $options
     */
    public function find(mixed $id, array $options = []): ?object
    {
        return $this->entityManager->find($this->className, $id, $options);
    }

    /**
     * @param array<string, mixed> $options
     * @return list<object>
     */
    public function findAll(array $options = []): array
    {
        return $this->entityManager->findAll($this->className, $options);
    }

    /**
     * @param array<array-key, mixed> $criteria
     * @param array<array-key, string>|null $orderBy
     * @param array<string, mixed> $options
     * @return list<object>
     */
    public function findBy(array $criteria, ?array $orderBy = null, ?int $limit = null, ?int $offset = null, array $options = []): array
    {
        return $this->entityManager->findBy($this->className, $criteria, $orderBy, $limit, $offset, $options);
    }

    /**
     * @param array<array-key, mixed> $criteria
     * @param array<array-key, string>|null $orderBy
     * @param array<string, mixed> $options
     */
    public function findOneBy(array $criteria, ?array $orderBy = null, array $options = []): ?object
    {
        return $this->entityManager->findOneBy($this->className, $criteria, $orderBy, $options);
    }

    /**
     * @param array<array-key, mixed> $criteria
     * @param array<string, mixed> $options
     */
    public function count(array $criteria = [], array $options = []): int
    {
        return $this->entityManager->count($this->className, $criteria, $options);
    }

    public function save(object $entity, bool $flush = true): void
    {
        $this->entityManager->persist($entity);

        if ($flush) {
            $this->entityManager->flush();
        }
    }

    public function remove(object $entity, bool $flush = true): void
    {
        $this->entityManager->remove($entity);

        if ($flush) {
            $this->entityManager->flush();
        }
    }

    /**
     * @param array<array-key, mixed> $criteria
     * @param array<array-key, string>|null $orderBy
     * @param array<string, mixed> $options
     */
    public function paginate(
        array $criteria = [],
        int $page = 1,
        int $perPage = Paginator::DEFAULT_PER_PAGE,
        ?array $orderBy = null,
        array $options = [],
    ): Paginator {
        return $this->entityManager->paginate(
            $this->className,
            $criteria,
            $page,
            $perPage,
            $orderBy,
            $options,
        );
    }
}
