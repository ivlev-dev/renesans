<?php

declare(strict_types=1);

namespace Renesans\Database\Mysql\Internal;

use Renesans\Coroutine\Coroutine;
use Renesans\Coroutine\Exception\OperationCancelledException;
use Renesans\Database\Exception\ConnectionException;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\StreamWatcher;
use Renesans\EventLoop\Timer;

use function Renesans\Coroutine\streamIsEof;

final class PacketStream
{
    private const READ_CHUNK_SIZE = 65536;

    private const WRITE_CHUNK_SIZE = 65536;

    public const MAX_MESSAGE_SIZE = 67108864;

    /** @var resource|null */
    private mixed $stream;

    private string $buffer = '';

    private int $bufferOffset = 0;

    private bool $closed = false;

    /**
     * @param resource $stream
     */
    private function __construct(
        mixed $stream,
        EventLoop $loop,
    ) {
        unset($loop);
        $this->stream = $stream;
    }

    public static function connect(
        string $address,
        float $connectTimeout,
        EventLoop $loop,
        ?TlsConfig $tls = null,
    ): self {
        if ($connectTimeout <= 0.0) {
            $connectTimeout = 1.0;
        }

        $contextOptions = [
            'socket' => [
                'tcp_nodelay' => true,
            ],
        ];

        if ($tls !== null && $tls->isEnabled()) {
            $contextOptions['ssl'] = $tls->contextOptions();
        }

        $context = stream_context_create($contextOptions);
        $errno = 0;
        $errstr = '';
        // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
        $stream = @stream_socket_client(
            $address,
            $errno,
            $errstr,
            0.0,
            STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT,
            $context,
        );

        if ($stream === false) {
            throw new ConnectionException(sprintf('Failed to connect to %s: [%d] %s', $address, $errno, $errstr));
        }

        try {
            stream_set_blocking($stream, false);
            $instance = new self($stream, $loop);
            $deadline = hrtime(true) + (int) ($connectTimeout * 1_000_000_000);
            $instance->await(false, $deadline, 'MySQL connection timed out');

            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
            if (@stream_socket_get_name($stream, true) === false) {
                throw new ConnectionException('Failed to connect to ' . $address);
            }
        } catch (\Throwable $error) {
            fclose($stream);

            throw $error;
        }

        return $instance;
    }

    public function enableTls(TlsConfig $config, ?int $deadline): void
    {
        if (!\extension_loaded('openssl')) {
            throw new ConnectionException('MySQL TLS requires the openssl extension');
        }

        $stream = $this->requireStream();

        while (true) {
            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
            $result = @\stream_socket_enable_crypto($stream, true, $config->cryptoMethod());

            if ($result === true) {
                return;
            }

            if ($result === false) {
                $errors = [];

                if (\function_exists('openssl_error_string')) {
                    while (($error = \openssl_error_string()) !== false) {
                        $errors[] = $error;
                    }
                }

                $message = 'MySQL TLS handshake failed';

                if ($errors !== []) {
                    $message .= ': ' . \implode('; ', \array_slice($errors, -3));
                }

                $this->close();

                throw new ConnectionException($message);
            }

            $this->await(true, $deadline, 'MySQL TLS handshake timed out');
        }
    }

    public function isClosed(): bool
    {
        return $this->closed || !is_resource($this->stream);
    }

    /**
     * @return array{payload: string, sequence: int}
     */
    public function readPacket(
        ?int $deadline,
        string $timeoutMessage = 'MySQL read timed out',
        ?int $expectedSequence = null,
    ): array {
        $payload = '';
        $sequence = 0;
        $totalLength = 0;
        $expected = $expectedSequence;

        while (true) {
            $header = $this->readExact(4, $deadline, $timeoutMessage);
            $decoded = PacketCodec::decodeFrameHeader($header);
            $length = $decoded['length'];
            $sequence = $decoded['sequence'];

            if ($expected !== null && $sequence !== $expected) {
                $this->close();
                throw new ProtocolException('MySQL packet sequence mismatch');
            }

            $expected = ($sequence + 1) & 0xFF;
            $totalLength += $length;

            if ($totalLength > self::MAX_MESSAGE_SIZE) {
                $this->close();
                throw new ProtocolException('MySQL message exceeds maximum allowed size');
            }

            $payload .= $length > 0 ? $this->readExact($length, $deadline, $timeoutMessage) : '';

            if ($length < Protocol::MAX_PACKET_LENGTH) {
                break;
            }
        }

        return [
            'payload' => $payload,
            'sequence' => $sequence,
        ];
    }

    public function writePacket(string $payload, int &$sequence, ?int $deadline, string $timeoutMessage = 'MySQL write timed out'): void
    {
        $length = strlen($payload);

        if ($length < Protocol::MAX_PACKET_LENGTH) {
            $frame = pack(
                'C4',
                $length & 0xFF,
                ($length >> 8) & 0xFF,
                ($length >> 16) & 0xFF,
                $sequence & 0xFF,
            ) . $payload;
            $sequence = ($sequence + 1) & 0xFF;
            $this->writeRaw($frame, $deadline, $timeoutMessage);

            return;
        }

        $frames = PacketCodec::encodePackets($payload, $sequence);

        foreach ($frames as $frame) {
            $this->writeRaw($frame, $deadline, $timeoutMessage);
        }
    }

    public function writeRaw(string $data, ?int $deadline, string $timeoutMessage = 'MySQL write timed out'): void
    {
        $total = strlen($data);
        $offset = 0;

        while ($offset < $total) {
            if ($this->isClosed()) {
                throw new ConnectionException('MySQL connection is closed');
            }

            $stream = $this->requireStream();
            $chunk = $offset === 0 && $total <= self::WRITE_CHUNK_SIZE
                ? $data
                : substr($data, $offset, self::WRITE_CHUNK_SIZE);
            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
            $written = @fwrite($stream, $chunk);

            if ($written === false) {
                $this->close();
                throw new ConnectionException('Failed to write to MySQL connection');
            }

            if ($written > 0) {
                $offset += $written;
                continue;
            }

            if (feof($stream)) {
                $this->close();
                throw new ConnectionException('MySQL connection closed by peer');
            }

            $this->await(false, $deadline, $timeoutMessage);
        }
    }

    public function readExact(int $length, ?int $deadline, string $timeoutMessage = 'MySQL read timed out'): string
    {
        if ($length < 0) {
            throw new \InvalidArgumentException('Length must not be negative');
        }

        if ($length === 0) {
            return '';
        }

        $result = '';

        while (true) {
            $bufferLength = strlen($this->buffer);
            $available = $bufferLength - $this->bufferOffset;

            if ($available >= $length) {
                $value = substr($this->buffer, $this->bufferOffset, $length);
                $this->bufferOffset += $length;

                if ($this->bufferOffset >= $bufferLength) {
                    $this->buffer = '';
                    $this->bufferOffset = 0;
                }

                return $value;
            }

            if ($available > 0) {
                $needed = $length - strlen($result);
                $take = min($available, $needed);
                $result .= substr($this->buffer, $this->bufferOffset, $take);
                $this->bufferOffset += $take;

                if ($this->bufferOffset >= $bufferLength) {
                    $this->buffer = '';
                    $this->bufferOffset = 0;
                }

                if (strlen($result) === $length) {
                    return $result;
                }
            }

            if (!$this->fill($deadline, $timeoutMessage)) {
                $this->close();
                throw new ConnectionException('MySQL connection closed by peer');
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

        if (is_resource($stream)) {
            fclose($stream);
        }
    }

    private function fill(?int $deadline, string $timeoutMessage): bool
    {
        while (true) {
            if ($this->isClosed()) {
                return false;
            }

            $stream = $this->stream;

            if (!is_resource($stream)) {
                $this->closed = true;

                return false;
            }

            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
            $chunk = @fread($stream, self::READ_CHUNK_SIZE);

            if ($chunk === false) {
                $this->close();
                throw new ConnectionException('Failed to read from MySQL connection');
            }

            if ($chunk !== '') {
                if ($this->bufferOffset >= strlen($this->buffer)) {
                    $this->buffer = $chunk;
                    $this->bufferOffset = 0;
                } else {
                    if ($this->bufferOffset > 0) {
                        $this->buffer = substr($this->buffer, $this->bufferOffset);
                        $this->bufferOffset = 0;
                    }

                    $this->buffer .= $chunk;
                }

                return true;
            }

            if (streamIsEof($stream)) {
                $this->close();
                return false;
            }

            $this->await(true, $deadline, $timeoutMessage);
        }
    }

    private function await(bool $readable, ?int $deadline, string $timeoutMessage): void
    {
        $coroutine = Coroutine::requireCurrent();
        $remaining = $deadline === null ? null : $deadline - hrtime(true);

        if ($remaining !== null && $remaining <= 0) {
            $this->close();
            throw new ConnectionException($timeoutMessage);
        }

        $loop = $coroutine->getLoop();
        $state = new class () {
            public bool $active = true;
            public ?StreamWatcher $watcher = null;
            public ?Timer $timer = null;
        };
        $callback = static function (mixed $stream, StreamWatcher $streamWatcher) use (
            $state,
            $coroutine,
        ): void {
            if (!$state->active) {
                return;
            }

            $state->active = false;
            $state->timer?->cancel();

            $streamWatcher->cancel();
            $coroutine->resume(null);
        };
        $stream = $this->requireStream();
        $state->watcher = $readable
            ? $loop->onReadable($stream, $callback, true)
            : $loop->onWritable($stream, $callback, true);

        if ($remaining !== null) {
            $state->timer = $loop->delay(
                $remaining / 1_000_000_000,
                function () use ($state, $coroutine, $timeoutMessage): void {
                    if (!$state->active) {
                        return;
                    }

                    $state->active = false;
                    $state->watcher?->cancel();
                    $this->close();

                    $coroutine->resumeWithError(new ConnectionException($timeoutMessage));
                },
            );
        }

        $onCancel = static function () use ($state): void {
            if (!$state->active) {
                return;
            }

            $state->active = false;
            $state->watcher?->cancel();
            $state->timer?->cancel();
        };

        try {
            Coroutine::suspend($onCancel);
        } catch (OperationCancelledException) {
            $this->close();
            throw new ConnectionException($timeoutMessage);
        } finally {
            if ($state->active) {
                $state->active = false;
                $state->watcher?->cancel();
                $state->timer?->cancel();
            }
        }
    }

    /**
     * @return resource
     */
    private function requireStream(): mixed
    {
        $stream = $this->stream;
        if (!is_resource($stream)) {
            throw new ConnectionException('MySQL connection is closed');
        }

        return $stream;
    }
}
