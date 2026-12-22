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

    private bool $remoteFinished = false;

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

        if ($data !== '') {
            $this->session?->beforeSendData(\strlen($data));
        }

        $this->bytesWritten += \strlen($data);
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
