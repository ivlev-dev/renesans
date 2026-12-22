<?php

declare(strict_types=1);

namespace Renesans\Quic\WebTransport;

use Renesans\Quic\Http3\Http3Connection;
use Renesans\Quic\Http3\Http3Exception;
use Renesans\Quic\VarInt;

final class WebTransportSession
{
    private bool $established = false;

    private bool $closed = false;

    /** @var array<int, WebTransportStream> */
    private array $streams = [];

    /** @var list<callable(WebTransportStream): void> */
    private array $streamCallbacks = [];

    /** @var list<callable(string): void> */
    private array $datagramCallbacks = [];

    /** @var list<string> */
    private array $pendingDatagrams = [];

    /** @var list<callable(WebTransportSession): void> */
    private array $establishedCallbacks = [];

    /** @var list<callable(WebTransportSession): void> */
    private array $closedCallbacks = [];

    public function __construct(
        private readonly Http3Connection $http3,
        public readonly int $sessionId,
        public readonly bool $isServer,
    ) {
    }

    public function isEstablished(): bool
    {
        return $this->established;
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    /**
     * @param callable(WebTransportSession): void $callback
     */
    public function onEstablished(callable $callback): self
    {
        if ($this->established && !$this->closed) {
            $callback($this);

            return $this;
        }

        $this->establishedCallbacks[] = $callback;

        return $this;
    }

    /**
     * @param callable(WebTransportSession): void $callback
     */
    public function onClosed(callable $callback): self
    {
        if ($this->closed) {
            $callback($this);

            return $this;
        }

        $this->closedCallbacks[] = $callback;

        return $this;
    }

    /**
     * @param callable(WebTransportStream): void $callback
     */
    public function onStream(callable $callback): self
    {
        $this->streamCallbacks[] = $callback;

        return $this;
    }

    /**
     * @param callable(string): void $callback
     */
    public function onDatagram(callable $callback): self
    {
        $this->datagramCallbacks[] = $callback;

        if ($this->pendingDatagrams !== []) {
            $datagrams = $this->pendingDatagrams;
            $this->pendingDatagrams = [];

            foreach ($datagrams as $datagram) {
                $callback($datagram);
            }
        }

        return $this;
    }

    public function markEstablished(): void
    {
        if ($this->established || $this->closed) {
            return;
        }

        $this->established = true;

        foreach ($this->establishedCallbacks as $callback) {
            $callback($this);
        }

        $this->establishedCallbacks = [];
    }

    public function markRejected(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;
        $this->http3->unregisterWebTransportSession($this->sessionId);

        foreach ($this->closedCallbacks as $callback) {
            $callback($this);
        }

        $this->closedCallbacks = [];
    }

    public function markRemoteClosed(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;
        $this->http3->unregisterWebTransportSession($this->sessionId);

        foreach ($this->closedCallbacks as $callback) {
            $callback($this);
        }

        $this->closedCallbacks = [];
    }

    public function openBidirectionalStream(): WebTransportStream
    {
        $this->assertOpen();
        $streamId = $this->http3->openBidirectionalStream();
        $this->http3->registerWebTransportStream($this->sessionId, $streamId);
        $this->http3->writeStream(
            $streamId,
            VarInt::encode(0x41) . VarInt::encode($this->sessionId),
            false,
        );
        $stream = new WebTransportStream($this->http3, $streamId, $this->sessionId, true, true);
        $this->streams[$streamId] = $stream;

        return $stream;
    }

    public function openUnidirectionalStream(): WebTransportStream
    {
        $this->assertOpen();
        $streamId = $this->http3->openUnidirectionalStream();
        $this->http3->registerWebTransportStream($this->sessionId, $streamId);
        $this->http3->writeStream(
            $streamId,
            VarInt::encode(0x54) . VarInt::encode($this->sessionId),
            false,
        );
        $stream = new WebTransportStream($this->http3, $streamId, $this->sessionId, false, true);
        $this->streams[$streamId] = $stream;

        return $stream;
    }

    public function sendDatagram(string $payload): void
    {
        $this->assertOpen();
        $this->http3->sendWebTransportDatagram($this->sessionId, $payload);
    }

    public function acceptRemoteStream(int $streamId, bool $bidirectional, string $data, bool $fin): void
    {
        if ($this->closed) {
            throw new Http3Exception('WebTransport session is closed');
        }

        $stream = new WebTransportStream(
            $this->http3,
            $streamId,
            $this->sessionId,
            true,
            $bidirectional,
        );
        $this->streams[$streamId] = $stream;
        $this->http3->registerWebTransportStream($this->sessionId, $streamId);

        foreach ($this->streamCallbacks as $callback) {
            $callback($stream);
        }

        $stream->receive($data, $fin);
    }

    public function receiveStreamData(int $streamId, string $data, bool $fin): void
    {
        $stream = $this->streams[$streamId] ?? null;

        if ($stream === null) {
            throw new Http3Exception('Unknown WebTransport stream: ' . $streamId);
        }

        $stream->receive($data, $fin);
    }

    public function deliverDatagram(string $payload): void
    {
        if ($this->closed) {
            return;
        }

        if (!$this->established) {
            $this->pendingDatagrams[] = $payload;

            return;
        }

        if ($this->datagramCallbacks === []) {
            $this->pendingDatagrams[] = $payload;

            return;
        }

        foreach ($this->datagramCallbacks as $callback) {
            $callback($payload);
        }
    }

    public function close(int $errorCode = 0, string $reason = ''): void
    {
        if ($this->closed) {
            return;
        }

        $reasonBytes = \substr($reason, 0, 1024);
        $capsulePayload = \pack('N', $errorCode) . $reasonBytes;
        $capsule = VarInt::encode(0x2843)
            . VarInt::encode(\strlen($capsulePayload))
            . $capsulePayload;
        $frame = \Renesans\Quic\Http3\Http3FrameCodec::encodeFrame(
            \Renesans\Quic\Http3\Http3FrameType::DATA,
            $capsule,
        );
        $this->http3->writeStream($this->sessionId, $frame, false);
        $this->http3->finishStream($this->sessionId);
        $this->markRemoteClosed();
    }

    private function assertOpen(): void
    {
        if ($this->closed) {
            throw new Http3Exception('WebTransport session is closed');
        }

        if (!$this->established) {
            throw new Http3Exception('WebTransport session is not established');
        }
    }
}
