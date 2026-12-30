<?php

declare(strict_types=1);

namespace Renesans\Database;

use Renesans\Coroutine\Coroutine;
use Renesans\Database\Exception\ConnectionException;
use Renesans\Database\Exception\CoroutineRequiredException;
use Renesans\Database\Exception\DatabaseException;
use Renesans\Database\Exception\PoolTimeoutException;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\EventLoop\Timer;

final class ConnectionPool implements ConnectionInterface
{
    private readonly EventLoop $loop;

    private readonly PoolOptions $poolOptions;

    private readonly int $maxConnections;

    /**
     * @var \SplDoublyLinkedList<array{connection: ConnectionInterface, lastUsed: float, createdAt: float}>
     */
    private \SplDoublyLinkedList $idle;

    /**
     * @var array<int, array{connection: ConnectionInterface, depth: int, pins: int}>
     */
    private array $pins = [];

    /**
     * @var array<int, array{coroutine: Coroutine, timer: Timer}>
     */
    private array $waiters = [];

    /**
     * @var array<int, float>
     */
    private array $connectionCreatedAt = [];

    private int $created = 0;

    private int $active = 0;

    private int $nextWaiterId = 0;

    private bool $closed = false;

    private ?ConnectionInterface $lastConnection = null;

    /**
     * Last insert id per coroutine; entries are released automatically with coroutines.
     *
     * @var \WeakMap<Coroutine, ?string>
     */
    private \WeakMap $lastInsertIds;

    public function __construct(
        private readonly DriverInterface $driver,
        private readonly ConnectionOptions $options,
        ?PoolOptions $poolOptions = null,
        ?EventLoop $loop = null,
    ) {
        $this->poolOptions = $poolOptions ?? new PoolOptions();
        $this->maxConnections = $this->resolveMaxConnections();
        $this->loop = $loop ?? (Coroutine::getCurrent()?->getLoop() ?? Loop::get());
        $this->lastInsertIds = new \WeakMap();
        $this->idle = new \SplDoublyLinkedList();
    }

    private function resolveMaxConnections(): int
    {
        $driverName = strtolower(trim($this->driver->getName()));
        $driverName = match ($driverName) {
            'postgres', 'postgresql', 'pgsql' => 'pgsql',
            'mariadb', 'mysql' => 'mysql',
            'sqlite', 'sqlite3' => 'sqlite',
            default => $driverName,
        };

        if ($driverName !== 'sqlite') {
            return $this->poolOptions->maxConnections;
        }

        $path = $this->options->database;
        $optionPath = $this->options->getOption('path');

        if ($path === '' && \is_string($optionPath)) {
            $path = $optionPath;
        }

        if ($path === '' || $path === ':memory:') {
            return 1;
        }

        return $this->poolOptions->maxConnections;
    }

    public function query(string $sql, array $params = []): Result
    {
        return $this->runOperation($sql, $params, false);
    }

    public function execute(string $sql, array $params = []): Result
    {
        return $this->runOperation($sql, $params, true);
    }

    public function transaction(callable $callback): mixed
    {
        $id = $this->requireCoroutine()->getId();
        $this->ensureOpen();
        $this->beginTransaction();

        try {
            $result = $callback($this);
            $this->commit();

            return $result;
        } catch (\Throwable $error) {
            if (isset($this->pins[$id])) {
                try {
                    $this->rollBack();
                } catch (\Throwable) {
                    // Best-effort rollback after failure; preserve and rethrow the original error.
                }
            }

            throw $error;
        }
    }

    public function pin(): void
    {
        $coroutine = $this->requireCoroutine();
        $id = $coroutine->getId();
        $this->ensureOpen();

        if (isset($this->pins[$id])) {
            $this->pins[$id]['pins']++;
            return;
        }

        $connection = $this->acquire();
        $this->pins[$id] = ['connection' => $connection, 'depth' => 0, 'pins' => 1];
        $this->rememberLastConnection($coroutine, $connection);
    }

    public function unpin(): void
    {
        $coroutine = $this->requireCoroutine();
        $id = $coroutine->getId();

        if (!isset($this->pins[$id]) || $this->pins[$id]['pins'] <= 0) {
            return;
        }

        $pin = $this->pins[$id];

        if ($pin['pins'] > 1) {
            $this->pins[$id]['pins'] = $pin['pins'] - 1;
            return;
        }

        if ($pin['depth'] > 0) {
            $this->pins[$id]['pins'] = 0;
            return;
        }

        unset($this->pins[$id]);
        $this->release($pin['connection'], true);
    }

    public function beginTransaction(): void
    {
        $coroutine = $this->requireCoroutine();
        $id = $coroutine->getId();
        $this->ensureOpen();

        if (isset($this->pins[$id])) {
            $connection = $this->pins[$id]['connection'];
            $this->rememberLastConnection($coroutine, $connection);
            $this->lastInsertIds[$coroutine] = null;

            try {
                $connection->beginTransaction();
            } catch (\Throwable $error) {
                $this->handlePinnedFailure($id, $connection, $error);
                throw $error;
            }

            $this->pins[$id]['depth']++;
            return;
        }

        $connection = $this->acquire();
        $this->rememberLastConnection($coroutine, $connection);
        $this->lastInsertIds[$coroutine] = null;

        try {
            $connection->beginTransaction();
        } catch (\Throwable $error) {
            $keep = !($error instanceof ConnectionException || $connection->isClosed());
            $this->release($connection, $keep);
            throw $error;
        }

        $this->pins[$id] = ['connection' => $connection, 'depth' => 1, 'pins' => 0];
    }

    public function commit(): void
    {
        $id = $this->requireCoroutine()->getId();
        $this->ensureOpen();

        if (!isset($this->pins[$id])) {
            throw new DatabaseException('No active transaction');
        }

        $pin = $this->pins[$id];
        $connection = $pin['connection'];

        try {
            $connection->commit();
        } catch (\Throwable $error) {
            $this->finishTransaction($id, $connection, !($error instanceof ConnectionException || $connection->isClosed()));

            throw $error;
        }

        $this->finishTransaction($id, $connection, true);
    }

    public function rollBack(): void
    {
        $id = $this->requireCoroutine()->getId();
        $this->ensureOpen();

        if (!isset($this->pins[$id])) {
            throw new DatabaseException('No active transaction');
        }

        $pin = $this->pins[$id];
        $connection = $pin['connection'];

        try {
            $connection->rollBack();
        } catch (\Throwable $error) {
            $this->finishTransaction($id, $connection, !($error instanceof ConnectionException || $connection->isClosed()));

            throw $error;
        }

        $this->finishTransaction($id, $connection, true);
    }

    private function finishTransaction(int $id, ConnectionInterface $connection, bool $keep): void
    {
        $pin = $this->pins[$id] ?? null;

        if ($pin === null) {
            return;
        }

        if ($pin['depth'] > 1) {
            $this->pins[$id]['depth'] = $pin['depth'] - 1;
            return;
        }

        if ($pin['pins'] > 0) {
            $this->pins[$id]['depth'] = 0;

            if (!$keep || $connection->isClosed()) {
                unset($this->pins[$id]);
                $this->active = max(0, $this->active - 1);
                $this->closeConnection($connection);
            }

            return;
        }

        unset($this->pins[$id]);
        $this->release($connection, $keep);
    }

    public function inTransaction(): bool
    {
        $id = Coroutine::getCurrentId();

        if ($id === null) {
            return false;
        }

        return isset($this->pins[$id]) && $this->pins[$id]['depth'] > 0;
    }

    public function lastInsertId(): ?string
    {
        $coroutine = Coroutine::getCurrent();

        if ($coroutine !== null) {
            return $this->lastInsertIds[$coroutine] ?? null;
        }

        return $this->lastConnection?->lastInsertId();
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
        $this->lastConnection = null;
        $this->lastInsertIds = new \WeakMap();
        $idle = $this->idle;
        $this->idle = new \SplDoublyLinkedList();

        foreach ($idle as $entry) {
            $this->closeConnection($entry['connection']);
        }

        $pins = $this->pins;
        $this->pins = [];
        $this->active = max(0, $this->active - \count($pins));

        foreach ($pins as $pin) {
            $this->closeConnection($pin['connection']);
        }

        $waiters = $this->waiters;
        $this->waiters = [];

        foreach ($waiters as $waiter) {
            $waiter['timer']->cancel();
            $waiter['coroutine']->resumeWithError(new ConnectionException('Connection pool is closed'));
        }
    }

    public function getDriverName(): string
    {
        $name = $this->driver->getName();

        return $name !== '' ? $name : 'pool';
    }

    /**
     * @return array{created: int, idle: int, active: int, waiting: int, closed: bool}
     */
    public function stats(): array
    {
        return [
            'created' => $this->created,
            'idle' => $this->idle->count(),
            'active' => $this->active,
            'waiting' => count($this->waiters),
            'closed' => $this->closed,
        ];
    }

    /**
     * @param array<int|string, mixed> $params
     */
    private function runOperation(string $sql, array $params, bool $execute): Result
    {
        $coroutine = $this->requireCoroutine();
        $id = $coroutine->getId();
        $this->ensureOpen();

        if (isset($this->pins[$id])) {
            $connection = $this->pins[$id]['connection'];
            $this->rememberLastConnection($coroutine, $connection);

            try {
                $result = $execute ? $connection->execute($sql, $params) : $connection->query($sql, $params);
            } catch (\Throwable $error) {
                $this->lastInsertIds[$coroutine] = null;
                $this->handlePinnedFailure($id, $connection, $error);
                throw $error;
            }

            $this->lastInsertIds[$coroutine] = $result->lastInsertId();

            return $result;
        }

        try {
            $connection = $this->acquire();
        } catch (\Throwable $error) {
            $this->lastInsertIds[$coroutine] = null;
            throw $error;
        }

        $this->rememberLastConnection($coroutine, $connection);

        try {
            $result = $execute ? $connection->execute($sql, $params) : $connection->query($sql, $params);
        } catch (\Throwable $error) {
            $this->lastInsertIds[$coroutine] = null;
            $keep = !($error instanceof ConnectionException || $connection->isClosed());
            $this->release($connection, $keep);
            throw $error;
        }

        $this->lastInsertIds[$coroutine] = $result->lastInsertId();
        $this->release($connection, true);

        return $result;
    }

    private function acquire(): ConnectionInterface
    {
        $connection = $this->takeIdle();

        if ($connection !== null) {
            $this->active++;
            return $connection;
        }

        if ($this->created < $this->maxConnections) {
            $connection = $this->createConnection();
            $this->active++;
            return $connection;
        }

        $coroutine = Coroutine::getCurrent();

        if ($coroutine === null) {
            throw new CoroutineRequiredException('Database pool operations must be called inside a coroutine');
        }

        $connection = $this->waitForConnection($coroutine);

        if ($this->closed) {
            $this->active = max(0, $this->active - 1);
            $this->closeConnection($connection);
            throw new ConnectionException('Connection pool is closed');
        }

        return $connection;
    }

    private function takeIdle(): ?ConnectionInterface
    {
        if ($this->idle->isEmpty()) {
            return null;
        }

        $now = self::now();

        while (!$this->idle->isEmpty()) {
            $entry = $this->idle->pop();
            $connection = $entry['connection'];

            if ($connection->isClosed() || $this->isExpired($entry, $now)) {
                $this->closeConnection($connection);
                continue;
            }

            return $connection;
        }

        return null;
    }

    /**
     * @param array{connection: ConnectionInterface, lastUsed: float, createdAt: float} $entry
     */
    private function isExpired(array $entry, float $now): bool
    {
        $idleTimeout = $this->poolOptions->idleTimeout;

        if ($idleTimeout > 0.0 && ($now - $entry['lastUsed']) > $idleTimeout) {
            return true;
        }

        $maxLifetime = $this->poolOptions->maxLifetime;

        if ($maxLifetime > 0.0 && ($now - $entry['createdAt']) > $maxLifetime) {
            return true;
        }

        return false;
    }

    private function createConnection(): ConnectionInterface
    {
        try {
            $connection = $this->driver->connect($this->options, $this->loop);
        } catch (\Throwable $error) {
            if ($error instanceof ConnectionException) {
                throw $error;
            }

            throw new ConnectionException('Failed to connect to database: ' . $error->getMessage(), 0, $error);
        }

        $this->connectionCreatedAt[spl_object_id($connection)] = self::now();
        $this->created++;

        return $connection;
    }

    private function waitForConnection(Coroutine $coroutine): ConnectionInterface
    {
        $id = ++$this->nextWaiterId;
        $timer = $this->loop->delay(
            $this->poolOptions->acquireTimeout,
            function () use ($id): void {
                $waiter = $this->waiters[$id] ?? null;

                if ($waiter === null) {
                    return;
                }

                unset($this->waiters[$id]);
                $waiter['coroutine']->resumeWithError(
                    new PoolTimeoutException('Timed out waiting for a free database connection'),
                );
            },
        );

        $this->waiters[$id] = ['coroutine' => $coroutine, 'timer' => $timer];

        $onCancel = function () use ($id): void {
            $waiter = $this->waiters[$id] ?? null;

            if ($waiter === null) {
                return;
            }

            unset($this->waiters[$id]);
            $waiter['timer']->cancel();
        };

        try {
            $connection = Coroutine::suspend($onCancel);
        } finally {
            $waiter = $this->waiters[$id] ?? null;

            if ($waiter !== null) {
                unset($this->waiters[$id]);
                $waiter['timer']->cancel();
            }
        }

        if (!$connection instanceof ConnectionInterface) {
            throw new ConnectionException('Invalid connection received from pool');
        }

        return $connection;
    }

    private function release(ConnectionInterface $connection, bool $keep): void
    {
        $this->active = max(0, $this->active - 1);

        if ($this->closed || !$keep || $connection->isClosed()) {
            $this->closeConnection($connection);
            return;
        }

        if ($this->waiters !== []) {
            $id = array_key_first($this->waiters);
            $waiter = $this->waiters[$id];
            unset($this->waiters[$id]);
            $waiter['timer']->cancel();
            $this->active++;
            $waiter['coroutine']->resume($connection);

            return;
        }

        if ($this->poolOptions->maxIdle <= 0) {
            $this->closeConnection($connection);
            return;
        }

        if ($this->idle->count() >= $this->poolOptions->maxIdle) {
            $evicted = $this->idle->shift();
            $this->closeConnection($evicted['connection']);
        }

        $now = self::now();
        $createdAt = $this->connectionCreatedAt[spl_object_id($connection)] ?? $now;
        $this->idle->push([
            'connection' => $connection,
            'lastUsed' => $now,
            'createdAt' => $createdAt,
        ]);
    }

    private function closeConnection(ConnectionInterface $connection): void
    {
        $id = spl_object_id($connection);

        if (isset($this->connectionCreatedAt[$id])) {
            unset($this->connectionCreatedAt[$id]);
            $this->created = max(0, $this->created - 1);
        }

        try {
            if (!$connection->isClosed()) {
                $connection->close();
            }
        } catch (\Throwable) {
            // Best-effort connection close during pool shutdown.
        }
    }

    private function handlePinnedFailure(int $id, ConnectionInterface $connection, \Throwable $error): void
    {
        if (!$error instanceof ConnectionException && !$connection->isClosed()) {
            return;
        }

        if (isset($this->pins[$id]) && $this->pins[$id]['connection'] === $connection) {
            unset($this->pins[$id]);
            $this->active = max(0, $this->active - 1);
        }

        $this->closeConnection($connection);
    }

    private function rememberLastConnection(Coroutine $coroutine, ConnectionInterface $connection): void
    {
        $this->lastConnection = $connection;
    }

    private function requireCoroutine(): Coroutine
    {
        $coroutine = Coroutine::getCurrent();

        if ($coroutine === null) {
            throw new CoroutineRequiredException('Database pool operations must be called inside a coroutine');
        }

        return $coroutine;
    }

    private function ensureOpen(): void
    {
        if ($this->closed) {
            throw new ConnectionException('Connection pool is closed');
        }
    }

    private static function now(): float
    {
        return hrtime(true) / 1_000_000_000;
    }
}
