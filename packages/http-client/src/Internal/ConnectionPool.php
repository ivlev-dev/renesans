<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Internal;

use Renesans\Coroutine\Coroutine;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\EventLoop\Timer;
use Renesans\Http\Client\HttpClientOptions;

final class ConnectionPool
{
    /** @var array<string, list<Connection>> */
    private array $idle = [];

    /** @var array<int, Connection> */
    private array $all = [];

    /** @var array<int, array{originKey: string, slot: bool}> */
    private array $meta = [];

    /** @var array<string, int> */
    private array $originConnections = [];

    private int $totalConnections = 0;

    private int $nextWaiterId = 0;

    /** @var array<int, array{coroutine: Coroutine, timer: ?Timer, origin: Origin}> */
    private array $waiters = [];

    private ?Timer $sweepTimer = null;

    private readonly EventLoop $loop;

    public function __construct(
        private readonly HttpClientOptions $options,
        ?EventLoop $loop = null,
    ) {
        $this->loop = $loop ?? Loop::get();
    }

    public function track(Connection $connection): void
    {
        $id = spl_object_id($connection);
        $this->all[$id] = $connection;
        $this->meta[$id] = ['originKey' => '', 'slot' => false];
    }

    public function tryReserve(Origin $origin): bool
    {
        if (!$this->hasCapacity($origin)) {
            $perOrigin = $this->options->maxConnectionsPerOrigin;
            $key = $origin->getKey();

            if ($perOrigin > 0 && ($this->originConnections[$key] ?? 0) >= $perOrigin) {
                return false;
            }

            $total = $this->options->maxConnectionsTotal;

            if ($total > 0) {
                while ($this->totalConnections >= $total) {
                    if (!$this->evictIdleConnection()) {
                        return false;
                    }
                }
            }
        }

        $this->totalConnections++;
        $key = $origin->getKey();
        $this->originConnections[$key] = ($this->originConnections[$key] ?? 0) + 1;

        return true;
    }

    private function evictIdleConnection(): bool
    {
        $oldestKey = null;
        $oldestConnection = null;
        $oldestAt = null;

        foreach ($this->idle as $key => $list) {
            foreach ($list as $connection) {
                $at = $connection->getLastUsedAt();

                if ($oldestAt === null || $at < $oldestAt) {
                    $oldestAt = $at;
                    $oldestKey = $key;
                    $oldestConnection = $connection;
                }
            }
        }

        if ($oldestKey === null) {
            return false;
        }

        $kept = [];

        foreach ($this->idle[$oldestKey] as $connection) {
            if ($connection !== $oldestConnection) {
                $kept[] = $connection;
            }
        }

        if ($kept === []) {
            unset($this->idle[$oldestKey]);
        } else {
            $this->idle[$oldestKey] = $kept;
        }

        $released = $this->discardConnection($oldestConnection);
        $this->stopSweepTimerIfNoIdle();

        return $released;
    }

    public function releaseReservation(Origin $origin): void
    {
        if ($this->releaseSlotFor($origin->getKey())) {
            $this->wakeWaiters();
        }
    }

    public function trackReserved(Connection $connection, Origin $origin): void
    {
        $id = spl_object_id($connection);
        $this->all[$id] = $connection;
        $this->meta[$id] = ['originKey' => $origin->getKey(), 'slot' => true];
    }

    public function waitForAvailability(Origin $origin, ?int $deadline): void
    {
        $current = Coroutine::getCurrent();

        if ($current === null) {
            throw new \LogicException('Waiting for connection capacity requires a coroutine');
        }

        $key = $origin->getKey();

        if ($this->hasIdleFor($key) || $this->hasCapacity($origin)) {
            return;
        }

        if ($deadline !== null && $deadline <= hrtime(true)) {
            throw new TransportException('Timed out waiting for connection capacity', true);
        }

        $id = ++$this->nextWaiterId;
        $timer = null;

        if ($deadline !== null) {
            $remaining = ($deadline - hrtime(true)) / 1_000_000_000;

            if ($remaining <= 0.0) {
                throw new TransportException('Timed out waiting for connection capacity', true);
            }

            $timer = $current->getLoop()->delay($remaining, function () use ($id, $current): void {
                if (!isset($this->waiters[$id])) {
                    return;
                }

                $waiter = $this->waiters[$id];
                unset($this->waiters[$id]);
                $waiter['timer']?->cancel();
                $current->resumeWithError(new TransportException('Timed out waiting for connection capacity', true));
            });
        }

        $this->waiters[$id] = ['coroutine' => $current, 'timer' => $timer, 'origin' => $origin];

        $onCancel = function () use ($id): void {
            if (!isset($this->waiters[$id])) {
                return;
            }

            $waiter = $this->waiters[$id];
            unset($this->waiters[$id]);
            $waiter['timer']?->cancel();
        };

        try {
            Coroutine::suspend($onCancel);
        } finally {
            if (isset($this->waiters[$id])) {
                $waiter = $this->waiters[$id];
                unset($this->waiters[$id]);
                $waiter['timer']?->cancel();
            }
        }
    }

    public function acquire(Origin $origin): ?Connection
    {
        $key = $origin->getKey();

        if (!isset($this->idle[$key])) {
            return null;
        }

        $released = false;
        $now = $this->options->idleTimeout > 0.0 ? hrtime(true) : 0;

        while ($this->idle[$key] !== []) {
            $connection = array_pop($this->idle[$key]);

            if (
                ($now !== 0 && $this->isExpired($connection->getLastUsedAt(), $now))
                || $connection->isClosed()
                || $connection->isEof()
                || $connection->hasBufferedData()
            ) {
                if ($this->discardConnection($connection)) {
                    $released = true;
                }

                continue;
            }

            if ($this->idle[$key] === []) {
                unset($this->idle[$key]);
            }

            $this->stopSweepTimerIfNoIdle();

            if ($released) {
                $this->wakeWaiters();
            }

            return $connection;
        }

        unset($this->idle[$key]);
        $this->stopSweepTimerIfNoIdle();

        if ($released) {
            $this->wakeWaiters();
        }

        return null;
    }

    public function release(Origin $origin, Connection $connection): void
    {
        $maxIdle = $this->options->maxIdleConnectionsPerOrigin;

        if (
            !$this->options->keepAlive
            || $maxIdle <= 0
            || $connection->isClosed()
            || $connection->isEof()
            || $connection->hasBufferedData()
        ) {
            $this->discard($origin, $connection);

            return;
        }

        $key = $origin->getKey();
        $connection->markIdle($this->options->idleTimeout > 0.0 ? hrtime(true) : 0);
        $now = $this->options->idleTimeout > 0.0 ? hrtime(true) : 0;
        $list = $this->idle[$key] ?? [];
        $kept = [];

        foreach ($list as $candidate) {
            if (
                ($now !== 0 && $this->isExpired($candidate->getLastUsedAt(), $now))
                || $candidate->isClosed()
                || $candidate->isEof()
                || $candidate->hasBufferedData()
            ) {
                $this->discardConnection($candidate);

                continue;
            }

            $kept[] = $candidate;
        }

        while (count($kept) >= $maxIdle) {
            $this->discardConnection(array_shift($kept));
        }

        $kept[] = $connection;
        $this->idle[$key] = $kept;
        $this->ensureSweepTimer();
        $this->wakeWaiters();
    }

    public function discard(Origin $origin, Connection $connection): void
    {
        $this->removeFromIdle($origin, $connection);
        $this->stopSweepTimerIfNoIdle();

        if ($this->discardConnection($connection)) {
            $this->wakeWaiters();
        }
    }

    public function close(): void
    {
        if ($this->sweepTimer !== null) {
            $this->sweepTimer->cancel();
            $this->sweepTimer = null;
        }

        $released = false;

        foreach ($this->all as $id => $connection) {
            if (isset($this->meta[$id])) {
                $meta = $this->meta[$id];

                if ($meta['slot'] && $this->releaseSlotFor($meta['originKey'])) {
                    $released = true;
                }
            }

            $connection->close();
        }

        $this->all = [];
        $this->idle = [];
        $this->meta = [];

        if ($released) {
            $this->wakeWaiters();
        }
    }

    private function hasCapacity(Origin $origin): bool
    {
        $total = $this->options->maxConnectionsTotal;

        if ($total > 0 && $this->totalConnections >= $total) {
            return false;
        }

        $perOrigin = $this->options->maxConnectionsPerOrigin;

        if ($perOrigin > 0 && ($this->originConnections[$origin->getKey()] ?? 0) >= $perOrigin) {
            return false;
        }

        return true;
    }

    private function hasIdleFor(string $key): bool
    {
        return ($this->idle[$key] ?? []) !== [];
    }

    private function releaseSlotFor(string $key): bool
    {
        $released = false;

        if ($this->totalConnections > 0) {
            $this->totalConnections--;
            $released = true;
        }

        if (isset($this->originConnections[$key])) {
            $this->originConnections[$key]--;

            if ($this->originConnections[$key] <= 0) {
                unset($this->originConnections[$key]);
            }
        }

        return $released;
    }

    private function wakeWaiters(): void
    {
        if ($this->waiters === []) {
            return;
        }

        $totalLimit = $this->options->maxConnectionsTotal;
        $perOriginLimit = $this->options->maxConnectionsPerOrigin;
        $totalAvailable = $totalLimit > 0 ? max(0, $totalLimit - $this->totalConnections) : PHP_INT_MAX;
        $idleAvailable = [];
        $evictableIdle = 0;

        foreach ($this->idle as $key => $list) {
            $idleAvailable[$key] = count($list);
            $evictableIdle += count($list);
        }

        $originAvailable = [];
        $woken = [];
        $kept = [];

        foreach ($this->waiters as $id => $waiter) {
            $key = $waiter['origin']->getKey();

            if (($idleAvailable[$key] ?? 0) > 0) {
                $idleAvailable[$key]--;
                $evictableIdle--;
                $woken[] = $waiter;

                continue;
            }

            if (!isset($originAvailable[$key])) {
                $originAvailable[$key] = $perOriginLimit > 0
                    ? max(0, $perOriginLimit - ($this->originConnections[$key] ?? 0))
                    : PHP_INT_MAX;
            }

            if ($originAvailable[$key] > 0 && $totalAvailable > 0) {
                $totalAvailable--;
                $originAvailable[$key]--;
                $woken[] = $waiter;

                continue;
            }

            if ($originAvailable[$key] > 0 && $evictableIdle > 0) {
                foreach ($idleAvailable as $idleKey => $count) {
                    if ($count > 0) {
                        $idleAvailable[$idleKey]--;
                        $evictableIdle--;
                        $originAvailable[$key]--;
                        $woken[] = $waiter;

                        continue 2;
                    }
                }
            }

            $kept[$id] = $waiter;
        }

        $this->waiters = $kept;

        foreach ($woken as $waiter) {
            $waiter['timer']?->cancel();
            $waiter['coroutine']->resume(null);
        }
    }

    private function stopSweepTimerIfNoIdle(): void
    {
        if ($this->idle === [] && $this->sweepTimer !== null) {
            $this->sweepTimer->cancel();
            $this->sweepTimer = null;
        }
    }

    private function ensureSweepTimer(): void
    {
        if ($this->sweepTimer !== null) {
            return;
        }

        if (
            $this->options->idleSweepInterval <= 0.0
            || $this->options->idleTimeout <= 0.0
            || $this->idle === []
        ) {
            return;
        }

        $this->sweepTimer = $this->loop->delay(
            $this->options->idleSweepInterval,
            $this->onSweepTimer(...),
        );
    }

    private function onSweepTimer(): void
    {
        $this->sweepTimer = null;
        $this->sweep();

        if ($this->idle !== []) {
            $this->ensureSweepTimer();
        }
    }

    private function sweep(): void
    {
        $now = hrtime(true);
        $released = false;

        foreach (array_keys($this->idle) as $key) {
            $list = $this->idle[$key];
            $kept = [];

            foreach ($list as $connection) {
                if (
                    ($this->options->idleTimeout > 0.0 && $this->isExpired($connection->getLastUsedAt(), $now))
                    || $connection->isClosed()
                    || $connection->isEof()
                    || $connection->hasBufferedData()
                ) {
                    if ($this->discardConnection($connection)) {
                        $released = true;
                    }

                    continue;
                }

                $kept[] = $connection;
            }

            if ($kept === []) {
                unset($this->idle[$key]);
            } else {
                $this->idle[$key] = $kept;
            }
        }

        if ($released) {
            $this->wakeWaiters();
        }
    }

    private function isExpired(int $lastUsed, int $now): bool
    {
        if ($this->options->idleTimeout <= 0.0) {
            return false;
        }

        return ($now - $lastUsed) / 1_000_000_000 >= $this->options->idleTimeout;
    }

    private function removeFromIdle(Origin $origin, Connection $connection): void
    {
        $key = $origin->getKey();

        if (!isset($this->idle[$key])) {
            return;
        }

        $list = $this->idle[$key];
        $index = array_search($connection, $list, true);

        if ($index === false) {
            return;
        }

        unset($list[$index]);

        if ($list === []) {
            unset($this->idle[$key]);
        } else {
            $this->idle[$key] = array_values($list);
        }
    }

    private function discardConnection(Connection $connection): bool
    {
        $id = spl_object_id($connection);
        $released = false;

        if (isset($this->meta[$id])) {
            $meta = $this->meta[$id];
            unset($this->meta[$id]);

            if ($meta['slot']) {
                $released = $this->releaseSlotFor($meta['originKey']);
            }
        }

        $connection->close();
        unset($this->all[$id]);

        return $released;
    }
}
