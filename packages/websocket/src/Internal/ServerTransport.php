<?php

declare(strict_types=1);

namespace Renesans\WebSocket\Internal;

use Renesans\Server\Connection;
use Renesans\Server\Exception\ConnectionClosedException as ServerConnectionClosedException;
use Renesans\Server\Exception\TimeoutException as ServerTimeoutException;
use Renesans\WebSocket\Exception\ConnectionClosedException;
use Renesans\WebSocket\Exception\TimeoutException;

/**
 * @internal
 */
final class ServerTransport implements Transport
{
    private const READ_CHUNK_SIZE = 65536;

    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    public function read(?float $timeout = null): string
    {
        if ($this->connection->isClosed()) {
            return '';
        }

        try {
            return $this->connection->read(self::READ_CHUNK_SIZE, $timeout);
        } catch (ServerTimeoutException $error) {
            throw new TimeoutException('Read timed out', 0, $error);
        } catch (ServerConnectionClosedException) {
            return '';
        }
    }

    public function write(string $data, ?float $timeout = null): void
    {
        try {
            $this->connection->write($data, $timeout);
        } catch (ServerTimeoutException $error) {
            throw new TimeoutException('Write timed out', 0, $error);
        } catch (ServerConnectionClosedException $error) {
            throw new ConnectionClosedException('Connection is closed', 0, $error);
        }
    }

    public function close(): void
    {
        $this->connection->close();
    }

    public function isClosed(): bool
    {
        return $this->connection->isClosed();
    }

    public function getRemoteAddress(): ?string
    {
        $address = $this->connection->getRemoteAddress();

        return $address === '' ? null : $address;
    }
}
