<?php

declare(strict_types=1);

namespace Renesans\Quic\Internal;

use Renesans\Quic\QuicConnection;

/**
 * Registered connection lifecycle and datagram callbacks.
 *
 * @internal
 */
final class ConnectionEventListeners
{
    /** @var list<callable(QuicConnection): void> */
    private array $connectedCallbacks = [];

    /** @var list<callable(QuicConnection): void> */
    private array $closeCallbacks = [];

    /** @var list<callable(string): void> */
    private array $datagramCallbacks = [];

    /**
     * @param callable(QuicConnection): void $callback
     */
    public function onConnected(callable $callback, bool $alreadyConnected, QuicConnection $connection): void
    {
        if ($alreadyConnected) {
            $callback($connection);

            return;
        }

        $this->connectedCallbacks[] = $callback;
    }

    /**
     * @param callable(QuicConnection): void $callback
     */
    public function onClose(callable $callback): void
    {
        $this->closeCallbacks[] = $callback;
    }

    /**
     * @param callable(string): void $callback
     */
    public function onDatagram(callable $callback): void
    {
        $this->datagramCallbacks[] = $callback;
    }

    public function notifyConnected(QuicConnection $connection): void
    {
        foreach ($this->connectedCallbacks as $callback) {
            $callback($connection);
        }
    }

    public function notifyClose(QuicConnection $connection): void
    {
        foreach ($this->closeCallbacks as $callback) {
            $callback($connection);
        }
    }

    public function notifyDatagram(string $data): void
    {
        foreach ($this->datagramCallbacks as $callback) {
            $callback($data);
        }
    }
}
