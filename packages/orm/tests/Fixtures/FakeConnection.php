<?php

declare(strict_types=1);

namespace Renesans\Orm\Tests\Fixtures;

use Renesans\Database\ConnectionInterface;
use Renesans\Database\Result;

final class FakeConnection implements ConnectionInterface
{
    public function __construct(
        private readonly string $driverName = 'sqlite',
    ) {
    }

    public function query(string $sql, array $params = []): Result
    {
        return new Result();
    }

    public function execute(string $sql, array $params = []): Result
    {
        return new Result();
    }

    public function transaction(callable $callback): mixed
    {
        return $callback($this);
    }

    public function beginTransaction(): void
    {
    }

    public function commit(): void
    {
    }

    public function rollBack(): void
    {
    }

    public function inTransaction(): bool
    {
        return false;
    }

    public function lastInsertId(): ?string
    {
        return null;
    }

    public function isClosed(): bool
    {
        return false;
    }

    public function close(): void
    {
    }

    public function getDriverName(): string
    {
        return $this->driverName;
    }
}
