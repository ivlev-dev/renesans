<?php

declare(strict_types=1);

namespace Renesans\Quic\WebTransport;

use Renesans\Quic\Http3\Capsule;
use Renesans\Quic\Http3\CapsuleDecoder;
use Renesans\Quic\Http3\Http3Connection;
use Renesans\Quic\Http3\Http3Exception;
use Renesans\Quic\Http3\Http3Setting;
use Renesans\Quic\QuicException;
use Renesans\Quic\VarInt;

final class WebTransportSession
{
    public const string BLOCKED_DATA = 'data';
    public const string BLOCKED_STREAMS_BIDI = 'streams_bidi';
    public const string BLOCKED_STREAMS_UNI = 'streams_uni';

    private bool $established = false;

    private bool $closed = false;

    private bool $draining = false;

    private bool $closedByPeer = false;

    private ?int $closeErrorCode = null;

    private string $closeReason = '';

    private ?int $drainErrorCode = null;

    private string $drainReason = '';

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

    /** @var list<callable(WebTransportSession): void> */
    private array $drainCallbacks = [];

    /** @var list<callable(string, int): void> */
    private array $blockedCallbacks = [];

    /** @var list<array{0: string, 1: int}> */
    private array $pendingBlockedEvents = [];

    /** @var list<WebTransportStream> */
    private array $pendingIncomingStreams = [];

    /** @var array<int, array{0: int, 1: int}> Stream ID => [error code, reliable size]. */
    private array $pendingResets = [];

    private int $sendMaxData;

    private int $sendMaxStreamsBidi;

    private int $sendMaxStreamsUni;

    private int $sendDataSent = 0;

    private int $bidiStreamsOpened = 0;

    private int $uniStreamsOpened = 0;

    private ?int $blockedDataLimit = null;

    private ?int $blockedStreamsBidiLimit = null;

    private ?int $blockedStreamsUniLimit = null;

    private ?int $sentDataBlocked = null;

    private ?int $sentStreamsBlockedBidi = null;

    private ?int $sentStreamsBlockedUni = null;

    private ?CapsuleDecoder $capsuleDecoder = null;

    private ?string $bidiStreamHeader = null;

    private ?string $uniStreamHeader = null;

    public function __construct(
        private readonly Http3Connection $http3,
        public readonly int $sessionId,
        public readonly bool $isServer,
    ) {
        $peer = $http3->peerSettings();
        $this->sendMaxData = $peer[Http3Setting::WT_INITIAL_MAX_DATA] ?? 0;
        $this->sendMaxStreamsBidi = $peer[Http3Setting::WT_INITIAL_MAX_STREAMS_BIDI] ?? 0;
        $this->sendMaxStreamsUni = $peer[Http3Setting::WT_INITIAL_MAX_STREAMS_UNI] ?? 0;
    }

    public function isEstablished(): bool
    {
        return $this->established;
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    public function isDraining(): bool
    {
        return $this->draining;
    }

    public function isClosedByPeer(): bool
    {
        return $this->closedByPeer;
    }

    public function closeErrorCode(): ?int
    {
        return $this->closeErrorCode;
    }

    public function closeReason(): string
    {
        return $this->closeReason;
    }

    public function drainErrorCode(): ?int
    {
        return $this->drainErrorCode;
    }

    public function drainReason(): string
    {
        return $this->drainReason;
    }

    public function blockedDataLimit(): ?int
    {
        return $this->blockedDataLimit;
    }

    public function blockedStreamsBidiLimit(): ?int
    {
        return $this->blockedStreamsBidiLimit;
    }

    public function blockedStreamsUniLimit(): ?int
    {
        return $this->blockedStreamsUniLimit;
    }

    public function blockedStreamsLimit(bool $bidirectional): ?int
    {
        return $bidirectional ? $this->blockedStreamsBidiLimit : $this->blockedStreamsUniLimit;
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
     * @param callable(WebTransportSession): void $callback
     */
    public function onDraining(callable $callback): self
    {
        if ($this->draining) {
            $callback($this);

            return $this;
        }

        $this->drainCallbacks[] = $callback;

        return $this;
    }

    /**
     * @param callable(string, int): void $callback Receives blocked kind and limit.
     */
    public function onBlocked(callable $callback): self
    {
        $this->blockedCallbacks[] = $callback;

        if ($this->pendingBlockedEvents !== []) {
            $events = $this->pendingBlockedEvents;
            $this->pendingBlockedEvents = [];

            foreach ($events as [$kind, $limit]) {
                $callback($kind, $limit);
            }
        }

        return $this;
    }

    /**
     * @param callable(WebTransportStream): void $callback
     */
    public function onStream(callable $callback): self
    {
        $this->streamCallbacks[] = $callback;

        if ($this->pendingIncomingStreams !== []) {
            $streams = $this->pendingIncomingStreams;
            $this->pendingIncomingStreams = [];

            foreach ($streams as $stream) {
                $callback($stream);
            }
        }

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

        $this->finishClose(null, '', false);
    }

    public function markRemoteClosed(?int $errorCode = null, string $reason = ''): void
    {
        if ($this->closed) {
            return;
        }

        $this->finishClose($errorCode, $reason, true);
    }

    public function markRemoteDraining(?int $errorCode = null, string $reason = ''): void
    {
        $this->markDraining($errorCode, $reason);
    }

    public function drain(int $errorCode = 0, string $reason = ''): void
    {
        if ($this->closed || $this->draining) {
            return;
        }

        $this->assertErrorCode($errorCode);
        $reasonBytes = \substr($reason, 0, 1024);
        $hasMetadata = $errorCode !== 0 || $reasonBytes !== '';
        $payload = $hasMetadata ? \pack('N', $errorCode) . $reasonBytes : '';

        try {
            $this->http3->sendWebTransportCapsule($this->sessionId, WebTransportCapsule::DRAIN_SESSION, $payload);
        } catch (QuicException) {
            // The underlying QUIC stream may already be gone; still transition locally.
        }

        $this->markDraining($hasMetadata ? $errorCode : null, $hasMetadata ? $reasonBytes : '');
    }

    public function openBidirectionalStream(): WebTransportStream
    {
        $this->assertOpen();

        if ($this->bidiStreamsOpened >= $this->sendMaxStreamsBidi) {
            $this->sendStreamsBlocked(true);

            throw new Http3Exception('WebTransport bidirectional stream limit exceeded');
        }

        $header = $this->bidiStreamHeader ??= VarInt::encode(0x41) . VarInt::encode($this->sessionId);
        $streamId = $this->http3->openBidirectionalStream();
        $this->bidiStreamsOpened++;
        $this->http3->registerWebTransportStream($this->sessionId, $streamId);
        $this->http3->writeStream($streamId, $header, false);
        $stream = new WebTransportStream($this->http3, $streamId, $this->sessionId, true, true, $this, \strlen($header));
        $this->streams[$streamId] = $stream;

        return $stream;
    }

    public function openUnidirectionalStream(): WebTransportStream
    {
        $this->assertOpen();

        if ($this->uniStreamsOpened >= $this->sendMaxStreamsUni) {
            $this->sendStreamsBlocked(false);

            throw new Http3Exception('WebTransport unidirectional stream limit exceeded');
        }

        $header = $this->uniStreamHeader ??= VarInt::encode(0x54) . VarInt::encode($this->sessionId);
        $streamId = $this->http3->openUnidirectionalStream();
        $this->uniStreamsOpened++;
        $this->http3->registerWebTransportStream($this->sessionId, $streamId);
        $this->http3->writeStream($streamId, $header, false);
        $stream = new WebTransportStream($this->http3, $streamId, $this->sessionId, false, true, $this, \strlen($header));
        $this->streams[$streamId] = $stream;

        return $stream;
    }

    public function sendDatagram(string $payload): void
    {
        if ($this->closed) {
            throw new Http3Exception('WebTransport session is closed');
        }

        $this->http3->sendWebTransportDatagram($this->sessionId, $payload);
    }

    public function sendDataBlocked(?int $limit = null): void
    {
        if ($this->closed) {
            return;
        }

        $limit ??= $this->sendMaxData;

        if ($this->sentDataBlocked === $limit) {
            return;
        }

        $this->sentDataBlocked = $limit;

        try {
            $this->http3->sendWebTransportCapsule(
                $this->sessionId,
                WebTransportCapsule::DATA_BLOCKED,
                VarInt::encode($limit),
            );
        } catch (QuicException) {
            // Blocked feedback is best-effort; the limit exception is still raised by the caller.
        }
    }

    public function sendStreamsBlocked(bool $bidirectional, ?int $limit = null): void
    {
        if ($this->closed) {
            return;
        }

        $limit ??= $bidirectional ? $this->sendMaxStreamsBidi : $this->sendMaxStreamsUni;

        if ($bidirectional) {
            if ($this->sentStreamsBlockedBidi === $limit) {
                return;
            }

            $this->sentStreamsBlockedBidi = $limit;
            $type = WebTransportCapsule::STREAMS_BLOCKED_BIDI;
        } else {
            if ($this->sentStreamsBlockedUni === $limit) {
                return;
            }

            $this->sentStreamsBlockedUni = $limit;
            $type = WebTransportCapsule::STREAMS_BLOCKED_UNI;
        }

        try {
            $this->http3->sendWebTransportCapsule($this->sessionId, $type, VarInt::encode($limit));
        } catch (QuicException) {
            // Blocked feedback is best-effort; the limit exception is still raised by the caller.
        }
    }

    public function acceptRemoteStream(
        int $streamId,
        bool $bidirectional,
        string $data,
        bool $fin,
        ?int $headerLength = null,
    ): void {
        if ($this->closed) {
            throw new Http3Exception('WebTransport session is closed');
        }

        if ($headerLength === null) {
            $header = $bidirectional
                ? ($this->bidiStreamHeader ??= VarInt::encode(0x41) . VarInt::encode($this->sessionId))
                : ($this->uniStreamHeader ??= VarInt::encode(0x54) . VarInt::encode($this->sessionId));
            $headerLength = \strlen($header);
        }
        $stream = new WebTransportStream(
            $this->http3,
            $streamId,
            $this->sessionId,
            true,
            $bidirectional,
            $this,
            $headerLength,
        );
        $this->streams[$streamId] = $stream;
        $this->http3->registerWebTransportStream($this->sessionId, $streamId);

        if ($this->pendingResets !== [] && isset($this->pendingResets[$streamId])) {
            [$errorCode, $reliableSize] = $this->pendingResets[$streamId];
            unset($this->pendingResets[$streamId]);
            $stream->markReset($errorCode, $reliableSize);
        }

        if ($this->streamCallbacks === []) {
            $this->pendingIncomingStreams[] = $stream;
        } else {
            foreach ($this->streamCallbacks as $callback) {
                $callback($stream);
            }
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

    public function handleStreamReset(int $streamId, int $errorCode, int $reliableSize = 0): void
    {
        $stream = $this->streams[$streamId] ?? null;

        if ($stream === null) {
            $this->pendingResets[$streamId] = [$errorCode, $reliableSize];

            return;
        }

        $stream->markReset($errorCode, $reliableSize);
    }

    public function pollStreamResets(): void
    {
        $this->http3->pollStreamCancellations();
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

    public function grantMaxData(int $maxData): void
    {
        $this->http3->sendWebTransportCapsule(
            $this->sessionId,
            WebTransportCapsule::MAX_DATA,
            VarInt::encode($maxData),
        );
    }

    public function grantMaxStreams(bool $bidirectional, int $maxStreams): void
    {
        $this->http3->sendWebTransportCapsule(
            $this->sessionId,
            $bidirectional ? WebTransportCapsule::MAX_STREAMS_BIDI : WebTransportCapsule::MAX_STREAMS_UNI,
            VarInt::encode($maxStreams),
        );
    }

    public function handleCapsule(Capsule $capsule): void
    {
        $value = $capsule->value;
        $offset = 0;

        try {
            switch ($capsule->type) {
                case WebTransportCapsule::MAX_DATA:
                    $max = VarInt::decode($value, $offset);
                    $this->assertCapsuleEnd($offset, $value);

                    if ($max > $this->sendMaxData) {
                        $this->sendMaxData = $max;
                        $this->sentDataBlocked = null;
                    }
                    break;
                case WebTransportCapsule::MAX_STREAMS_BIDI:
                    $max = VarInt::decode($value, $offset);
                    $this->assertCapsuleEnd($offset, $value);

                    if ($max > $this->sendMaxStreamsBidi) {
                        $this->sendMaxStreamsBidi = $max;
                        $this->sentStreamsBlockedBidi = null;
                    }
                    break;
                case WebTransportCapsule::MAX_STREAMS_UNI:
                    $max = VarInt::decode($value, $offset);
                    $this->assertCapsuleEnd($offset, $value);

                    if ($max > $this->sendMaxStreamsUni) {
                        $this->sendMaxStreamsUni = $max;
                        $this->sentStreamsBlockedUni = null;
                    }
                    break;
                case WebTransportCapsule::DATA_BLOCKED:
                    $limit = VarInt::decode($value, $offset);
                    $this->assertCapsuleEnd($offset, $value);
                    $this->blockedDataLimit = $limit;
                    $this->emitBlocked(self::BLOCKED_DATA, $limit);
                    break;
                case WebTransportCapsule::STREAMS_BLOCKED_BIDI:
                    $limit = VarInt::decode($value, $offset);
                    $this->assertCapsuleEnd($offset, $value);
                    $this->blockedStreamsBidiLimit = $limit;
                    $this->emitBlocked(self::BLOCKED_STREAMS_BIDI, $limit);
                    break;
                case WebTransportCapsule::STREAMS_BLOCKED_UNI:
                    $limit = VarInt::decode($value, $offset);
                    $this->assertCapsuleEnd($offset, $value);
                    $this->blockedStreamsUniLimit = $limit;
                    $this->emitBlocked(self::BLOCKED_STREAMS_UNI, $limit);
                    break;
                case WebTransportCapsule::CLOSE_SESSION:
                    [$errorCode, $reason] = $this->parseClosePayload($value);
                    $this->markRemoteClosed($errorCode, $reason);
                    break;
                case WebTransportCapsule::DRAIN_SESSION:
                    if ($value === '') {
                        $this->markRemoteDraining(null, '');
                    } else {
                        [$errorCode, $reason] = $this->parseClosePayload($value);
                        $this->markRemoteDraining($errorCode, $reason);
                    }
                    break;
                default:
                    // Unknown capsules are ignored per RFC 9297 section 3.2.
                    break;
            }
        } catch (QuicException) {
            throw new Http3Exception('Malformed WebTransport capsule');
        }
    }

    /**
     * Decodes a chunk of coalesced/partial session-stream capsules.
     */
    public function receiveCapsuleData(string $data): void
    {
        if ($this->closed) {
            return;
        }

        $decoder = $this->capsuleDecoder ??= new CapsuleDecoder();

        foreach ($decoder->push($data) as $capsule) {
            $this->handleCapsule($capsule);

            if ($this->closed) {
                $decoder->reset();

                return;
            }
        }
    }

    public function beforeSendData(int $length): void
    {
        if ($this->sendDataSent + $length > $this->sendMaxData) {
            $this->sendDataBlocked();

            throw new Http3Exception('WebTransport session data limit exceeded');
        }

        $this->sendDataSent += $length;
    }

    public function resetStream(int $streamId, int $errorCode, int $reliableSize): void
    {
        $this->http3->resetWebTransportStream($this->sessionId, $streamId, $errorCode, $reliableSize);
    }

    public function close(int $errorCode = 0, string $reason = ''): void
    {
        if ($this->closed) {
            return;
        }

        $this->assertErrorCode($errorCode);
        $reasonBytes = \substr($reason, 0, 1024);
        $capsulePayload = \pack('N', $errorCode) . $reasonBytes;
        $this->http3->sendWebTransportCapsule(
            $this->sessionId,
            WebTransportCapsule::CLOSE_SESSION,
            $capsulePayload,
        );
        $this->http3->finishStream($this->sessionId);
        $this->finishClose($errorCode, $reasonBytes, false);
    }

    private function emitBlocked(string $kind, int $limit): void
    {
        if ($this->blockedCallbacks === []) {
            $this->pendingBlockedEvents[] = [$kind, $limit];

            return;
        }

        foreach ($this->blockedCallbacks as $callback) {
            $callback($kind, $limit);
        }
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function parseClosePayload(string $value): array
    {
        if ($value === '') {
            return [0, ''];
        }

        if (\strlen($value) < 4) {
            throw new Http3Exception('Malformed WebTransport close/drain payload');
        }

        $unpacked = \unpack('Ncode', \substr($value, 0, 4));

        if ($unpacked === false) {
            throw new Http3Exception('Malformed WebTransport close/drain payload');
        }

        return [(int) $unpacked['code'], \substr($value, 4)];
    }

    private function markDraining(?int $errorCode, string $reason): void
    {
        if ($this->closed) {
            return;
        }

        $wasDraining = $this->draining;
        $this->draining = true;
        $this->drainErrorCode = $errorCode;
        $this->drainReason = $reason;

        if ($wasDraining) {
            return;
        }

        foreach ($this->drainCallbacks as $callback) {
            $callback($this);
        }

        $this->drainCallbacks = [];
    }

    private function finishClose(?int $errorCode, string $reason, bool $byPeer): void
    {
        $this->closed = true;
        $this->closedByPeer = $byPeer;
        $this->closeErrorCode = $errorCode;
        $this->closeReason = $reason;
        $this->http3->unregisterWebTransportSession($this->sessionId);

        foreach ($this->closedCallbacks as $callback) {
            $callback($this);
        }

        $this->closedCallbacks = [];
    }

    private function assertCapsuleEnd(int $offset, string $value): void
    {
        if ($offset !== \strlen($value)) {
            throw new Http3Exception('Trailing bytes in WebTransport capsule');
        }
    }

    private function assertErrorCode(int $errorCode): void
    {
        if ($errorCode < 0 || $errorCode > 0xFFFF_FFFF) {
            throw new Http3Exception('WebTransport error code must be an unsigned 32-bit integer');
        }
    }

    private function assertOpen(): void
    {
        if ($this->closed) {
            throw new Http3Exception('WebTransport session is closed');
        }

        if ($this->draining) {
            throw new Http3Exception('WebTransport session is draining');
        }
    }
}
