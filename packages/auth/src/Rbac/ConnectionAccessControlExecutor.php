<?php

declare(strict_types=1);

namespace Renesans\Auth\Rbac;

use Closure;
use InvalidArgumentException;
use ReflectionMethod;

/**
 * Adapter that exposes a Renesans\Database\ConnectionInterface compatible
 * connection through the minimal RbacSqlExecutorInterface contract.
 *
 * The connection is duck-typed on purpose: renesans/auth does not declare
 * renesans/database as a required dependency. The expected object provides
 * query(), execute(), transaction() and getDriverName() methods.
 */
final class ConnectionAccessControlExecutor implements RbacSqlExecutorInterface
{
    /**
     * @var Closure(string, array<int|string, mixed>): mixed
     */
    private readonly Closure $query;

    /**
     * @var Closure(string, array<int|string, mixed>): mixed
     */
    private readonly Closure $execute;

    /**
     * @var Closure(callable): mixed
     */
    private readonly Closure $transaction;

    /**
     * @var Closure(): mixed
     */
    private readonly Closure $driver;

    public function __construct(object $connection)
    {
        $this->query = self::methodClosure($connection, 'query');
        $this->execute = self::methodClosure($connection, 'execute');
        $this->transaction = self::methodClosure($connection, 'transaction');
        $this->driver = self::methodClosure($connection, 'getDriverName');
    }

    public function select(string $sql, array $params = []): array
    {
        $result = ($this->query)($sql, $params);

        if (!is_object($result)) {
            throw new InvalidArgumentException('Database query() must return a result object.');
        }

        $rowsCallable = self::methodClosure($result, 'rows');
        $rows = $rowsCallable();

        if (!is_array($rows)) {
            throw new InvalidArgumentException('Database result rows() must return an array.');
        }

        $normalized = [];

        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new InvalidArgumentException('Database result rows must contain only arrays.');
            }

            $entry = [];

            foreach ($row as $key => $value) {
                if (!is_string($key)) {
                    throw new InvalidArgumentException('Database result row keys must be strings.');
                }

                $entry[$key] = $value;
            }

            $normalized[] = $entry;
        }

        return $normalized;
    }

    public function execute(string $sql, array $params = []): int
    {
        $result = ($this->execute)($sql, $params);

        if (!is_object($result)) {
            throw new InvalidArgumentException('Database execute() must return a result object.');
        }

        $affectedCallable = self::methodClosure($result, 'affectedRows');
        $affected = $affectedCallable();

        if (!is_int($affected)) {
            throw new InvalidArgumentException('Database result affectedRows() must return an integer.');
        }

        return $affected;
    }

    public function transaction(callable $callback): mixed
    {
        return ($this->transaction)(static fn (mixed ...$ignored): mixed => $callback());
    }

    public function driverName(): string
    {
        $name = ($this->driver)();

        if (!is_string($name)) {
            throw new InvalidArgumentException('Database getDriverName() must return a string.');
        }

        return $name;
    }

    /**
     * @return Closure(mixed...): mixed
     */
    private static function methodClosure(object $object, string $method): Closure
    {
        if (!method_exists($object, $method)) {
            throw new InvalidArgumentException(sprintf(
                'Database connection object must provide a %s() method.',
                $method,
            ));
        }

        $reflection = new ReflectionMethod($object, $method);
        return $reflection->getClosure($object);
    }
}
