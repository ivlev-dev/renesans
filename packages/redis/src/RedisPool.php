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

    /** @var array<int, true> */
    private array $live = [];

    /** @var array<int, array{coroutine: Coroutine, timer: Timer}> */
    private array $waiters = [];

    private int $created = 0;

    private int $active = 0;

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
            $this->active++;

            return $connection;
        }

        if ($this->created < $this->poolOptions->maxConnections) {
            $connection = $this->createConnection();
            $this->active++;

            return $connection;
        }

        $connection = $this->waitForConnection();

        if ($this->closed) {
            $this->closeConnection($connection);
            $this->active = max(0, $this->active - 1);

            throw new ConnectionException('Redis connection pool is closed');
        }

        return $connection;
    }

    public function release(RedisConnection $connection): void
    {
        $this->requireCoroutine();
        $id = spl_object_id($connection);

        if (!isset($this->live[$id])) {
            if (!$connection->isClosed()) {
                $connection->close();
            }

            return;
        }

        $this->active = max(0, $this->active - 1);

        if ($this->closed || $connection->isClosed() || $connection->isSubscribed()) {
            $this->closeConnection($connection);

            return;
        }

        if ($this->waiters !== []) {
            $waiterId = array_key_first($this->waiters);
            $waiter = $this->waiters[$waiterId];
            unset($this->waiters[$waiterId]);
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
            'active' => $this->active,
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

        $this->live[spl_object_id($connection)] = true;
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
        } finally {
            $waiter = $this->waiters[$id] ?? null;

            if ($waiter !== null) {
                unset($this->waiters[$id]);
                $waiter['timer']->cancel();
            }
        }

        if (!$connection instanceof RedisConnection) {
            throw new ConnectionException('Invalid Redis connection received from pool');
        }

        return $connection;
    }

    private function closeConnection(RedisConnection $connection): void
    {
        $id = spl_object_id($connection);

        if (isset($this->live[$id])) {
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
