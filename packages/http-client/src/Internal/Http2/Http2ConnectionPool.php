<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Internal\Http2;

use Renesans\Http\Client\HttpClientOptions;
use Renesans\Http\Client\Internal\Origin;

final class Http2ConnectionPool
{
    /** @var array<string, list<Http2Connection>> */
    private array $connections = [];

    /** @var array<int, Http2Connection> */
    private array $all = [];

    public function __construct(
        private readonly HttpClientOptions $options,
    ) {
    }

    public function register(Origin $origin, Http2Connection $connection): void
    {
        $key = $origin->getKey();
        $this->connections[$key] ??= [];
        $this->connections[$key][] = $connection;
        $this->all[spl_object_id($connection)] = $connection;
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

        if (\count($list) === 1) {
            $connection = $list[0];
            $active = $connection->getActiveStreamCount();

            if ($connection->isClosed() || ($connection->isClosedToNew() && $active === 0)) {
                $this->discard($origin, $connection);

                return null;
            }

            if ($connection->isClosedToNew()) {
                return null;
            }

            if ($active === 0 && $this->isIdleExpired($connection, hrtime(true))) {
                $this->discard($origin, $connection);

                return null;
            }

            return $connection;
        }

        $remaining = [];
        $selected = null;
        $now = hrtime(true);

        foreach ($list as $connection) {
            if ($connection->isClosed() || ($connection->isClosedToNew() && $connection->getActiveStreamCount() === 0)) {
                $this->discard($origin, $connection);

                continue;
            }

            if ($connection->isClosedToNew()) {
                continue;
            }

            if ($connection->getActiveStreamCount() === 0 && $this->isIdleExpired($connection, $now)) {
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

        return $selected;
    }

    public function touch(Origin $origin, Http2Connection $connection): void
    {
        $connection->touch();
        $key = $origin->getKey();

        if (!isset($this->connections[$key])) {
            $this->connections[$key] = [$connection];
        }

        $this->all[spl_object_id($connection)] = $connection;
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

        unset($this->all[spl_object_id($connection)]);
        $connection->close();
    }

    public function close(): void
    {
        foreach ($this->all as $connection) {
            $connection->close();
        }

        $this->all = [];
        $this->connections = [];
    }

    private function isIdleExpired(Http2Connection $connection, int $now): bool
    {
        if ($this->options->idleTimeout <= 0.0) {
            return false;
        }

        return ($now - $connection->getLastUsedAt()) / 1_000_000_000 >= $this->options->idleTimeout;
    }
}
