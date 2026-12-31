<?php

declare(strict_types=1);

namespace Renesans\MongoDb\Internal;

use Renesans\MongoDb\Exception\ConnectionException;

use function Renesans\Coroutine\streamIsEof;

/**
 * @internal
 */
final class Connection
{
    private const READ_CHUNK_SIZE = 65536;

    private const WRITE_CHUNK_SIZE = 65536;

    /** @var resource|null */
    private mixed $stream;

    private string $buffer = '';

    private int $bufferOffset = 0;

    private bool $closed = false;

    private bool $eof = false;

    /**
     * @param resource $stream
     */
    private function __construct(mixed $stream)
    {
        if (!\is_resource($stream)) {
            throw new \InvalidArgumentException('Stream must be a valid resource');
        }

        $this->stream = $stream;
        \stream_set_blocking($this->stream, false);
    }

    public static function connect(string $host, int $port, float $timeout, ?TlsConfig $tls = null): self
    {
        $contextOptions = [
            'socket' => [
                'tcp_nodelay' => true,
            ],
        ];

        if ($tls !== null && $tls->isEnabled()) {
            $contextOptions['ssl'] = $tls->contextOptions();
        }

        $context = \stream_context_create($contextOptions);
        $errno = 0;
        $errstr = '';
        $addressHost = \str_contains($host, ':') && !\str_starts_with($host, '[')
            ? '[' . $host . ']'
            : $host;
        $address = 'tcp://' . $addressHost . ':' . $port;
        // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
        $stream = @\stream_socket_client(
            $address,
            $errno,
            $errstr,
            0.0,
            STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT,
            $context,
        );

        if ($stream === false) {
            throw new ConnectionException(
                \sprintf('Failed to connect to %s: [%d] %s', $address, $errno, $errstr),
            );
        }

        $deadline = \hrtime(true) + (int) ($timeout * 1_000_000_000);

        try {
            \stream_set_blocking($stream, false);
            Io::await(false, $stream, $deadline, 'MongoDB connection timed out');

            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
            if (@\stream_socket_get_name($stream, true) === false) {
                throw new ConnectionException('Failed to connect to ' . $address);
            }

            if ($tls !== null && $tls->isEnabled()) {
                TlsHandshake::enable($stream, $tls, $deadline);
            }
        } catch (\Throwable $error) {
            if (\is_resource($stream)) {
                \fclose($stream);
            }

            throw $error;
        }

        return new self($stream);
    }

    public function isClosed(): bool
    {
        return $this->closed || !\is_resource($this->stream);
    }

    public function writeAll(string $data, int $deadline): void
    {
        $total = \strlen($data);
        $offset = 0;
        $direct = $total <= self::WRITE_CHUNK_SIZE;

        while ($offset < $total) {
            if ($this->isClosed()) {
                throw new ConnectionException('MongoDB connection is closed');
            }

            $stream = $this->stream;

            if (!\is_resource($stream)) {
                $this->closed = true;

                throw new ConnectionException('MongoDB connection is closed');
            }

            $chunk = ($direct && $offset === 0)
                ? $data
                : \substr($data, $offset, self::WRITE_CHUNK_SIZE);
            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
            $written = @\fwrite($stream, $chunk);

            if ($written === false) {
                $this->close();

                throw new ConnectionException('Failed to write to MongoDB connection');
            }

            if ($written > 0) {
                $offset += $written;

                continue;
            }

            if (\feof($stream)) {
                $this->close();

                throw new ConnectionException('MongoDB connection closed by peer');
            }

            Io::await(false, $stream, $deadline, 'MongoDB write timed out');
        }
    }

    public function readExact(int $length, int $deadline): string
    {
        if ($length < 0) {
            throw new \InvalidArgumentException('Length must not be negative');
        }

        if ($length === 0) {
            return '';
        }

        while (true) {
            $available = \strlen($this->buffer) - $this->bufferOffset;

            if ($available >= $length) {
                if ($this->bufferOffset === 0 && $length === \strlen($this->buffer)) {
                    $result = $this->buffer;
                    $this->buffer = '';
                    $this->bufferOffset = 0;

                    return $result;
                }

                $result = \substr($this->buffer, $this->bufferOffset, $length);
                $this->bufferOffset += $length;

                if ($this->bufferOffset >= \strlen($this->buffer)) {
                    $this->buffer = '';
                    $this->bufferOffset = 0;
                }

                return $result;
            }

            if ($available > 0) {
                break;
            }

            if (!$this->fill($deadline)) {
                throw new ConnectionException('MongoDB connection closed before reading response');
            }
        }

        $result = '';

        while (true) {
            $available = \strlen($this->buffer) - $this->bufferOffset;
            $needed = $length - \strlen($result);

            if ($available >= $needed) {
                $result .= \substr($this->buffer, $this->bufferOffset, $needed);
                $this->bufferOffset += $needed;

                if ($this->bufferOffset >= \strlen($this->buffer)) {
                    $this->buffer = '';
                    $this->bufferOffset = 0;
                }

                return $result;
            }

            if ($available > 0) {
                $result .= \substr($this->buffer, $this->bufferOffset);
                $this->buffer = '';
                $this->bufferOffset = 0;
            }

            if (!$this->fill($deadline)) {
                throw new ConnectionException('MongoDB connection closed before reading response');
            }
        }
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;
        $this->eof = true;
        $stream = $this->stream;
        $this->stream = null;

        if (\is_resource($stream)) {
            \fclose($stream);
        }
    }

    private function fill(int $deadline): bool
    {
        while (true) {
            if ($this->closed || $this->eof) {
                return false;
            }

            $stream = $this->stream;

            if (!\is_resource($stream)) {
                $this->closed = true;
                $this->eof = true;

                return false;
            }

            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
            $chunk = @\fread($stream, self::READ_CHUNK_SIZE);

            if ($chunk === false) {
                $this->close();

                throw new ConnectionException('Failed to read from MongoDB connection');
            }

            if ($chunk !== '') {
                if ($this->bufferOffset >= \strlen($this->buffer)) {
                    $this->buffer = $chunk;
                    $this->bufferOffset = 0;
                } else {
                    if ($this->bufferOffset > 0) {
                        $this->buffer = \substr($this->buffer, $this->bufferOffset);
                        $this->bufferOffset = 0;
                    }

                    $this->buffer .= $chunk;
                }

                return true;
            }

            if (streamIsEof($stream)) {
                $this->eof = true;

                return false;
            }

            Io::await(true, $stream, $deadline, 'MongoDB read timed out');
        }
    }
}
