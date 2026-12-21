<?php

declare(strict_types=1);

namespace Renesans\Orm;

interface EntityRepositoryInterface
{
    public function getEntityManager(): EntityManager;

    public function getClassName(): string;

    /**
     * @param array<string, mixed> $options
     */
    public function find(mixed $id, array $options = []): ?object;

    /**
     * @param array<string, mixed> $options
     * @return list<object>
     */
    public function findAll(array $options = []): array;

    /**
     * @param array<array-key, mixed> $criteria
     * @param array<array-key, string>|null $orderBy
     * @param array<string, mixed> $options
     * @return list<object>
     */
    public function findBy(array $criteria, ?array $orderBy = null, ?int $limit = null, ?int $offset = null, array $options = []): array;

    /**
     * @param array<array-key, mixed> $criteria
     * @param array<array-key, string>|null $orderBy
     * @param array<string, mixed> $options
     */
    public function findOneBy(array $criteria, ?array $orderBy = null, array $options = []): ?object;

    /**
     * @param array<array-key, mixed> $criteria
     * @param array<string, mixed> $options
     */
    public function count(array $criteria = [], array $options = []): int;

    public function save(object $entity, bool $flush = true): void;

    public function remove(object $entity, bool $flush = true): void;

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
    ): Paginator;
}
