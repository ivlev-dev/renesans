<?php

declare(strict_types=1);

namespace Renesans\MongoDb\Odm;

final class DocumentRepository
{
    public function __construct(
        private readonly DocumentManager $manager,
        private readonly string $class,
    ) {
    }

    public function find(mixed $id): ?object
    {
        return $this->manager->find($this->class, $id);
    }

    /**
     * @return list<object>
     */
    public function findAll(): array
    {
        return $this->manager->findAll($this->class);
    }

    /**
     * @param array<string, mixed> $criteria
     * @param array<string, mixed> $sort
     * @return list<object>
     */
    public function findBy(
        array $criteria = [],
        ?int $limit = null,
        ?int $offset = null,
        array $sort = [],
    ): array {
        return $this->manager->findBy($this->class, $criteria, $limit, $offset, $sort);
    }

    /**
     * @param array<string, mixed> $criteria
     */
    public function findOneBy(array $criteria): ?object
    {
        return $this->manager->findOneBy($this->class, $criteria);
    }

    /**
     * @param array<string, mixed> $criteria
     */
    public function count(array $criteria = []): int
    {
        return $this->manager->count($this->class, $criteria);
    }

    public function getClass(): string
    {
        return $this->class;
    }

    public function getDocumentManager(): DocumentManager
    {
        return $this->manager;
    }
}
