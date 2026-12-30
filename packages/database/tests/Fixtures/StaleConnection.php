<?php

declare(strict_types=1);

namespace Renesans\Database\Tests\Fixtures;

use Renesans\Database\ConnectionInterface;
use Renesans\Database\Result;

final class StaleConnection implements ConnectionInterface
{
    private ?string $lastInsertId;

    public function __construct(private readonly string $driverName = 'fake', ?string $lastInsertId = 'stale')
    {
        $this->lastInsertId = $lastInsertId;
    }

    public function query(string $sql, array $params = []): Result
    {
        return new Result([['v' => 1]], 0, null);
    }

    public function execute(string $sql, array $params = []): Result
    {
        if (str_starts_with(strtolower(ltrim($sql)), 'insert')) {
            $this->lastInsertId = 'insert-1';

            return new Result([], 1, $this->lastInsertId);
        }

        return new Result([], 1, null);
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
        return $this->lastInsertId;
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
