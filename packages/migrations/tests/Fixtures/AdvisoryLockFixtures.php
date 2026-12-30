<?php

declare(strict_types=1);

namespace Renesans\Migrations\Tests\Fixtures;

use Renesans\Database\ConnectionInterface;
use Renesans\Database\ConnectionOptions;
use Renesans\Database\DriverInterface;
use Renesans\Database\Result;
use Renesans\EventLoop\EventLoop;

final class AdvisoryLockServer
{
    /** @var array<string, int> */
    public array $owners = [];

    /** @var list<array{connection: int, action: string, key: string, result: mixed}> */
    public array $events = [];

    public function acquire(int $connection, string $key): bool
    {
        $owner = $this->owners[$key] ?? null;

        if ($owner !== null && $owner !== $connection) {
            $this->events[] = ['connection' => $connection, 'action' => 'acquire', 'key' => $key, 'result' => false];

            return false;
        }

        $this->owners[$key] = $connection;
        $this->events[] = ['connection' => $connection, 'action' => 'acquire', 'key' => $key, 'result' => true];

        return true;
    }

    public function release(int $connection, string $key): bool
    {
        if (($this->owners[$key] ?? null) !== $connection) {
            $this->events[] = ['connection' => $connection, 'action' => 'release', 'key' => $key, 'result' => false];

            return false;
        }

        unset($this->owners[$key]);
        $this->events[] = ['connection' => $connection, 'action' => 'release', 'key' => $key, 'result' => true];

        return true;
    }

    public function closeConnection(int $connection): void
    {
        foreach ($this->owners as $key => $owner) {
            if ($owner === $connection) {
                unset($this->owners[$key]);
            }
        }
    }
}

final class AdvisoryLockDriver implements DriverInterface
{
    /** @var list<AdvisoryLockConnection> */
    public array $connections = [];

    public int $connectCalls = 0;

    public ?string $failQueryContaining = null;

    public ?\Throwable $failure = null;

    /** @var (\Closure(AdvisoryLockConnection): void)|null */
    public ?\Closure $onConnection = null;

    private int $nextId = 0;

    public function __construct(
        private readonly string $name,
        private readonly AdvisoryLockServer $server,
    ) {
    }

    public function connect(ConnectionOptions $options, ?EventLoop $loop = null): ConnectionInterface
    {
        $this->connectCalls++;
        $connection = new AdvisoryLockConnection(++$this->nextId, $this->name, $this->server, $this);
        $this->connections[] = $connection;

        if ($this->onConnection !== null) {
            ($this->onConnection)($connection);
        }

        return $connection;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function shouldFail(string $sql): ?\Throwable
    {
        if ($this->failQueryContaining !== null && str_contains($sql, $this->failQueryContaining)) {
            return $this->failure ?? new \RuntimeException('Injected query failure');
        }

        return null;
    }
}

final class AdvisoryLockConnection implements ConnectionInterface
{
    /** @var list<string> */
    public array $calls = [];

    /** @var list<array{sql: string, params: array<int|string, mixed>}> */
    public array $queries = [];

    private bool $closed = false;

    private int $transactionDepth = 0;

    public function __construct(
        private readonly int $id,
        private readonly string $driverName,
        private readonly AdvisoryLockServer $server,
        private readonly AdvisoryLockDriver $driver,
    ) {
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function query(string $sql, array $params = []): Result
    {
        $this->calls[] = 'query:' . $sql;
        $this->queries[] = ['sql' => $sql, 'params' => $params];

        if (($failure = $this->driver->shouldFail($sql)) !== null) {
            throw $failure;
        }

        if (str_contains($sql, 'pg_advisory_lock')) {
            $key = 'pg:' . (string) ($params[0] ?? '');
            $acquired = $this->server->acquire($this->id, $key);

            if (!$acquired) {
                throw new \RuntimeException('PostgreSQL advisory lock is held by another connection');
            }

            return new Result([], 1, null);
        }

        if (str_contains($sql, 'pg_advisory_unlock')) {
            $key = 'pg:' . (string) ($params[0] ?? '');
            $released = $this->server->release($this->id, $key);

            return new Result([['result' => $released]], 1, null);
        }

        if (str_contains($sql, 'GET_LOCK')) {
            $key = 'mysql:' . (string) ($params[0] ?? '');
            $acquired = $this->server->acquire($this->id, $key);

            return new Result([['lock_result' => $acquired ? 1 : 0]], 1, null);
        }

        if (str_contains($sql, 'RELEASE_LOCK')) {
            $key = 'mysql:' . (string) ($params[0] ?? '');
            $released = $this->server->release($this->id, $key);

            return new Result([['released' => $released ? 1 : 0]], 1, null);
        }

        return new Result([['connection_id' => $this->id, 'sql' => $sql]], 1, null);
    }

    public function execute(string $sql, array $params = []): Result
    {
        $this->calls[] = 'execute:' . $sql;

        if (($failure = $this->driver->shouldFail($sql)) !== null) {
            throw $failure;
        }

        return new Result([], 1, null);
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
        return null;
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

        $this->closed = true;
        $this->calls[] = 'close';
        $this->server->closeConnection($this->id);
    }

    public function getDriverName(): string
    {
        return $this->driverName;
    }
}
