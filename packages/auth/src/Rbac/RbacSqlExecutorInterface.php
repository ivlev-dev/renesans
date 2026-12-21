<?php

declare(strict_types=1);

namespace Renesans\Auth\Rbac;

interface RbacSqlExecutorInterface
{
    /**
     * @param array<int|string, mixed> $params
     * @return list<array<string, mixed>>
     */
    public function select(string $sql, array $params = []): array;

    /**
     * @param array<int|string, mixed> $params
     */
    public function execute(string $sql, array $params = []): int;

    public function transaction(callable $callback): mixed;

    public function driverName(): string;
}
