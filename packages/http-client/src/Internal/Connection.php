<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Internal;

use Renesans\Coroutine\CancellationSource;
use Renesans\Coroutine\Coroutine;
use Renesans\Coroutine\Exception\OperationCancelledException;
use Renesans\Coroutine\Exception\StreamClosedException;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\StreamWatcher;
use Renesans\Http\Client\HttpClientOptions;

use function Renesans\Coroutine\awaitWritable;
use function Renesans\Coroutine\streamIsEof;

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

    private int $bytesRead = 0;

    private ?string $alpnProtocol = null;

    private bool $holdOpen = false;

    private int $lastUsedAt = 0;

    private readonly TimeoutManager $timeouts;

    private readonly EventLoop $loop;

    private ?StreamWatcher $readWatcher = null;

    /** @var (\Closure(): void)|null */
    private ?\Closure $readWake = null;

    /**
     * @param resource $stream
     */
    private function __construct(mixed $stream, EventLoop $loop, TimeoutManager $timeouts)
    {
        if (!is_resource($stream)) {
            throw new \InvalidArgumentException('Stream must be a valid resource');
        }

        $this->stream = $stream;
        $this->timeouts = $timeouts;
        $this->loop = $loop;
        // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
        $meta = @stream_get_meta_data($this->stream);
        $crypto = $meta['crypto'] ?? null;
        if (is_array($crypto) && isset($crypto['alpn_protocol']) && $crypto['alpn_protocol'] !== '') {
            $this->alpnProtocol = $crypto['alpn_protocol'];
        }
        stream_set_blocking($this->stream, false);
        $this->ensureReadWatcher();
    }

    /**
     * @param list<string> $alpnProtocols
     */
    public static function connect(
        Origin $origin,
        HttpClientOptions $options,
        ?int $deadline,
        EventLoop $loop,
        TimeoutManager $timeouts,
        array $alpnProtocols = [],
        ?HostResolver $resolver = null,
    ): self {
        $connectHosts = [$origin->getConnectHost()];

        if ($resolver !== null) {
            $resolved = $resolver->resolveAll($origin->getPeerName(), $deadline);

            if ($resolved !== null && $resolved !== []) {
                $connectHosts = [];

                foreach ($resolved as $address) {
                    $connectHosts[] = str_contains($address, ':')
                        ? '[' . trim($address, '[]') . ']'
                        : $address;
                }
            }
        }

        $lastError = null;
        $attempt = 0;

        foreach ($connectHosts as $connectHost) {
            $attempt++;

            if ($attempt > 1 && $deadline !== null && $deadline <= hrtime(true)) {
                throw new TransportException('Connection timed out', true, $lastError);
            }

            $contextOptions = [
                'socket' => [
                    'tcp_nodelay' => true,
                ],
            ];

            if ($origin->scheme === 'https') {
                $contextOptions['ssl'] = TlsConfig::sslContextOptions($options, $origin, $alpnProtocols);
            }

            $context = stream_context_create($contextOptions);
            $errno = 0;
            $errstr = '';
            $address = 'tcp://' . $connectHost . ':' . $origin->port;
            $stream = self::quietMixed(static function () use ($address, &$errno, &$errstr, $context): mixed {
                return \stream_socket_client(
                    $address,
                    $errno,
                    $errstr,
                    0.0,
                    STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT,
                    $context,
                );
            });

            if (!\is_resource($stream)) {
                $lastError = new TransportException(
                    sprintf('Failed to connect to %s: [%d] %s', $origin->getKey(), $errno, $errstr),
                );

                continue;
            }

            try {
                stream_set_blocking($stream, false);
                Io::await(false, $stream, $deadline, 'Connection timed out');

                $peer = self::quietMixed(static fn (): mixed => \stream_socket_get_name($stream, true));

                if (!\is_string($peer)) {
                    throw new TransportException('Failed to connect to ' . $origin->getKey());
                }

                if ($origin->scheme === 'https') {
                    self::enableTls($stream, $deadline);
                }

                return new self($stream, $loop, $timeouts);
            } catch (\Throwable $error) {
                if (is_resource($stream)) {
                    fclose($stream);
                }

                $lastError = $error;

                if ($error instanceof TransportException && $error->isTimeout()) {
                    throw $error;
                }
            }
        }

        throw $lastError;
    }

    public function getBytesRead(): int
    {
        return $this->bytesRead;
    }

    public function getAlpnProtocol(): ?string
    {
        return $this->alpnProtocol;
    }

    public function setHoldOpen(bool $hold): void
    {
        $this->holdOpen = $hold;
    }

    public function getLastUsedAt(): int
    {
        return $this->lastUsedAt;
    }

    public function markIdle(int $at): void
    {
        $this->lastUsedAt = $at;
    }

    /**
     * @phpstan-impure
     */
    public function isClosed(): bool
    {
        return $this->closed || !is_resource($this->stream);
    }

    public function isEof(): bool
    {
        return $this->eof;
    }

    public function hasBufferedData(): bool
    {
        return $this->bufferOffset < strlen($this->buffer);
    }

    public function writeAll(string $data, ?int $deadline, string $timeoutMessage = 'Request write timed out'): void
    {
        if ($data === '') {
            return;
        }

        $total = strlen($data);
        $offset = 0;

        while ($offset < $total) {
            $stream = $this->stream;

            if ($this->closed || !is_resource($stream)) {
                $this->closed = true;

                throw new TransportException('Connection is closed');
            }

            $chunk = ($offset === 0 && $total <= self::WRITE_CHUNK_SIZE)
                ? $data
                : substr($data, $offset, self::WRITE_CHUNK_SIZE);
            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
            $written = @fwrite($stream, $chunk);

            if ($written === false) {
                throw new TransportException('Failed to write to connection');
            }

            if ($written > 0) {
                $offset += $written;

                continue;
            }

            if (feof($stream)) {
                throw new TransportException('Connection closed by peer');
            }

            $this->waitWritable($deadline, $timeoutMessage);
        }
    }

    public function readLine(?int $deadline, int $maxLength): ?string
    {
        while (true) {
            $length = strlen($this->buffer);

            if ($this->bufferOffset < $length) {
                $position = strpos($this->buffer, "\n", $this->bufferOffset);

                if ($position !== false) {
                    $lineEnd = $position;

                    if ($lineEnd > $this->bufferOffset && $this->buffer[$lineEnd - 1] === "\r") {
                        $lineEnd--;
                    }

                    $line = $lineEnd === $this->bufferOffset
                        ? ''
                        : substr($this->buffer, $this->bufferOffset, $lineEnd - $this->bufferOffset);
                    $this->bufferOffset = $position + 1;

                    if ($this->bufferOffset >= $length) {
                        $this->buffer = '';
                        $this->bufferOffset = 0;
                    }

                    return $line;
                }
            }

            if ($length - $this->bufferOffset > $maxLength) {
                throw new ProtocolException('Response header line too long');
            }

            if (!$this->fill($deadline)) {
                if (!$this->hasBufferedData()) {
                    return null;
                }

                throw new TransportException('Connection closed while reading line');
            }
        }
    }

    public function readExact(int $length, ?int $deadline): string
    {
        if ($length < 0) {
            throw new \InvalidArgumentException('Length must not be negative');
        }

        if ($length === 0) {
            return '';
        }

        $result = '';
        $resultLength = 0;

        while (true) {
            $buffer = $this->buffer;
            $offset = $this->bufferOffset;
            $bufferLength = strlen($buffer);
            $available = $bufferLength - $offset;
            $needed = $length - $resultLength;

            if ($available >= $needed) {
                $part = ($offset === 0 && $needed === $bufferLength)
                    ? $buffer
                    : substr($buffer, $offset, $needed);
                $this->bufferOffset = $offset + $needed;

                if ($this->bufferOffset >= $bufferLength) {
                    $this->buffer = '';
                    $this->bufferOffset = 0;
                }

                return $resultLength === 0 ? $part : $result . $part;
            }

            if ($available > 0) {
                $result .= $offset === 0 ? $buffer : substr($buffer, $offset);
                $resultLength += $available;
                $this->buffer = '';
                $this->bufferOffset = 0;
            }

            if (!$this->fill($deadline)) {
                throw new TransportException('Connection closed before reading response body');
            }
        }
    }

    public function readSomeBytes(
        int $maxLength,
        ?int $deadline,
        bool $wait = true,
        string $timeoutMessage = 'Read timed out',
    ): string {
        if ($maxLength <= 0) {
            return '';
        }

        while ($this->bufferOffset >= strlen($this->buffer)) {
            if ($this->closed || $this->eof) {
                return '';
            }

            if ($wait) {
                if (!$this->fill($deadline, $timeoutMessage)) {
                    if (!$this->hasBufferedData()) {
                        return '';
                    }

                    break;
                }
            } else {
                $this->fillNonBlocking();

                if (!$this->hasBufferedData()) {
                    return '';
                }

                break;
            }
        }

        $buffer = $this->buffer;
        $offset = $this->bufferOffset;
        $bufferLength = strlen($buffer);
        $available = $bufferLength - $offset;

        if ($maxLength >= $available) {
            if ($offset === 0) {
                $this->buffer = '';
                $this->bufferOffset = 0;

                return $buffer;
            }

            $this->buffer = '';
            $this->bufferOffset = 0;

            return substr($buffer, $offset);
        }

        $this->bufferOffset = $offset + $maxLength;

        return substr($buffer, $offset, $maxLength);
    }

    public function readUntilEof(?int $deadline, int $maxBytes): string
    {
        $result = '';

        while (true) {
            if ($this->hasBufferedData()) {
                $result .= substr($this->buffer, $this->bufferOffset);
                $this->buffer = '';
                $this->bufferOffset = 0;

                if (strlen($result) > $maxBytes) {
                    throw new ProtocolException('Response body size limit exceeded');
                }
            }

            if (!$this->fill($deadline)) {
                return $result;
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
        $wake = $this->readWake;
        $this->readWake = null;

        if ($this->readWatcher !== null) {
            $this->readWatcher->cancel();
            $this->readWatcher = null;
        }

        $stream = $this->stream;
        $this->stream = null;

        if (is_resource($stream)) {
            fclose($stream);
        }

        if ($wake !== null) {
            try {
                $wake();
            } catch (\Throwable) {
                // Best-effort wake callback; failure must not break connection cleanup.
            }
        }
    }

    private function handleReadable(mixed $stream, StreamWatcher $watcher): void
    {
        if ($this->readWake !== null) {
            $wake = $this->readWake;
            $this->readWake = null;
            $wake();

            return;
        }

        if (!$this->closed && !$this->holdOpen) {
            $this->close();
        }
    }

    private function ensureReadWatcher(): void
    {
        if ($this->closed || !is_resource($this->stream)) {
            return;
        }

        if ($this->readWatcher !== null && $this->readWatcher->isActive()) {
            return;
        }

        $this->readWatcher = $this->loop->onReadable($this->stream, $this->handleReadable(...));
    }

    private function waitReadable(?int $deadline, string $message): void
    {
        if ($deadline !== null && $deadline <= hrtime(true)) {
            throw new TransportException($message, true);
        }

        $this->ensureReadWatcher();
        $coroutine = Coroutine::requireCurrent();
        $active = true;

        /** @var int|null $timeoutId */
        $timeoutId = null;

        $wake = function () use (&$active, &$timeoutId, $coroutine): void {
            if (!$active) {
                return;
            }

            $active = false;

            if ($timeoutId !== null) {
                $this->timeouts->remove($timeoutId);
                $timeoutId = null;
            }

            $coroutine->resumeDirect(null);
        };

        $this->readWake = $wake;

        if ($deadline !== null) {
            $timeoutId = $this->timeouts->add(
                $deadline,
                function () use (&$active, &$timeoutId, $coroutine, $message): void {
                    if (!$active) {
                        return;
                    }

                    $active = false;
                    $this->readWake = null;

                    if ($timeoutId !== null) {
                        $this->timeouts->remove($timeoutId);
                        $timeoutId = null;
                    }

                    $coroutine->resumeWithError(new TransportException($message, true));
                },
            );
        }

        $onCancel = function () use (&$active, &$timeoutId): void {
            if ($active) {
                $active = false;
                $this->readWake = null;
            }

            if ($timeoutId !== null) {
                $this->timeouts->remove($timeoutId);
                $timeoutId = null;
            }
        };

        try {
            Coroutine::suspend($onCancel);
        } finally {
            if ($active) {
                $active = false;
                $this->readWake = null;
            }

            if ($timeoutId !== null) {
                $this->timeouts->remove($timeoutId);
            }
        }
    }

    private function waitWritable(?int $deadline, string $message): void
    {
        if ($deadline !== null && $deadline <= hrtime(true)) {
            throw new TransportException($message, true);
        }

        $source = new CancellationSource();
        $token = $source->getToken();
        $timeoutId = null;

        if ($deadline !== null) {
            $timeoutId = $this->timeouts->add(
                $deadline,
                static function () use ($source, $message): void {
                    if (!$source->isCancelled()) {
                        $source->cancel(new TransportException($message, true));
                    }
                },
            );
        }

        try {
            awaitWritable($this->stream, $token);
        } catch (OperationCancelledException $error) {
            throw new TransportException('Request write cancelled', false, $error);
        } catch (StreamClosedException $error) {
            throw new TransportException('Connection closed by peer', false, $error);
        } catch (TransportException $error) {
            throw $error;
        } finally {
            if ($timeoutId !== null) {
                $this->timeouts->remove($timeoutId);
            }

            $this->ensureReadWatcher();
        }
    }

    private function fillNonBlocking(): void
    {
        if ($this->closed || $this->eof) {
            return;
        }

        $stream = $this->stream;

        if (!is_resource($stream)) {
            $this->closed = true;
            $this->eof = true;

            return;
        }

        // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
        $chunk = @fread($stream, self::READ_CHUNK_SIZE);

        if ($chunk === false) {
            $this->close();

            throw new TransportException('Failed to read from connection');
        }

        if ($chunk !== '') {
            if ($this->bufferOffset === 0 && $this->buffer === '') {
                $this->buffer = $chunk;
            } elseif ($this->bufferOffset >= strlen($this->buffer)) {
                $this->buffer = $chunk;
                $this->bufferOffset = 0;
            } else {
                if ($this->bufferOffset > 0) {
                    $this->buffer = substr($this->buffer, $this->bufferOffset);
                    $this->bufferOffset = 0;
                }

                $this->buffer .= $chunk;
            }

            $this->bytesRead += strlen($chunk);

            return;
        }

        if (streamIsEof($stream)) {
            $this->eof = true;
        }
    }

    private function fill(?int $deadline, string $message = 'Read timed out'): bool
    {
        while (true) {
            if ($this->closed || $this->eof) {
                return false;
            }

            $stream = $this->stream;

            if (!is_resource($stream)) {
                $this->closed = true;
                $this->eof = true;

                return false;
            }

            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
            $chunk = @fread($stream, self::READ_CHUNK_SIZE);

            if ($chunk === false) {
                $this->close();

                throw new TransportException('Failed to read from connection');
            }

            if ($chunk !== '') {
                if ($this->bufferOffset === 0 && $this->buffer === '') {
                    $this->buffer = $chunk;
                } elseif ($this->bufferOffset >= strlen($this->buffer)) {
                    $this->buffer = $chunk;
                    $this->bufferOffset = 0;
                } else {
                    if ($this->bufferOffset > 0) {
                        $this->buffer = substr($this->buffer, $this->bufferOffset);
                        $this->bufferOffset = 0;
                    }

                    $this->buffer .= $chunk;
                }

                $this->bytesRead += strlen($chunk);

                return true;
            }

            if (streamIsEof($stream)) {
                $this->eof = true;

                return false;
            }

            $this->waitReadable($deadline, $message);
        }
    }

    /**
     * @param resource $stream
     */
    private static function enableTls(mixed $stream, ?int $deadline): void
    {
        while (true) {
            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
            $result = @stream_socket_enable_crypto($stream, true, TlsConfig::cryptoMethod());

            if ($result === true) {
                return;
            }

            if ($result === false) {
                throw new TransportException('TLS handshake failed');
            }

            Io::await(true, $stream, $deadline, 'TLS handshake timed out');
        }
    }

    private static function quietMixed(callable $operation): mixed
    {
        \set_error_handler(static function (): bool {
            return true;
        });

        try {
            return $operation();
        } finally {
            \restore_error_handler();
        }
    }
}
