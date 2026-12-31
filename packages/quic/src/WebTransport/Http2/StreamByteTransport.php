<?php

declare(strict_types=1);

namespace Renesans\Quic\WebTransport\Http2;

use InvalidArgumentException;

use function Renesans\Coroutine\streamIsEof;

/**
 * Non-blocking ByteTransport over a PHP stream resource (TCP loopback,
 * stream_socket_pair, TLS stream, or an accepted server socket).
 */
final class StreamByteTransport implements ByteTransport
{
    /** @var resource|null */
    private mixed $stream;

    private bool $eof = false;

    private bool $closed = false;

    /** @var positive-int */
    private readonly int $readChunkSize;

    /**
     * @param resource $stream
     */
    public function __construct(
        mixed $stream,
        int $readChunkSize = 65536,
    ) {
        if (!\is_resource($stream)) {
            throw new InvalidArgumentException('StreamByteTransport requires a valid stream resource');
        }

        if ($readChunkSize < 1) {
            throw new InvalidArgumentException('Read chunk size must be positive');
        }

        $this->readChunkSize = $readChunkSize;
        $this->stream = $stream;
        \stream_set_blocking($stream, false);
    }

    public function read(): string
    {
        if ($this->closed || $this->eof || $this->stream === null) {
            return '';
        }

        // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
        $chunk = @\fread($this->stream, $this->readChunkSize);

        if ($chunk === false) {
            $this->eof = true;

            return '';
        }

        if ($chunk === '') {
            if (streamIsEof($this->stream)) {
                $this->eof = true;
            }

            return '';
        }

        return $chunk;
    }

    public function write(string $data): int
    {
        if ($this->closed || $this->eof || $this->stream === null || $data === '') {
            return 0;
        }

        // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
        $written = @\fwrite($this->stream, $data);

        if ($written === false) {
            $this->eof = true;

            return 0;
        }

        if ($written === 0 && \feof($this->stream)) {
            $this->eof = true;
        }

        return $written;
    }

    public function isEof(): bool
    {
        return $this->eof;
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

        if (is_resource($this->stream)) {
            \fclose($this->stream);
        }

        $this->stream = null;
    }
}
