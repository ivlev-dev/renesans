<?php

declare(strict_types=1);

namespace Renesans\Database\Tests\Fixtures;

use Renesans\Database\ConnectionInterface;
use Renesans\Database\Result;

final class FakeConnection implements ConnectionInterface
{
    /** @var list<string> */
    public array $calls = [];

    /** @var list<array{sql: string, params: array<int|string, mixed>}> */
    public array $queries = [];

    /** @var list<array{sql: string, params: array<int|string, mixed>}> */
    public array $executes = [];

    public ?\Throwable $failQueryWith = null;

    public ?\Throwable $failExecuteWith = null;

    /** @var (\Closure(FakeConnection, string, array<int|string, mixed>): void)|null */
    public ?\Closure $onQuery = null;

    /** @var (\Closure(FakeConnection, string, array<int|string, mixed>): void)|null */
    public ?\Closure $onExecute = null;

    private bool $closed = false;

    private int $transactionDepth = 0;

    private ?string $lastInsertIdValue;

    public function __construct(
        private readonly int $id,
        private readonly string $driverName = 'fake',
    ) {
        $this->lastInsertIdValue = 'id-' . $id;
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function setLastInsertId(?string $value): void
    {
        $this->lastInsertIdValue = $value;
    }

    public function query(string $sql, array $params = []): Result
    {
        $this->calls[] = 'query:' . $sql;
        $this->queries[] = ['sql' => $sql, 'params' => $params];

        if ($this->failQueryWith !== null) {
            throw $this->failQueryWith;
        }

        if ($this->onQuery !== null) {
            ($this->onQuery)($this, $sql, $params);
        }

        return new Result(
            [['connection' => $this->id, 'sql' => $sql]],
            1,
            $this->lastInsertIdValue,
        );
    }

    public function execute(string $sql, array $params = []): Result
    {
        $this->calls[] = 'execute:' . $sql;
        $this->executes[] = ['sql' => $sql, 'params' => $params];

        if ($this->failExecuteWith !== null) {
            throw $this->failExecuteWith;
        }

        if ($this->onExecute !== null) {
            ($this->onExecute)($this, $sql, $params);
        }

        return new Result([], 1, $this->lastInsertIdValue);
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
        $this->calls[] = 'begin';
        $this->transactionDepth++;
    }

    public function commit(): void
    {
        $this->calls[] = 'commit';
        $this->transactionDepth = max(0, $this->transactionDepth - 1);
    }

    public function rollBack(): void
    {
        $this->calls[] = 'rollback';
        $this->transactionDepth = max(0, $this->transactionDepth - 1);
    }

    public function inTransaction(): bool
    {
        return $this->transactionDepth > 0;
    }

    public function lastInsertId(): ?string
    {
        return $this->lastInsertIdValue;
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }

        $this->calls[] = 'close';
        $this->closed = true;
    }

    public function getDriverName(): string
    {
        return $this->driverName;
    }
}
