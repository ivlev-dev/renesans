<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Internal\Http2;

use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\EventLoop\Timer;
use Renesans\Http\Client\HttpClientOptions;
use Renesans\Http\Client\Internal\Origin;

final class Http2ConnectionPool
{
    /** @var array<string, list<Http2Connection>> */
    private array $connections = [];

    /** @var array<int, Http2Connection> */
    private array $all = [];

    /** @var array<int, Origin> */
    private array $origins = [];

    /** @var (\Closure(Origin, Http2Connection): void)|null */
    private readonly ?\Closure $onDiscard;

    private readonly EventLoop $loop;

    private ?Timer $sweepTimer = null;

    /**
     * @param (callable(Origin, Http2Connection): void)|null $onDiscard
     */
    public function __construct(
        private readonly HttpClientOptions $options,
        ?EventLoop $loop = null,
        ?callable $onDiscard = null,
    ) {
        $this->loop = $loop ?? Loop::get();
        $this->onDiscard = $onDiscard === null ? null : \Closure::fromCallable($onDiscard);
    }

    public function register(Origin $origin, Http2Connection $connection): void
    {
        $key = $origin->getKey();
        $this->connections[$key] ??= [];
        $this->connections[$key][] = $connection;
        $id = spl_object_id($connection);
        $this->all[$id] = $connection;
        $this->origins[$id] = $origin;
        $this->ensureSweepTimer();
    }

    public function acquire(Origin $origin): ?Http2Connection
    {
        if (!$this->options->keepAlive) {
            return null;
        }

        $key = $origin->getKey();

        if (!isset($this->connections[$key])) {
            return null;
        }

        $list = $this->connections[$key];
        $remaining = [];
        $selected = null;
        $now = hrtime(true);

        foreach ($list as $connection) {
            $active = $connection->getActiveStreamCount();

            if ($connection->isClosed() || ($connection->isClosedToNew() && $active === 0)) {
                $this->discard($origin, $connection);

                continue;
            }

            if ($connection->isClosedToNew()) {
                $remaining[] = $connection;

                continue;
            }

            if ($active === 0 && $this->isIdleExpired($connection, $now)) {
                $this->discard($origin, $connection);

                continue;
            }

            $remaining[] = $connection;

            if ($selected === null) {
                $selected = $connection;
            }
        }

        if ($remaining === []) {
            unset($this->connections[$key]);
        } else {
            $this->connections[$key] = $remaining;
        }

        $this->stopSweepTimerIfEmpty();

        return $selected;
    }

    public function touch(Origin $origin, Http2Connection $connection): void
    {
        $connection->touch();
        $key = $origin->getKey();
        $list = $this->connections[$key] ?? [];

        if (!in_array($connection, $list, true)) {
            $list[] = $connection;
        }

        $this->connections[$key] = $list;
        $id = spl_object_id($connection);
        $this->all[$id] = $connection;
        $this->origins[$id] = $origin;
        $this->ensureSweepTimer();
    }

    public function discard(Origin $origin, Http2Connection $connection): void
    {
        $key = $origin->getKey();
        $list = $this->connections[$key] ?? [];
        $filtered = [];

        foreach ($list as $candidate) {
            if ($candidate !== $connection) {
                $filtered[] = $candidate;
            }
        }

        if ($filtered === []) {
            unset($this->connections[$key]);
        } else {
            $this->connections[$key] = $filtered;
        }

        $id = spl_object_id($connection);
        $known = isset($this->all[$id]);
        unset($this->all[$id], $this->origins[$id]);
        $connection->close();

        if ($known && $this->onDiscard !== null) {
            ($this->onDiscard)($origin, $connection);
        }

        $this->stopSweepTimerIfEmpty();
    }

    public function close(): void
    {
        $this->stopSweepTimer();

        $all = $this->all;
        $origins = $this->origins;
        $this->all = [];
        $this->origins = [];
        $this->connections = [];

        foreach ($all as $id => $connection) {
            $connection->close();

            if (isset($origins[$id]) && $this->onDiscard !== null) {
                ($this->onDiscard)($origins[$id], $connection);
            }
        }
    }

    private function sweep(): void
    {
        $now = hrtime(true);
        $connections = $this->all;

        foreach ($connections as $id => $connection) {
            $origin = $this->origins[$id] ?? null;

            if ($origin === null) {
                continue;
            }

            $active = $connection->getActiveStreamCount();

            if (
                $connection->isClosed()
                || ($active === 0 && $connection->isClosedToNew())
                || ($active === 0 && $this->isIdleExpired($connection, $now))
            ) {
                $this->discard($origin, $connection);
            }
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
            || $this->all === []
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

        if ($this->all !== []) {
            $this->ensureSweepTimer();
        }
    }

    private function stopSweepTimerIfEmpty(): void
    {
        if ($this->all === []) {
            $this->stopSweepTimer();
        }
    }

    private function stopSweepTimer(): void
    {
        if ($this->sweepTimer !== null) {
            $this->sweepTimer->cancel();
            $this->sweepTimer = null;
        }
    }

    private function isIdleExpired(Http2Connection $connection, int $now): bool
    {
        if ($this->options->idleTimeout <= 0.0) {
            return false;
        }

        return ($now - $connection->getLastUsedAt()) / 1_000_000_000 >= $this->options->idleTimeout;
    }
}
