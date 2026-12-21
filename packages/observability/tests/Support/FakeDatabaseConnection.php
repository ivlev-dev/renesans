<?php

declare(strict_types=1);

namespace Renesans\Observability\Tests\Support;

use Renesans\Database\ConnectionInterface;
use Renesans\Database\Result;
use Throwable;

final class FakeDatabaseConnection implements ConnectionInterface
{
    /**
     * @var list<string>
     */
    public array $calls = [];

    /**
     * @var list<array{sql: string, params: array<int|string, mixed>}>
     */
    public array $queries = [];

    /**
     * @var list<array{sql: string, params: array<int|string, mixed>}>
     */
    public array $executes = [];

    public ?Throwable $failQueryWith = null;

    public ?Throwable $failExecuteWith = null;

    public ?Throwable $failBeginWith = null;

    public ?Throwable $failCommitWith = null;

    public ?Throwable $failRollBackWith = null;

    public ?Throwable $failTransactionWith = null;

    private bool $closed = false;

    private int $transactionDepth = 0;

    public function __construct(
        private readonly string $driverName = 'pgsql',
        private ?string $lastInsertIdValue = '42',
    ) {
    }

    public function query(string $sql, array $params = []): Result
    {
        $this->calls[] = 'query:' . $sql;
        $this->queries[] = ['sql' => $sql, 'params' => $params];

        if ($this->failQueryWith !== null) {
            throw $this->failQueryWith;
        }

        return new Result([['id' => 1, 'sql' => $sql]], 1);
    }

    public function execute(string $sql, array $params = []): Result
    {
        $this->calls[] = 'execute:' . $sql;
        $this->executes[] = ['sql' => $sql, 'params' => $params];

        if ($this->failExecuteWith !== null) {
            throw $this->failExecuteWith;
        }

        return new Result([], 2, $this->lastInsertIdValue);
    }

    public function transaction(callable $callback): mixed
    {
        $this->calls[] = 'transaction';

        if ($this->failTransactionWith !== null) {
            throw $this->failTransactionWith;
        }

        $this->beginTransaction();

        try {
            $result = $callback($this);
            $this->commit();

            return $result;
        } catch (Throwable $error) {
            $this->rollBack();

            throw $error;
        }
    }

    public function beginTransaction(): void
    {
        $this->calls[] = 'begin';

        if ($this->failBeginWith !== null) {
            throw $this->failBeginWith;
        }

        $this->transactionDepth++;
    }

    public function commit(): void
    {
        $this->calls[] = 'commit';

        if ($this->failCommitWith !== null) {
            throw $this->failCommitWith;
        }

        $this->transactionDepth = max(0, $this->transactionDepth - 1);
    }

    public function rollBack(): void
    {
        $this->calls[] = 'rollback';

        if ($this->failRollBackWith !== null) {
            throw $this->failRollBackWith;
        }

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
        $this->closed = true;
    }

    public function getDriverName(): string
    {
        return $this->driverName;
    }
}
