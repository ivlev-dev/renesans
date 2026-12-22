<?php

declare(strict_types=1);

namespace Renesans\Orm\Tests\Fixtures;

use Renesans\Database\ConnectionInterface;
use Renesans\Database\Result;

final class CountingConnection implements ConnectionInterface
{
    public int $queryCount = 0;

    public int $executeCount = 0;

    /** @var list<string> */
    public array $statements = [];

    public function __construct(
        private readonly ConnectionInterface $inner,
    ) {
    }

    public function reset(): void
    {
        $this->queryCount = 0;
        $this->executeCount = 0;
        $this->statements = [];
    }

    public function query(string $sql, array $params = []): Result
    {
        $this->queryCount++;
        $this->statements[] = $sql;

        return $this->inner->query($sql, $params);
    }

    public function execute(string $sql, array $params = []): Result
    {
        $this->executeCount++;
        $this->statements[] = $sql;

        return $this->inner->execute($sql, $params);
    }

    public function transaction(callable $callback): mixed
    {
        return $this->inner->transaction(fn (): mixed => $callback($this));
    }

    public function beginTransaction(): void
    {
        $this->inner->beginTransaction();
    }

    public function commit(): void
    {
        $this->inner->commit();
    }

    public function rollBack(): void
    {
        $this->inner->rollBack();
    }

    public function inTransaction(): bool
    {
        return $this->inner->inTransaction();
    }

    public function lastInsertId(): ?string
    {
        return $this->inner->lastInsertId();
    }

    public function isClosed(): bool
    {
        return $this->inner->isClosed();
    }

    public function close(): void
    {
        $this->inner->close();
    }

    public function getDriverName(): string
    {
        return $this->inner->getDriverName();
    }

    public function inner(): ConnectionInterface
    {
        return $this->inner;
    }
}
