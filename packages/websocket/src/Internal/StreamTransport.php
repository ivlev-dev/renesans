<?php

declare(strict_types=1);

namespace Renesans\WebSocket\Internal;

use Renesans\WebSocket\Exception\ConnectionClosedException;
use Renesans\WebSocket\Exception\TimeoutException;

use function Renesans\Coroutine\streamIsEof;

/**
 * @internal
 */
final class StreamTransport implements Transport
{
    private const CHUNK_SIZE = 65536;

    /** @var resource|null */
    private mixed $stream;

    private bool $closed = false;

    /**
     * @param resource $stream
     */
    public function __construct(
        mixed $stream,
        private readonly ?string $remoteAddress = null,
    ) {
        if (!\is_resource($stream)) {
            throw new \InvalidArgumentException('Stream must be a valid resource');
        }

        $this->stream = $stream;
        \stream_set_blocking($this->stream, false);
    }

    public function read(?float $timeout = null): string
    {
        if ($this->closed) {
            return '';
        }

        $deadline = self::deadline($timeout);

        while (true) {
            if ($this->isClosedState()) {
                return '';
            }

            $stream = $this->stream;

            if (!\is_resource($stream)) {
                $this->closed = true;

                return '';
            }

            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
            $chunk = @\fread($stream, self::CHUNK_SIZE);

            if ($chunk === false) {
                $this->close();

                return '';
            }

            if ($chunk !== '') {
                return $chunk;
            }

            if (streamIsEof($stream)) {
                $this->close();

                return '';
            }

            $remaining = self::remaining($deadline);

            if ($remaining !== null && $remaining <= 0.0) {
                throw new TimeoutException('Read timed out');
            }

            Io::await(true, $stream, $remaining, 'Read timed out');
        }
    }

    public function write(string $data, ?float $timeout = null): void
    {
        if ($data === '') {
            return;
        }

        if ($this->closed) {
            throw new ConnectionClosedException('Connection is closed');
        }

        $deadline = self::deadline($timeout);
        $offset = 0;
        $total = \strlen($data);

        while ($offset < $total) {
            if ($this->isClosedState()) {
                throw new ConnectionClosedException('Connection is closed');
            }

            $stream = $this->stream;

            if (!\is_resource($stream)) {
                $this->closed = true;

                throw new ConnectionClosedException('Connection is closed');
            }

            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
            $written = @\fwrite($stream, \substr($data, $offset, self::CHUNK_SIZE));

            if ($written === false) {
                $this->close();

                throw new ConnectionClosedException('Failed to write to connection');
            }

            if ($written > 0) {
                $offset += $written;

                continue;
            }

            // feof() оставлен намеренно: write-путь должен активно проверить
            // liveness (SSL_peek/recv peek) и обнаружить закрытого peer'а до awaitWritable.
            if (\feof($stream)) {
                $this->close();

                throw new ConnectionClosedException('Connection closed by peer');
            }

            $remaining = self::remaining($deadline);

            if ($remaining !== null && $remaining <= 0.0) {
                if ($offset > 0) {
                    $this->close();
                }

                throw new TimeoutException('Write timed out');
            }

            try {
                Io::await(false, $stream, $remaining, 'Write timed out');
            } catch (TimeoutException $error) {
                if ($offset > 0) {
                    $this->close();
                }

                throw $error;
            }
        }
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;
        $stream = $this->stream;
        $this->stream = null;

        if (\is_resource($stream)) {
            \fclose($stream);
        }
    }

    private function isClosedState(): bool
    {
        return $this->closed;
    }

    public function isClosed(): bool
    {
        return $this->closed || !\is_resource($this->stream);
    }

    public function getRemoteAddress(): ?string
    {
        return $this->remoteAddress;
    }

    private static function deadline(?float $timeout): ?int
    {
        if ($timeout === null) {
            return null;
        }

        if (!\is_finite($timeout) || $timeout < 0.0) {
            throw new \InvalidArgumentException('Timeout must be a finite non-negative number');
        }

        if ($timeout === 0.0) {
            return null;
        }

        return \hrtime(true) + (int) ($timeout * 1_000_000_000);
    }

    private static function remaining(?int $deadline): ?float
    {
        if ($deadline === null) {
            return null;
        }

        return ($deadline - \hrtime(true)) / 1_000_000_000;
    }
}
