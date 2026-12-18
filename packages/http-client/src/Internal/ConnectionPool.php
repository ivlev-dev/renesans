<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Internal;

use Renesans\Http\Client\HttpClientOptions;

final class ConnectionPool
{
    /** @var array<string, list<Connection>> */
    private array $idle = [];

    /** @var array<int, Connection> */
    private array $all = [];

    public function __construct(
        private readonly HttpClientOptions $options,
    ) {
    }

    public function track(Connection $connection): void
    {
        $this->all[spl_object_id($connection)] = $connection;
    }

    public function acquire(Origin $origin): ?Connection
    {
        $key = $origin->getKey();

        if (!isset($this->idle[$key])) {
            return null;
        }

        $list = &$this->idle[$key];
        $now = $this->options->idleTimeout > 0.0 ? hrtime(true) : 0;

        while ($list !== []) {
            $connection = array_pop($list);

            if (
                ($now !== 0 && $this->isExpired($connection->getLastUsedAt(), $now))
                || $connection->isClosed()
                || $connection->isEof()
                || $connection->hasBufferedData()
            ) {
                $this->discardConnection($connection);
                continue;
            }

            if ($list === []) {
                unset($this->idle[$key]);
            }

            return $connection;
        }

        unset($this->idle[$key]);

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

        if (isset($this->idle[$key])) {
            $list = &$this->idle[$key];

            if (count($list) >= $maxIdle) {
                $this->prune($key);

                if (!isset($this->idle[$key])) {
                    $this->idle[$key] = [];
                }

                $list = &$this->idle[$key];

                while (count($list) >= $maxIdle) {
                    $this->discardConnection(array_shift($list));
                }
            }

            $connection->markIdle($this->options->idleTimeout > 0.0 ? hrtime(true) : 0);
            $list[] = $connection;

            return;
        }

        $connection->markIdle($this->options->idleTimeout > 0.0 ? hrtime(true) : 0);
        $this->idle[$key] = [$connection];
    }

    public function discard(Origin $origin, Connection $connection): void
    {
        $this->removeFromIdle($origin, $connection);
        $this->discardConnection($connection);
    }

    public function close(): void
    {
        foreach ($this->all as $connection) {
            $connection->close();
        }

        $this->all = [];
        $this->idle = [];
    }

    private function prune(string $key): void
    {
        $list = $this->idle[$key] ?? [];

        if ($list === []) {
            unset($this->idle[$key]);

            return;
        }

        $now = hrtime(true);
        $kept = [];

        foreach ($list as $connection) {
            if (
                $this->isExpired($connection->getLastUsedAt(), $now)
                || $connection->isClosed()
                || $connection->isEof()
                || $connection->hasBufferedData()
            ) {
                $this->discardConnection($connection);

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

    private function discardConnection(Connection $connection): void
    {
        $connection->close();
        unset($this->all[spl_object_id($connection)]);
    }
}
