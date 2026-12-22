<?php

declare(strict_types=1);

namespace Renesans\Server;

use Renesans\Coroutine\CancellationSource;
use Renesans\Coroutine\CancellationToken;
use Renesans\Coroutine\Coroutine;
use Renesans\Coroutine\Mutex;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\StreamWatcher;
use Renesans\EventLoop\Timer;
use Renesans\Server\Exception\ConnectionClosedException;
use Renesans\Server\Exception\LimitExceededException;
use Renesans\Server\Exception\TimeoutException;

final class Connection
{
    private const WRITE_CHUNK_SIZE = 65536;

    /** @var resource|null */
    private mixed $stream;

    private bool $closed = false;

    private bool $readEof = false;

    private string $readBuffer = '';

    private readonly CancellationSource $closeSource;

    private readonly CancellationToken $closeToken;

    private readonly Mutex $writeMutex;

    private ?StreamWatcher $streamWatcher = null;

    private string $watcherMode = '';

    private bool $readPaused = false;

    private ?Coroutine $readWaiter = null;

    private ?Timer $readTimer = null;

    private ?Coroutine $writeWaiter = null;

    private ?Timer $writeTimer = null;

    private int $readBufferLimit;

    private readonly int $readChunkSize;

    private readonly int $socketReadChunkSize;

    private readonly \Closure $readCancelCallback;

    private readonly \Closure $writeCancelCallback;

    private bool $skipNextSocketRead = false;

    /**
     * @internal
     * @param resource $stream
     */
    public function __construct(
        private readonly int $id,
        mixed $stream,
        private readonly string $remoteAddress,
        private readonly string $localAddress,
        private readonly ServerOptions $options,
        private readonly EventLoop $loop,
        private readonly bool $tls = false,
        private readonly ?string $tlsProtocol = null,
        private readonly ?string $tlsAlpnProtocol = null,
        private readonly ?string $tlsCipher = null,
    ) {
        if (!\is_resource($stream)) {
            throw new \InvalidArgumentException('Stream must be a valid resource');
        }

        $this->stream = $stream;
        $this->closeSource = new CancellationSource();
        $this->closeToken = $this->closeSource->getToken();
        $this->writeMutex = new Mutex();
        $this->readChunkSize = $options->readChunkSize;
        $this->socketReadChunkSize = \max(1, $options->readChunkSize);
        $this->readBufferLimit = \max(1_048_576, $options->readChunkSize * 4);
        $this->readCancelCallback = $this->cancelReadWait(...);
        $this->writeCancelCallback = $this->cancelWriteWait(...);
        $this->refreshWatcher();
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getRemoteAddress(): string
    {
        return $this->remoteAddress;
    }

    public function getLocalAddress(): string
    {
        return $this->localAddress;
    }

    public function getOptions(): ServerOptions
    {
        return $this->options;
    }

    /**
     * @return resource|null
     */
    public function getStream(): mixed
    {
        return $this->stream;
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    public function isReadEof(): bool
    {
        return $this->readEof;
    }

    public function isTls(): bool
    {
        return $this->tls;
    }

    public function getTlsProtocol(): ?string
    {
        return $this->tlsProtocol;
    }

    public function getTlsAlpnProtocol(): ?string
    {
        return $this->tlsAlpnProtocol;
    }

    public function getTlsCipher(): ?string
    {
        return $this->tlsCipher;
    }

    public function read(int $maxLength = 0, ?float $timeout = null): string
    {
        if ($maxLength < 0) {
            throw new \InvalidArgumentException('Max length must not be negative');
        }

        $limit = $maxLength === 0 ? $this->readChunkSize : $maxLength;

        if ($this->closed) {
            $this->throwIfClosed();
        }

        if ($this->readBuffer !== '') {
            return $this->takeFromBuffer($limit);
        }

        if ($this->readEof) {
            return '';
        }

        $seconds = $timeout ?? $this->effectiveReadTimeout();
        $deadline = $seconds === 0.0 ? null : $this->computeDeadline($seconds, 0.0);

        while ($this->readBuffer === '' && !$this->readEof) {
            if ($this->skipNextSocketRead) {
                $this->skipNextSocketRead = false;
            } else {
                $this->tryReadSocket();
            }

            if ($this->readBuffer !== '' || $this->readEof) {
                break;
            }

            $this->waitForData($deadline, 'Read timed out');
        }

        if ($this->readBuffer === '') {
            return '';
        }

        return $this->takeFromBuffer($limit);
    }

    public function readExactly(int $length, ?float $timeout = null): string
    {
        if ($length < 0) {
            throw new \InvalidArgumentException('Length must not be negative');
        }

        $this->throwIfClosed();

        if ($length === 0) {
            return '';
        }

        $deadline = $this->resolveDeadline($timeout, $this->effectiveReadTimeout());

        while (\strlen($this->readBuffer) < $length) {
            $this->loadData();

            if (\strlen($this->readBuffer) >= $length) {
                break;
            }

            if ($this->readEof) {
                throw new ConnectionClosedException('Connection closed before reading requested length');
            }

            $this->waitForData($deadline, 'Read timed out');
        }

        $result = \substr($this->readBuffer, 0, $length);
        $this->readBuffer = \substr($this->readBuffer, $length);
        $this->resumeReadWatcherIfNeeded();

        return $result;
    }

    public function readLine(int $maxLength = 8192, ?float $timeout = null): ?string
    {
        if ($maxLength < 1) {
            throw new \InvalidArgumentException('Max length must be at least 1');
        }

        $this->throwIfClosed();
        $deadline = $this->resolveDeadline($timeout, $this->effectiveReadTimeout());
        $searchFrom = 0;

        while (true) {
            $position = \strpos($this->readBuffer, "\n", $searchFrom);

            if ($position !== false) {
                $lineLength = $position + 1;

                if ($lineLength > $maxLength) {
                    throw new LimitExceededException('Line length limit exceeded');
                }

                $line = \substr($this->readBuffer, 0, $lineLength);
                $this->readBuffer = \substr($this->readBuffer, $lineLength);
                $this->resumeReadWatcherIfNeeded();

                return $line;
            }

            $bufferLength = \strlen($this->readBuffer);

            if ($bufferLength > $maxLength) {
                throw new LimitExceededException('Line length limit exceeded');
            }

            if ($this->readEof) {
                if ($this->readBuffer === '') {
                    return null;
                }

                $line = $this->readBuffer;
                $this->readBuffer = '';
                $this->resumeReadWatcherIfNeeded();

                return $line;
            }

            $searchFrom = $bufferLength;
            $this->loadData();

            if (\strlen($this->readBuffer) > $bufferLength || $this->readEof) {
                continue;
            }

            $this->waitForData($deadline, 'Read timed out');
        }
    }

    public function write(string $data, ?float $timeout = null): void
    {
        $this->throwIfClosed();

        if ($data === '') {
            return;
        }

        $mutex = $this->writeMutex;
        $total = \strlen($data);
        $offset = 0;

        if ($total <= self::WRITE_CHUNK_SIZE && !$mutex->isLocked()) {
            $stream = $this->stream;

            if ($stream === null) {
                throw new ConnectionClosedException('Connection is closed');
            }

            // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
            $written = @\fwrite($stream, $data);

            if ($written === false) {
                $this->close();

                throw new ConnectionClosedException('Failed to write to connection');
            }

            if ($written === $total) {
                return;
            }

            if ($written > 0) {
                $offset = $written;
            }

            if ($offset === 0 && \feof($stream)) {
                $this->close();

                throw new ConnectionClosedException('Connection closed by peer');
            }

            $mutex->lock();
        } elseif ($mutex->isLocked()) {
            try {
                $mutex->lock($this->closeToken);
            } catch (\Throwable $error) {
                if ($this->closed) {
                    throw new ConnectionClosedException('Connection is closed', 0, $error);
                }

                throw $error;
            }
        } else {
            $mutex->lock();
        }

        try {
            $this->throwIfClosed();
            $deadline = $this->computeDeadline($timeout, $this->effectiveWriteTimeout());

            while ($offset < $total) {
                $this->throwIfClosed();
                $stream = $this->stream;

                if ($stream === null) {
                    throw new ConnectionClosedException('Connection is closed');
                }

                $chunk = $offset === 0 && $total <= self::WRITE_CHUNK_SIZE
                    ? $data
                    : \substr($data, $offset, self::WRITE_CHUNK_SIZE);
                // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
                $written = @\fwrite($stream, $chunk);

                if ($written === false) {
                    $this->close();

                    throw new ConnectionClosedException('Failed to write to connection');
                }

                if ($written > 0) {
                    $offset += $written;

                    continue;
                }

                if (\feof($stream)) {
                    $this->close();

                    throw new ConnectionClosedException('Connection closed by peer');
                }

                $this->awaitWritable($deadline, 'Write timed out');
            }
        } finally {
            try {
                $mutex->unlock();
            } catch (\LogicException) {
                // Best-effort mutex unlock; the mutex may already be released.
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
        $readWaiter = $this->readWaiter;
        $this->readWaiter = null;
        $readTimer = $this->readTimer;
        $this->readTimer = null;
        $writeWaiter = $this->writeWaiter;
        $this->writeWaiter = null;
        $writeTimer = $this->writeTimer;
        $this->writeTimer = null;

        $this->cancelWatcher();

        if ($readTimer !== null) {
            $readTimer->cancel();
        }

        if ($writeTimer !== null) {
            $writeTimer->cancel();
        }

        if ($readWaiter !== null) {
            $readWaiter->resumeWithError(new ConnectionClosedException('Connection is closed'));
        }

        if ($writeWaiter !== null) {
            $writeWaiter->resumeWithError(new ConnectionClosedException('Connection is closed'));
        }

        try {
            $this->closeSource->cancel(new ConnectionClosedException('Connection is closed'));
        } finally {
            if (\is_resource($stream)) {
                \fclose($stream);
            }
        }
    }

    private function takeFromBuffer(int $limit): string
    {
        $length = \strlen($this->readBuffer);

        if ($length <= $limit) {
            $data = $this->readBuffer;
            $this->readBuffer = '';
        } else {
            $data = \substr($this->readBuffer, 0, $limit);
            $this->readBuffer = \substr($this->readBuffer, $limit);
        }

        if ($this->readPaused) {
            $this->resumeReadWatcherIfNeeded();
        }

        return $data;
    }

    private function handleReadable(mixed $stream, StreamWatcher $watcher): void
    {
        if ($this->closed) {
            return;
        }

        $this->tryReadSocket();

        if (!$this->readEof && \strlen($this->readBuffer) >= $this->readBufferLimit) {
            $this->pauseReadWatcher();
        }

        $this->resumeReadWaiter();
    }

    private function handleWritable(mixed $stream, StreamWatcher $watcher): void
    {
        if ($this->closed) {
            return;
        }

        $waiter = $this->writeWaiter;

        if ($waiter === null) {
            return;
        }

        $this->writeWaiter = null;
        $timer = $this->writeTimer;
        $this->writeTimer = null;

        if ($timer !== null) {
            $timer->cancel();
        }

        $this->refreshWatcher();
        $waiter->resume(null);
    }

    private function loadData(): void
    {
        if ($this->skipNextSocketRead) {
            $this->skipNextSocketRead = false;

            return;
        }

        $this->tryReadSocket();
    }

    private function tryReadSocket(): void
    {
        if ($this->closed || $this->readEof) {
            return;
        }

        $stream = $this->stream;

        if ($stream === null) {
            return;
        }

        // Stream I/O may fail or the peer may close concurrently; warnings suppressed, result handled explicitly.
        $chunk = @\fread($stream, $this->socketReadChunkSize);

        if ($chunk === false) {
            $this->readEof = true;
            $this->refreshWatcher();

            return;
        }

        if ($chunk !== '') {
            $this->readBuffer .= $chunk;

            return;
        }

        if (\feof($stream)) {
            $this->readEof = true;
            $this->refreshWatcher();
        }
    }

    private function waitForData(?int $deadline, string $timeoutMessage): void
    {
        $this->throwIfClosed();

        if ($this->readEof) {
            return;
        }

        $current = Coroutine::getCurrent();

        if ($current === null) {
            throw new \LogicException('Operation must be called inside a coroutine');
        }

        if ($this->readWaiter !== null) {
            throw new \LogicException('Concurrent reads are not supported');
        }

        $timer = null;

        if ($deadline !== null) {
            $remaining = $deadline - \hrtime(true);

            if ($remaining <= 0) {
                throw new TimeoutException($timeoutMessage);
            }

            $timer = $this->loop->delay($remaining / 1_000_000_000, function () use ($current, $timeoutMessage): void {
                if ($this->readWaiter !== $current) {
                    return;
                }

                $this->readWaiter = null;
                $timer = $this->readTimer;
                $this->readTimer = null;

                if ($timer !== null) {
                    $timer->cancel();
                }

                $current->resumeWithError(new TimeoutException($timeoutMessage));
            });
        }

        $this->readWaiter = $current;
        $this->readTimer = $timer;

        try {
            Coroutine::suspend($this->readCancelCallback);
        } finally {
            if ($this->readWaiter === $current) {
                $this->readWaiter = null;
            }

            $timer = $this->readTimer;
            $this->readTimer = null;

            if ($timer !== null) {
                $timer->cancel();
            }
        }

        if ($this->closedWithEmptyBuffer()) {
            throw new ConnectionClosedException('Connection is closed');
        }
    }

    private function closedWithEmptyBuffer(): bool
    {
        return $this->closed && $this->readBuffer === '' && !$this->readEof;
    }

    private function resumeReadWaiter(): void
    {
        $waiter = $this->readWaiter;

        if ($waiter === null) {
            return;
        }

        $this->readWaiter = null;
        $timer = $this->readTimer;
        $this->readTimer = null;
        $this->skipNextSocketRead = true;

        if ($timer !== null) {
            $timer->cancel();
        }

        if (Coroutine::getCurrent() === null) {
            $waiter->resumeDirect(null);
        } else {
            $waiter->resume(null);
        }
    }

    private function cancelReadWait(): void
    {
        $this->readWaiter = null;
        $timer = $this->readTimer;
        $this->readTimer = null;

        if ($timer !== null) {
            $timer->cancel();
        }
    }

    private function cancelWriteWait(): void
    {
        $this->writeWaiter = null;
        $timer = $this->writeTimer;
        $this->writeTimer = null;

        if ($timer !== null) {
            $timer->cancel();
        }

        $this->refreshWatcher();
    }

    private function refreshWatcher(): void
    {
        $needsRead = !$this->closed && !$this->readEof && !$this->readPaused && $this->stream !== null;
        $needsWrite = !$this->closed && $this->writeWaiter !== null && $this->stream !== null;
        $mode = ($needsRead ? 'r' : '') . ($needsWrite ? 'w' : '');

        if ($mode === $this->watcherMode
            && ($mode === '' || ($this->streamWatcher !== null && $this->streamWatcher->isActive()))
        ) {
            return;
        }

        $this->cancelWatcher();

        if ($mode === '') {
            return;
        }

        $stream = $this->stream;

        if (!\is_resource($stream)) {
            return;
        }

        $this->watcherMode = $mode;
        $this->streamWatcher = match ($mode) {
            'r' => $this->loop->onReadable($stream, $this->handleReadable(...)),
            'w' => $this->loop->onWritable($stream, $this->handleWritable(...)),
            default => $this->loop->onStream($stream, $this->handleReadable(...), $this->handleWritable(...)),
        };
    }

    private function cancelWatcher(): void
    {
        $watcher = $this->streamWatcher;
        $this->streamWatcher = null;
        $this->watcherMode = '';

        if ($watcher !== null && $watcher->isActive()) {
            $watcher->cancel();
        }
    }

    private function pauseReadWatcher(): void
    {
        if ($this->readPaused) {
            return;
        }

        $this->readPaused = true;
        $this->refreshWatcher();
    }

    private function resumeReadWatcherIfNeeded(): void
    {
        if (!$this->readPaused) {
            return;
        }

        if (\strlen($this->readBuffer) >= $this->readBufferLimit) {
            return;
        }

        $this->readPaused = false;
        $this->refreshWatcher();
    }

    private function awaitWritable(?int $deadline, string $timeoutMessage): void
    {
        $this->throwIfClosed();

        if ($this->stream === null) {
            throw new ConnectionClosedException('Connection is closed');
        }

        $current = Coroutine::getCurrent();

        if ($current === null) {
            throw new \LogicException('Operation must be called inside a coroutine');
        }

        if ($this->writeWaiter !== null) {
            throw new \LogicException('Concurrent writes are not supported');
        }

        $timer = null;

        if ($deadline !== null) {
            $remaining = $deadline - \hrtime(true);

            if ($remaining <= 0) {
                throw new TimeoutException($timeoutMessage);
            }

            $timer = $this->loop->delay(
                $remaining / 1_000_000_000,
                function () use ($current, $timeoutMessage): void {
                    if ($this->writeWaiter !== $current) {
                        return;
                    }

                    $this->writeWaiter = null;
                    $timer = $this->writeTimer;
                    $this->writeTimer = null;

                    if ($timer !== null) {
                        $timer->cancel();
                    }

                    $this->refreshWatcher();
                    $current->resumeWithError(new TimeoutException($timeoutMessage));
                },
            );
        }

        $this->writeWaiter = $current;
        $this->writeTimer = $timer;
        $this->refreshWatcher();

        try {
            Coroutine::suspend($this->writeCancelCallback);
        } finally {
            if ($this->writeWaiter === $current) {
                $this->writeWaiter = null;
            }

            $timer = $this->writeTimer;
            $this->writeTimer = null;

            if ($timer !== null) {
                $timer->cancel();
            }

            $this->refreshWatcher();
        }

        $this->throwIfClosed();
    }

    private function effectiveReadTimeout(): float
    {
        return self::smallestPositive($this->options->readTimeout, $this->options->idleTimeout);
    }

    private function effectiveWriteTimeout(): float
    {
        return self::smallestPositive($this->options->writeTimeout, $this->options->idleTimeout);
    }

    private static function smallestPositive(float $primary, float $fallback): float
    {
        if ($primary > 0.0 && $fallback > 0.0) {
            return \min($primary, $fallback);
        }

        return $primary > 0.0 ? $primary : $fallback;
    }

    private function resolveDeadline(?float $timeout, float $defaultTimeout): ?int
    {
        $seconds = $timeout ?? $defaultTimeout;

        if ($seconds === 0.0) {
            return null;
        }

        return $this->computeDeadline($seconds, 0.0);
    }

    private function computeDeadline(?float $timeout, float $defaultTimeout): ?int
    {
        $seconds = $timeout ?? $defaultTimeout;

        if (!\is_finite($seconds) || $seconds < 0.0) {
            throw new \InvalidArgumentException('Timeout must be a finite non-negative number');
        }

        if ($seconds === 0.0) {
            return null;
        }

        return \hrtime(true) + (int) ($seconds * 1_000_000_000);
    }

    private function throwIfClosed(?\Throwable $previous = null): void
    {
        if ($this->closed) {
            throw new ConnectionClosedException('Connection is closed', 0, $previous);
        }
    }
}
