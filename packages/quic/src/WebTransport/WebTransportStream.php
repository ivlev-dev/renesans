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

    public function __construct(
        private readonly Http3Connection $http3,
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

        $this->http3->writeStream($this->streamId, $data, $fin);
    }

    public function finish(): void
    {
        $this->write('', true);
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
