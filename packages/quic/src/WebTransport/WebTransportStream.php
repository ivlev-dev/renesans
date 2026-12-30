<?php

declare(strict_types=1);

namespace Renesans\Quic\WebTransport;

use Renesans\Quic\Http3\Http3Connection;
use Renesans\Quic\Http3\Http3Exception;
use Renesans\Quic\WebTransport\WebTransportCapsule;

final class WebTransportStream
{
    private const int MAX_PENDING_EVENTS = 1024;
    private const int MAX_PENDING_BYTES = 1_048_576;

    /** @var list<callable(string, bool): void> */
    private array $dataCallbacks = [];

    /** @var list<array{0: string, 1: bool}> */
    private array $pendingEvents = [];

    private int $pendingBytes = 0;

    /** @var list<callable(?int, int): void> */
    private array $resetCallbacks = [];

    private bool $remoteFinished = false;

    private bool $reset = false;

    private ?int $resetErrorCode = null;

    private ?int $resetReliableSize = null;

    private int $bytesWritten = 0;

    public function __construct(
        private readonly Http3Connection $http3,
        public readonly int $streamId,
        public readonly int $sessionId,
        private readonly bool $canRead,
        private readonly bool $canWrite,
        private readonly ?WebTransportSession $session = null,
        private readonly int $headerLength = 0,
        private ?string $pendingHeader = null,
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
     * @param callable(?int, int): void $callback Receives application error code and reliable size.
     */
    public function onReset(callable $callback): self
    {
        $this->resetCallbacks[] = $callback;

        if ($this->reset) {
            $callback($this->resetErrorCode, $this->resetReliableSize ?? 0);
        }

        return $this;
    }

    public function markReset(?int $errorCode, int $reliableSize = 0): void
    {
        if ($this->reset) {
            return;
        }

        $this->reset = true;
        $this->resetErrorCode = $errorCode;
        $this->resetReliableSize = $reliableSize;
        $this->remoteFinished = true;

        foreach ($this->resetCallbacks as $callback) {
            $callback($errorCode, $reliableSize);
        }

        $this->resetCallbacks = [];
    }

    public function reliableSize(): int
    {
        return $this->headerLength + $this->bytesWritten;
    }

    /**
     * @param callable(string, bool): void $callback
     */
    public function onData(callable $callback): self
    {
        $this->dataCallbacks[] = $callback;

        if ($this->pendingEvents !== []) {
            $events = $this->pendingEvents;
            $this->pendingEvents = [];
            $this->pendingBytes = 0;

            foreach ($events as [$data, $fin]) {
                $callback($data, $fin);
            }
        }

        return $this;
    }

    public function write(string $data, bool $fin = false): void
    {
        if (!$this->canWrite) {
            throw new Http3Exception('Cannot write to a peer-initiated unidirectional WebTransport stream');
        }

        if ($this->session?->isClosed() === true) {
            throw new Http3Exception('WebTransport session is closed');
        }

        $length = \strlen($data);

        if ($length !== 0) {
            $this->session?->beforeSendData($length);
        }

        $this->bytesWritten += $length;

        if ($this->pendingHeader !== null) {
            $data = $this->pendingHeader . $data;
            $this->pendingHeader = null;
        }

        $this->http3->writeStream($this->streamId, $data, $fin);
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

        if ($errorCode < 0 || $errorCode > WebTransportCapsule::MAX_APPLICATION_ERROR) {
            throw new Http3Exception('WebTransport application error code must be an unsigned 32-bit integer');
        }

        if ($this->session?->isClosed() === true) {
            throw new Http3Exception('WebTransport session is closed');
        }

        $reliableSize = $this->reliableSize();

        if ($this->pendingHeader !== null) {
            $this->http3->writeStream($this->streamId, $this->pendingHeader, false);
            $this->pendingHeader = null;
        }

        if ($this->session !== null) {
            $this->session->resetStream($this->streamId, $errorCode, $reliableSize);
        } else {
            $this->http3->resetWebTransportStream($this->sessionId, $this->streamId, $errorCode, $reliableSize);
        }
    }

    public function receive(string $data, bool $fin): void
    {
        if (!$this->canRead) {
            return;
        }

        if ($data === '' && !$fin) {
            return;
        }

        if ($fin) {
            $this->remoteFinished = true;
        }

        if ($this->dataCallbacks === []) {
            $length = \strlen($data);

            if (\count($this->pendingEvents) >= self::MAX_PENDING_EVENTS
                || $this->pendingBytes + $length > self::MAX_PENDING_BYTES
            ) {
                throw new Http3Exception('WebTransport stream buffer limit exceeded', 0, null, WebTransportCapsule::WT_BUFFERED_STREAM_REJECTED);
            }

            $this->pendingEvents[] = [$data, $fin];
            $this->pendingBytes += $length;

            return;
        }

        foreach ($this->dataCallbacks as $callback) {
            $callback($data, $fin);
        }
    }
}
