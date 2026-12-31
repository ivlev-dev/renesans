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
use Renesans\Server\Internal\BufferBudget;

use function Renesans\Coroutine\streamIsEof;

final class Connection
{
    private const WRITE_CHUNK_SIZE = 65536;

    /** @var resource|null */
    private mixed $stream;

    private bool $closed = false;

    private bool $readEof = false;

    private string $readBuffer = '';

    private int $readOffset = 0;

    private readonly CancellationSource $closeSource;

    private readonly CancellationToken $closeToken;

    private readonly Mutex $writeMutex;

    private ?StreamWatcher $streamWatcher = null;

    private string $watcherMode = '';

    private ?LimitExceededException $readFailure = null;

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

    private bool $readBusy = false;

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
        private readonly ?BufferBudget $bufferBudget = null,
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
        if (!$this->closed && !$this->readEof && !$this->readBusy && $this->stream !== null) {
            $this->tryReadSocket();
        }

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

        $this->throwIfClosedForRead();
        $this->beginRead();

        try {
            if ($this->bufferedLength() > 0) {
                return $this->takeFromBuffer($limit);
            }

            if ($this->readEof) {
                return '';
            }

            $deadline = $this->resolveDeadline($timeout, $this->effectiveReadTimeout());

            while ($this->bufferedLength() === 0 && !$this->readEof) {
                $this->throwIfClosedForRead();

                if ($this->skipNextSocketRead) {
                    $this->skipNextSocketRead = false;
                } else {
                    $this->tryReadSocket();
                }

                $this->throwIfClosedForRead();

                if ($this->bufferedLength() > 0 || $this->readEof) {
                    break;
                }

                $this->waitForData($deadline, 'Read timed out');
            }

            if ($this->bufferedLength() === 0) {
                return '';
            }

            return $this->takeFromBuffer($limit);
        } finally {
            $this->endRead();
        }
    }

    public function readExactly(int $length, ?float $timeout = null): string
    {
        if ($length < 0) {
            throw new \InvalidArgumentException('Length must not be negative');
        }

        $this->throwIfClosedForRead();

        if ($length === 0) {
            return '';
        }

        $this->beginRead();

        try {
            $deadline = $this->resolveDeadline($timeout, $this->effectiveReadTimeout());

            while ($this->bufferedLength() < $length) {
                $this->throwIfClosedForRead();
                $this->loadData();
                $this->throwIfClosedForRead();

                if ($this->bufferedLength() >= $length) {
                    break;
                }

                if ($this->readEof) {
                    throw new ConnectionClosedException('Connection closed before reading requested length');
                }

                $this->waitForData($deadline, 'Read timed out');
            }

            return $this->takeFromBuffer($length);
        } finally {
            $this->endRead();
        }
    }

    public function readLine(int $maxLength = 8192, ?float $timeout = null): ?string
    {
        if ($maxLength < 1) {
            throw new \InvalidArgumentException('Max length must be at least 1');
        }

        $this->throwIfClosedForRead();
        $this->beginRead();

        try {
            $deadline = $this->resolveDeadline($timeout, $this->effectiveReadTimeout());
            $searchFrom = 0;

            while (true) {
                $this->throwIfClosedForRead();
                $position = \strpos($this->readBuffer, "\n", $this->readOffset + $searchFrom);

                if ($position !== false) {
                    $lineLength = $position - $this->readOffset + 1;

                    if ($lineLength > $maxLength) {
                        throw new LimitExceededException('Line length limit exceeded');
                    }

                    return $this->takeFromBuffer($lineLength);
                }

                $bufferLength = $this->bufferedLength();

                if ($bufferLength > $maxLength) {
                    throw new LimitExceededException('Line length limit exceeded');
                }

                if ($this->readEof) {
                    if ($bufferLength === 0) {
                        return null;
                    }

                    return $this->takeFromBuffer($bufferLength);
                }

                $searchFrom = $bufferLength;
                $this->loadData();
                $this->throwIfClosedForRead();

                if ($this->bufferedLength() > $bufferLength || $this->readEof) {
                    continue;
                }

                $this->waitForData($deadline, 'Read timed out');
            }
        } finally {
            $this->endRead();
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
            } catch (\LogicException $error) {
                \error_log(sprintf('Swallowed %s: %s', $error::class, $error->getMessage()));
            }
        }
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;
        $this->clearBuffer();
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
            $readWaiter->resumeWithError($this->readFailure ?? new ConnectionClosedException('Connection is closed'));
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

    private function beginRead(): void
    {
        if ($this->readBusy) {
            throw new \LogicException('Concurrent reads are not supported');
        }

        $this->readBusy = true;
    }

    private function endRead(): void
    {
        $this->readBusy = false;
    }

    private function bufferedLength(): int
    {
        return \strlen($this->readBuffer) - $this->readOffset;
    }

    private function appendBuffer(string $chunk): void
    {
        $length = \strlen($chunk);
        if ($length === 0) {
            return;
        }

        if ($this->bufferBudget !== null && !$this->bufferBudget->reserve($length)) {
            $this->failRead(new LimitExceededException('Global read buffer limit exceeded'));

            return;
        }

        if ($this->readOffset > 0 && ($this->readOffset >= 4096 || $this->readOffset * 2 >= \strlen($this->readBuffer))) {
            $this->compactBuffer();
        }

        $this->readBuffer .= $chunk;
    }

    private function compactBuffer(): void
    {
        if ($this->readOffset === 0) {
            return;
        }

        if ($this->readOffset >= \strlen($this->readBuffer)) {
            $this->readBuffer = '';
            $this->readOffset = 0;

            return;
        }

        $this->readBuffer = \substr($this->readBuffer, $this->readOffset);
        $this->readOffset = 0;
    }

    private function clearBuffer(): void
    {
        $buffered = $this->bufferedLength();
        if ($buffered > 0 && $this->bufferBudget !== null) {
            $this->bufferBudget->release($buffered);
        }

        $this->readBuffer = '';
        $this->readOffset = 0;
    }

    private function takeFromBuffer(int $limit): string
    {
        $length = $this->bufferedLength();

        if ($length <= 0) {
            return '';
        }

        $take = $limit < $length ? $limit : $length;
        $data = \substr($this->readBuffer, $this->readOffset, $take);
        $this->readOffset += $take;

        if ($this->bufferBudget !== null) {
            $this->bufferBudget->release($take);
        }

        if ($this->readOffset >= \strlen($this->readBuffer)) {
            $this->readBuffer = '';
            $this->readOffset = 0;
        } elseif ($this->readOffset >= 4096 && $this->readOffset * 2 >= \strlen($this->readBuffer)) {
            $this->compactBuffer();
        }

        return $data;
    }

    private function handleReadable(mixed $stream, StreamWatcher $watcher): void
    {
        if ($this->closed) {
            return;
        }

        $this->tryReadSocket();

        if ($this->closed) {
            return;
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
            $this->appendBuffer($chunk);

            if ($this->closed) {
                return;
            }

            if ($this->bufferedLength() > $this->readBufferLimit) {
                $this->failRead(new LimitExceededException('Read buffer limit exceeded'));
            }

            return;
        }

        if (streamIsEof($stream)) {
            $this->readEof = true;
            $this->refreshWatcher();
        }
    }

    private function waitForData(?int $deadline, string $timeoutMessage): void
    {
        $this->throwIfClosedForRead();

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

                $this->refreshWatcher();
                $current->resumeWithError(new TimeoutException($timeoutMessage));
            });
        }

        $this->readWaiter = $current;
        $this->readTimer = $timer;
        $this->refreshWatcher();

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

            $this->refreshWatcher();
        }

        if ($this->closedWithEmptyBuffer()) {
            throw new ConnectionClosedException('Connection is closed');
        }
    }

    private function closedWithEmptyBuffer(): bool
    {
        return $this->closed && $this->bufferedLength() === 0 && !$this->readEof;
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

        $this->refreshWatcher();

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

        $this->refreshWatcher();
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
        $needsRead = !$this->closed && !$this->readEof && $this->readWaiter !== null && $this->stream !== null;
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
        return self::effectiveTimeout($this->options->readTimeout, $this->options->idleTimeout);
    }

    private function effectiveWriteTimeout(): float
    {
        return self::effectiveTimeout($this->options->writeTimeout, $this->options->idleTimeout);
    }

    private static function effectiveTimeout(float $primary, float $fallback): float
    {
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

    private function failRead(LimitExceededException $error): void
    {
        if ($this->closed) {
            return;
        }

        $this->readFailure = $error;
        $this->close();
    }

    private function throwIfClosedForRead(): void
    {
        if ($this->readFailure !== null) {
            throw $this->readFailure;
        }

        $this->throwIfClosed();
    }

    private function throwIfClosed(?\Throwable $previous = null): void
    {
        if ($this->closed) {
            throw new ConnectionClosedException('Connection is closed', 0, $previous);
        }
    }
}
