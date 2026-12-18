<?php

declare(strict_types=1);

namespace Renesans\Database;

interface ConnectionInterface
{
    /**
     * @param array<int|string, mixed> $params
     */
    public function query(string $sql, array $params = []): Result;

    /**
     * @param array<int|string, mixed> $params
     */
    public function execute(string $sql, array $params = []): Result;

    public function transaction(callable $callback): mixed;

    public function beginTransaction(): void;

    public function commit(): void;

    public function rollBack(): void;

    public function inTransaction(): bool;

    public function lastInsertId(): ?string;

    public function isClosed(): bool;

    public function close(): void;

    public function getDriverName(): string;
}
