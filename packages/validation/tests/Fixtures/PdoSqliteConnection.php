<?php

declare(strict_types=1);

namespace Renesans\Validation\Tests\Fixtures;

use PDO;
use PDOStatement;
use Renesans\Database\ConnectionInterface;
use Renesans\Database\Result;
use RuntimeException;

/**
 * Minimal PDO SQLite adapter used only by validation integration tests.
 */
final class PdoSqliteConnection implements ConnectionInterface
{
    private bool $inTransaction = false;

    private bool $closed = false;

    public function __construct(private readonly PDO $pdo)
    {
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    public function query(string $sql, array $params = []): Result
    {
        $statement = $this->run($sql, $params);
        /** @var list<array<string, mixed>> $rows */
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);

        return new Result($rows);
    }

    public function execute(string $sql, array $params = []): Result
    {
        $statement = $this->run($sql, $params);

        return new Result([], $statement->rowCount());
    }

    public function transaction(callable $callback): mixed
    {
        $this->beginTransaction();

        try {
            $result = $callback($this);
            $this->commit();

            return $result;
        } catch (\Throwable $error) {
            if ($this->inTransaction) {
                $this->rollBack();
            }

            throw $error;
        }
    }

    public function beginTransaction(): void
    {
        $this->pdo->beginTransaction();
        $this->inTransaction = true;
    }

    public function commit(): void
    {
        $this->pdo->commit();
        $this->inTransaction = false;
    }

    public function rollBack(): void
    {
        $this->pdo->rollBack();
        $this->inTransaction = false;
    }

    public function inTransaction(): bool
    {
        return $this->inTransaction;
    }

    public function lastInsertId(): ?string
    {
        $id = $this->pdo->lastInsertId();

        return $id === false ? null : $id;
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
        return 'sqlite';
    }

    /**
     * @param array<int|string, mixed> $params
     */
    private function run(string $sql, array $params): PDOStatement
    {
        $statement = $this->pdo->prepare($sql);

        if (!$statement instanceof PDOStatement) {
            throw new RuntimeException('Unable to prepare SQLite statement');
        }

        foreach (array_values($params) as $index => $value) {
            $type = match (true) {
                $value === null => PDO::PARAM_NULL,
                is_bool($value) => PDO::PARAM_BOOL,
                is_int($value) => PDO::PARAM_INT,
                default => PDO::PARAM_STR,
            };
            $statement->bindValue($index + 1, $value, $type);
        }

        $statement->execute();

        return $statement;
    }
}
