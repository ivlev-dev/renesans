<?php

declare(strict_types=1);

namespace Renesans\Quic\WebTransport\Http2;

use InvalidArgumentException;
use Renesans\Server\Connection;
use Renesans\Server\Exception\ConnectionClosedException;
use Renesans\Server\Exception\TimeoutException;

/**
 * Coroutine-aware ByteTransport backed by Renesans\Server\Connection.
 *
 * read() cooperatively suspends the current coroutine inside
 * Connection::read() until data arrives, the peer reaches EOF or the
 * connection is closed. No additional EventLoop watcher is registered on the
 * underlying stream: Connection already owns the readable watcher, so this
 * transport never busy-loops and never competes with the server loop.
 *
 * Must be pumped from inside a coroutine (for example a TcpServer
 * onConnection handler), because Connection::read() requires a coroutine
 * context to suspend.
 */
final class ServerConnectionByteTransport implements ByteTransport
{
    private bool $eof = false;

    private bool $closed = false;

    private string $initialBuffer;

    /** @var positive-int */
    private readonly int $readChunkSize;

    /**
     * @param int $readChunkSize
     * @param string $initialData Bytes already removed from the Connection by
     *        a protocol detector; returned by read() before touching the
     *        Connection, chunked by readChunkSize.
     */
    public function __construct(
        private readonly Connection $connection,
        int $readChunkSize = 65536,
        string $initialData = '',
    ) {
        if ($readChunkSize < 1) {
            throw new InvalidArgumentException('Read chunk size must be positive');
        }

        $this->readChunkSize = $readChunkSize;
        $this->initialBuffer = $initialData;
    }

    public function read(): string
    {
        if ($this->closed || $this->eof) {
            return '';
        }

        if ($this->initialBuffer !== '') {
            if (\strlen($this->initialBuffer) <= $this->readChunkSize) {
                $chunk = $this->initialBuffer;
                $this->initialBuffer = '';

                return $chunk;
            }

            $chunk = \substr($this->initialBuffer, 0, $this->readChunkSize);
            $this->initialBuffer = \substr($this->initialBuffer, $this->readChunkSize);

            return $chunk;
        }

        if ($this->connection->isClosed()) {
            $this->closed = true;

            return '';
        }

        if ($this->connection->isReadEof()) {
            $this->eof = true;

            return '';
        }

        try {
            $chunk = $this->connection->read($this->readChunkSize, 0.0);
        } catch (ConnectionClosedException) {
            $this->closed = true;

            return '';
        } catch (TimeoutException) {
            return '';
        }

        if ($chunk === '') {
            // Connection::read() returns an empty string from its normal path
            // only once the read side has reached EOF.
            $this->eof = true;

            return '';
        }

        return $chunk;
    }

    public function write(string $data): int
    {
        if ($this->closed || $this->eof || $this->connection->isClosed() || $data === '') {
            return 0;
        }

        try {
            $this->connection->write($data);
        } catch (ConnectionClosedException) {
            $this->closed = true;

            return 0;
        } catch (TimeoutException) {
            // A partially written frame cannot be safely retried, so the
            // transport becomes unusable and the connection is torn down.
            $this->close();

            return 0;
        }

        return \strlen($data);
    }

    public function isEof(): bool
    {
        if ($this->eof) {
            return true;
        }

        if ($this->initialBuffer !== '') {
            return false;
        }

        return $this->connection->isReadEof();
    }

    public function isClosed(): bool
    {
        if ($this->closed) {
            return true;
        }

        if ($this->initialBuffer !== '') {
            return false;
        }

        return $this->connection->isClosed();
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;

        if (!$this->connection->isClosed()) {
            $this->connection->close();
        }
    }
}
