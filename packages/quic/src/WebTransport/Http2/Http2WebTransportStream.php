<?php

declare(strict_types=1);

namespace Renesans\Quic\WebTransport\Http2;

use Renesans\Quic\Http3\Http3Exception;

final class Http2WebTransportStream
{
    public const int MAX_PENDING_BYTES = 1_048_576;

    public const int MAX_PENDING_EVENTS = 1024;

    /** @var list<callable(string, bool): void> */
    private array $dataCallbacks = [];

    /** @var list<array{0: string, 1: bool}> */
    private array $pendingEvents = [];

    private int $pendingBytes = 0;

    /** @var list<callable(int, int): void> */
    private array $resetCallbacks = [];

    private bool $remoteFinished = false;

    private bool $reset = false;

    private ?int $resetErrorCode = null;

    private ?int $resetReliableSize = null;

    private int $bytesWritten = 0;

    public function __construct(
        private readonly Http2WebTransportSession $session,
        public readonly int $streamId,
        public readonly int $sessionId,
        private readonly bool $canRead,
        private readonly bool $canWrite,
    ) {
    }

    public function id(): int
    {
        return $this->streamId;
    }

    public function canRead(): bool
    {
        return $this->canRead;
    }

    public function canWrite(): bool
    {
        return $this->canWrite;
    }

    public function isRemoteFinished(): bool
    {
        return $this->remoteFinished;
    }

    public function isReset(): bool
    {
        return $this->reset;
    }

    public function resetErrorCode(): ?int
    {
        return $this->resetErrorCode;
    }

    public function resetReliableSize(): ?int
    {
        return $this->resetReliableSize;
    }

    /**
     * @param callable(int, int): void $callback Receives error code and reliable size.
     */
    public function onReset(callable $callback): self
    {
        $this->resetCallbacks[] = $callback;

        if ($this->reset) {
            $callback($this->resetErrorCode ?? 0, $this->resetReliableSize ?? 0);
        }

        return $this;
    }

    public function markReset(int $errorCode, int $reliableSize = 0): void
    {
        if ($this->reset) {
            return;
        }

        $this->reset = true;
        $this->resetErrorCode = $errorCode;
        $this->resetReliableSize = $reliableSize;
        $this->remoteFinished = true;
        $this->discardPendingEvents();

        foreach ($this->resetCallbacks as $callback) {
            $callback($errorCode, $reliableSize);
        }

        $this->resetCallbacks = [];
    }

    /**
     * @internal Releases flow-control credit held by queued data when the
     *           stream is discarded (reset or session close).
     */
    public function discardPendingEvents(): void
    {
        if ($this->pendingEvents === [] && $this->pendingBytes === 0) {
            return;
        }

        $bytes = $this->pendingBytes;
        $this->pendingEvents = [];
        $this->pendingBytes = 0;

        if ($bytes > 0) {
            $this->session->releaseStreamCredit($this->streamId, $bytes);
        }
    }

    /**
     * @param callable(string, bool): void $callback
     */
    public function onData(callable $callback): self
    {
        $this->dataCallbacks[] = $callback;

        if ($this->pendingEvents !== []) {
            $events = $this->pendingEvents;
            $bytes = $this->pendingBytes;
            $this->pendingEvents = [];
            $this->pendingBytes = 0;

            try {
                foreach ($events as [$data, $fin]) {
                    $callback($data, $fin);
                }
            } finally {
                if ($bytes > 0) {
                    $this->session->releaseStreamCredit($this->streamId, $bytes);
                }
            }
        }

        return $this;
    }

    public function write(string $data, bool $fin = false): void
    {
        if (!$this->canWrite) {
            throw new Http3Exception('Cannot write to a peer-initiated read-only WebTransport stream');
        }

        if ($data !== '') {
            $this->session->beforeSendData(\strlen($data));
        }

        $this->bytesWritten += \strlen($data);
        $this->session->sendStreamData($this->streamId, $data, $fin);
    }

    public function finish(): void
    {
        $this->write('', true);
    }

    public function reset(int $errorCode = 0): void
    {
        if (!$this->canWrite) {
            throw new Http3Exception('Cannot reset a read-only WebTransport stream');
        }

        $this->session->resetStream($this->streamId, $errorCode, $this->bytesWritten);
    }

    /**
     * @return bool True when the data was delivered synchronously, false when
     *              it was queued in the bounded pending buffer.
     */
    public function receive(string $data, bool $fin): bool
    {
        if (!$this->canRead) {
            return true;
        }

        if ($data === '' && !$fin) {
            return true;
        }

        if ($this->dataCallbacks === []) {
            $bytes = \strlen($data);

            if (
                $this->pendingBytes + $bytes > self::MAX_PENDING_BYTES
                || \count($this->pendingEvents) >= self::MAX_PENDING_EVENTS
            ) {
                throw new Http3Exception('WebTransport stream pending buffer limit exceeded');
            }

            if ($fin) {
                $this->remoteFinished = true;
            }

            $this->pendingEvents[] = [$data, $fin];
            $this->pendingBytes += $bytes;

            return false;
        }

        if ($fin) {
            $this->remoteFinished = true;
        }

        foreach ($this->dataCallbacks as $callback) {
            $callback($data, $fin);
        }

        return true;
    }
}
