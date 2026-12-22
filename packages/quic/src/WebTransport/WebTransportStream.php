<?php

declare(strict_types=1);

namespace Renesans\Quic\WebTransport;

use Renesans\Quic\Http3\Http3Connection;
use Renesans\Quic\Http3\Http3Exception;

final class WebTransportStream
{
    /** @var list<callable(string, bool): void> */
    private array $dataCallbacks = [];

    /** @var list<array{0: string, 1: bool}> */
    private array $pendingEvents = [];

    /** @var list<callable(int, int): void> */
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

        foreach ($this->resetCallbacks as $callback) {
            $callback($errorCode, $reliableSize);
        }

        $this->resetCallbacks = [];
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

        $length = \strlen($data);

        if ($length !== 0) {
            $this->session?->beforeSendData($length);
        }

        $this->bytesWritten += $length;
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

        $reliableSize = $this->headerLength + $this->bytesWritten;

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
            $this->pendingEvents[] = [$data, $fin];

            return;
        }

        foreach ($this->dataCallbacks as $callback) {
            $callback($data, $fin);
        }
    }
}
