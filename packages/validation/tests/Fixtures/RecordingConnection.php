<?php

declare(strict_types=1);

namespace Renesans\Validation\Tests\Fixtures;

use Renesans\Database\ConnectionInterface;
use Renesans\Database\Result;
use Throwable;

final class RecordingConnection implements ConnectionInterface
{
    /** @var list<array{sql: string, params: array<int|string, mixed>}> */
    public array $queries = [];

    private bool $closed = false;

    /**
     * @param list<array<string, mixed>> $rows
     */
    public function __construct(
        private readonly array $rows = [],
        private readonly string $driver = 'sqlite',
        private readonly ?Throwable $error = null,
    ) {
    }

    public function query(string $sql, array $params = []): Result
    {
        $this->queries[] = ['sql' => $sql, 'params' => $params];

        if ($this->error !== null) {
            throw $this->error;
        }

        return new Result($this->rows);
    }

    public function execute(string $sql, array $params = []): Result
    {
        $this->queries[] = ['sql' => $sql, 'params' => $params];

        if ($this->error !== null) {
            throw $this->error;
        }

        return new Result($this->rows, 1);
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
}
