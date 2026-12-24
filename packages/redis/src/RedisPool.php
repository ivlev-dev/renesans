<?php

declare(strict_types=1);

namespace Renesans\Redis;

use Renesans\Coroutine\Coroutine;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\EventLoop\Timer;
use Renesans\Redis\Exception\ConnectionException;
use Renesans\Redis\Exception\CoroutineRequiredException;
use Renesans\Redis\Exception\PoolTimeoutException;

final class RedisPool
{
    private readonly EventLoop $loop;

    private readonly RedisPoolOptions $poolOptions;

    /** @var \SplDoublyLinkedList<array{connection: RedisConnection, lastUsed: float}> */
    private \SplDoublyLinkedList $idle;

    /** @var array<int, RedisConnection> */
    private array $live = [];

    /** @var array<int, true> */
    private array $issued = [];

    /** @var array<int, true> */
    private array $idleIds = [];

    /** @var array<int, array{coroutine: Coroutine, timer: Timer}> */
    private array $waiters = [];

    /** @var array<int, RedisConnection> */
    private array $handoffs = [];

    private int $created = 0;

    private int $nextWaiterId = 0;

    private bool $closed = false;

    public function __construct(
        private readonly RedisOptions $options,
        ?RedisPoolOptions $poolOptions = null,
        ?EventLoop $loop = null,
    ) {
        $this->poolOptions = $poolOptions ?? new RedisPoolOptions();
        $this->loop = $loop ?? (Coroutine::getCurrent()?->getLoop() ?? Loop::get());
        $this->idle = new \SplDoublyLinkedList();
    }

    public function acquire(): RedisConnection
    {
        $this->requireCoroutine();
        $this->ensureOpen();
        $connection = $this->takeIdle();

        if ($connection !== null) {
            $this->issued[spl_object_id($connection)] = true;

            return $connection;
        }

        if ($this->created < $this->poolOptions->maxConnections) {
            $connection = $this->createConnection();
            $this->issued[spl_object_id($connection)] = true;

            return $connection;
        }

        $connection = $this->waitForConnection();

        if ($this->closed) {
            $this->closeConnection($connection);

            throw new ConnectionException('Redis connection pool is closed');
        }

        return $connection;
    }

    public function release(RedisConnection $connection): void
    {
        $this->requireCoroutine();
        $id = spl_object_id($connection);

        if (!isset($this->live[$id]) || $this->live[$id] !== $connection) {
            return;
        }

        if (!isset($this->issued[$id])) {
            return;
        }

        unset($this->issued[$id]);
        $this->returnConnection($connection);
    }

    private function returnConnection(RedisConnection $connection): void
    {
        if ($this->closed || $connection->isClosed() || $connection->isSubscribed()) {
            $this->closeConnection($connection);

            return;
        }

        if ($this->waiters !== []) {
            $waiterId = array_key_first($this->waiters);
            $waiter = $this->waiters[$waiterId];
            unset($this->waiters[$waiterId]);
            $waiter['timer']->cancel();
            $this->handoffs[$waiterId] = $connection;
            $waiter['coroutine']->resume($connection);

            return;
        }

        if ($this->poolOptions->maxIdle <= 0) {
            $this->closeConnection($connection);

            return;
        }

        $id = spl_object_id($connection);

        if (isset($this->idleIds[$id])) {
            return;
        }

        if ($this->idle->count() >= $this->poolOptions->maxIdle) {
            $evicted = $this->idle->shift();
            $this->closeConnection($evicted['connection']);
        }

        $this->idleIds[$id] = true;
        $this->idle->push([
            'connection' => $connection,
            'lastUsed' => self::now(),
        ]);
    }

    public function withConnection(callable $callback): mixed
    {
        $this->requireCoroutine();
        $connection = $this->acquire();

        try {
            $result = $callback($connection);
        } catch (\Throwable $error) {
            if ($error instanceof ConnectionException || $connection->isClosed() || $connection->isSubscribed()) {
                $connection->close();
            }

            $this->release($connection);

            throw $error;
        }

        $this->release($connection);

        return $result;
    }

    /**
     * @return array{created: int, idle: int, active: int, waiting: int, closed: bool}
     */
    public function stats(): array
    {
        return [
            'created' => $this->created,
            'idle' => $this->idle->count(),
            'active' => count($this->issued) + count($this->handoffs),
            'waiting' => count($this->waiters),
            'closed' => $this->closed,
        ];
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;
        $idle = $this->idle;
        $this->idle = new \SplDoublyLinkedList();
        $this->idleIds = [];

        foreach ($idle as $entry) {
            $this->closeConnection($entry['connection']);
        }

        $waiters = $this->waiters;
        $this->waiters = [];

        foreach ($waiters as $waiter) {
            $waiter['timer']->cancel();
            $waiter['coroutine']->resumeWithError(new ConnectionException('Redis connection pool is closed'));
        }
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    public function getOptions(): RedisOptions
    {
        return $this->options;
    }

    private function takeIdle(): ?RedisConnection
    {
        if ($this->idle->isEmpty()) {
            return null;
        }

        $now = self::now();
        $idleTimeout = $this->poolOptions->idleTimeout;

        while (!$this->idle->isEmpty()) {
            $entry = $this->idle->pop();
            $connection = $entry['connection'];
            $id = spl_object_id($connection);
            unset($this->idleIds[$id]);

            if (!isset($this->live[$id]) || $this->live[$id] !== $connection) {
                $this->closeConnection($connection);
                continue;
            }

            if ($connection->isClosed() || $connection->isSubscribed()) {
                $this->closeConnection($connection);
                continue;
            }

            if ($idleTimeout > 0.0 && ($now - $entry['lastUsed']) > $idleTimeout) {
                $this->closeConnection($connection);
                continue;
            }

            return $connection;
        }

        return null;
    }

    private function createConnection(): RedisConnection
    {
        try {
            $connection = RedisConnection::connect($this->options, $this->loop);
        } catch (\Throwable $error) {
            if ($error instanceof ConnectionException) {
                throw $error;
            }

            throw new ConnectionException('Failed to connect to Redis: ' . $error->getMessage(), 0, $error);
        }

        $this->live[spl_object_id($connection)] = $connection;
        $this->created++;

        return $connection;
    }

    private function waitForConnection(): RedisConnection
    {
        $coroutine = Coroutine::requireCurrent();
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
                    new PoolTimeoutException('Timed out waiting for a free Redis connection'),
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
        } catch (\Throwable $error) {
            $handed = $this->handoffs[$id] ?? null;
            unset($this->handoffs[$id]);

            if ($handed instanceof RedisConnection) {
                $this->returnConnection($handed);
            }

            throw $error;
        } finally {
            $waiter = $this->waiters[$id] ?? null;

            if ($waiter !== null) {
                unset($this->waiters[$id]);
                $waiter['timer']->cancel();
            }
        }

        unset($this->handoffs[$id]);

        if (!$connection instanceof RedisConnection) {
            throw new ConnectionException('Invalid Redis connection received from pool');
        }

        $this->issued[spl_object_id($connection)] = true;

        return $connection;
    }

    private function closeConnection(RedisConnection $connection): void
    {
        $id = spl_object_id($connection);
        unset($this->issued[$id], $this->idleIds[$id]);

        foreach ($this->handoffs as $waiterId => $handed) {
            if ($handed === $connection) {
                unset($this->handoffs[$waiterId]);
            }
        }

        if (isset($this->live[$id]) && $this->live[$id] === $connection) {
            unset($this->live[$id]);
            $this->created = max(0, $this->created - 1);
        }

        try {
            if (!$connection->isClosed()) {
                $connection->close();
            }
        } catch (\Throwable) {
            // Best-effort connection close during pool cleanup.
        }
    }

    private function requireCoroutine(): void
    {
        if (Coroutine::getCurrent() === null) {
            throw new CoroutineRequiredException('Redis pool operations must be called inside a coroutine');
        }
    }

    private function ensureOpen(): void
    {
        if ($this->closed) {
            throw new ConnectionException('Redis connection pool is closed');
        }
    }

    private static function now(): float
    {
        return hrtime(true) / 1_000_000_000;
    }
}
