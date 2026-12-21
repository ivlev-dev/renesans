<?php

declare(strict_types=1);

namespace Renesans\Features\Tests\Support;

use Renesans\Database\ConnectionInterface;
use Renesans\Database\Result;

final class RecordingConnection implements ConnectionInterface
{
    /**
     * @var list<array{sql: string, params: array<int|string, mixed>}>
     */
    public array $queries = [];

    /**
     * @var list<array{sql: string, params: array<int|string, mixed>}>
     */
    public array $executions = [];

    /**
     * @var list<Result>
     */
    private array $queryResults = [];

    /**
     * @var list<Result>
     */
    private array $executeResults = [];

    private bool $closed = false;

    public function __construct(private readonly string $driverName = 'sqlite')
    {
    }

    public function queueQuery(Result ...$results): void
    {
        foreach ($results as $result) {
            $this->queryResults[] = $result;
        }
    }

    public function queueExecute(Result ...$results): void
    {
        foreach ($results as $result) {
            $this->executeResults[] = $result;
        }
    }

    public function query(string $sql, array $params = []): Result
    {
        $this->queries[] = ['sql' => $sql, 'params' => $params];

        return array_shift($this->queryResults) ?? new Result();
    }

    public function execute(string $sql, array $params = []): Result
    {
        $this->executions[] = ['sql' => $sql, 'params' => $params];

        return array_shift($this->executeResults) ?? new Result([], 1);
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
        return $this->driverName;
    }
}
