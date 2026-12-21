<?php

declare(strict_types=1);

namespace Skeleton\Tests\Support;

use Renesans\Database\ConnectionInterface;
use Renesans\Database\Result;

final class RecordingConnection implements ConnectionInterface
{
    /**
     * @var list<string>
     */
    private array $statements = [];

    private bool $closed = false;

    private bool $inTransaction = false;

    public function __construct(
        private readonly string $driver,
    ) {
    }

    public function query(string $sql, array $params = []): Result
    {
        $this->statements[] = $sql;

        return new Result();
    }

    public function execute(string $sql, array $params = []): Result
    {
        $this->statements[] = $sql;

        return new Result();
    }

    public function transaction(callable $callback): mixed
    {
        $this->beginTransaction();

        try {
            $result = $callback($this);
            $this->commit();

            return $result;
        } catch (\Throwable $error) {
            $this->rollBack();

            throw $error;
        }
    }

    public function beginTransaction(): void
    {
        $this->inTransaction = true;
    }

    public function commit(): void
    {
        $this->inTransaction = false;
    }

    public function rollBack(): void
    {
        $this->inTransaction = false;
    }

    public function inTransaction(): bool
    {
        return $this->inTransaction;
    }

    public function lastInsertId(): ?string
    {
        return null;
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    public function close(): void
    {
        $this->closed = true;
    }

    public function getDriverName(): string
    {
        return $this->driver;
    }

    /**
     * @return list<string>
     */
    public function statements(): array
    {
        return $this->statements;
    }
}
