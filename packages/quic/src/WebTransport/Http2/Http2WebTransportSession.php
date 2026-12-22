<?php

declare(strict_types=1);

namespace Renesans\Quic\WebTransport\Http2;

use Renesans\Quic\Http3\Capsule;
use Renesans\Quic\Http3\CapsuleCodec;
use Renesans\Quic\Http3\CapsuleDecoder;
use Renesans\Quic\Http3\Http3Exception;
use Renesans\Quic\QuicException;
use Renesans\Quic\VarInt;
use Renesans\Quic\WebTransport\WebTransportCapsule;

/**
 * Transport-independent WebTransport-over-HTTP/2 session built on
 * StreamTransport/DatagramTransport primitives.
 *
 * The layer owns capsule framing, extended CONNECT validation, flow control,
 * drain/close semantics and WebTransport stream mapping. A concrete HTTP/2
 * connection adapter can implement StreamTransport without adding a package
 * dependency on renesans/http2.
 */
final class Http2WebTransportSession
{
    public const string BLOCKED_DATA = 'data';
    public const string BLOCKED_STREAMS_BIDI = 'streams_bidi';
    public const string BLOCKED_STREAMS_UNI = 'streams_uni';

    public const string PROTOCOL = 'webtransport';

    public const int MAX_PENDING_DATAGRAMS = 1024;

    public const int MAX_PENDING_DATAGRAM_BYTES = 1_048_576;

    public const int MAX_PENDING_INCOMING_STREAMS = 256;

    public const int MAX_TRACKED_STREAMS = 1024;

    private const int MAX_PENDING_BLOCKED_EVENTS = 64;

    private const int MAX_PENDING_RESETS = 256;

    private bool $established = false;

    private bool $closed = false;

    private bool $draining = false;

    private bool $closedByPeer = false;

    private ?int $closeErrorCode = null;

    private string $closeReason = '';

    private ?int $drainErrorCode = null;

    private string $drainReason = '';

    /** @var array<int, Http2WebTransportStream> */
    private array $streams = [];

    /** @var list<callable(Http2WebTransportStream): void> */
    private array $streamCallbacks = [];

    /** @var list<callable(string): void> */
    private array $datagramCallbacks = [];

    /** @var list<string> */
    private array $pendingDatagrams = [];

    private int $pendingDatagramBytes = 0;

    /** @var list<callable(Http2WebTransportSession): void> */
    private array $establishedCallbacks = [];

    /** @var list<callable(Http2WebTransportSession): void> */
    private array $closedCallbacks = [];

    /** @var list<callable(Http2WebTransportSession): void> */
    private array $drainCallbacks = [];

    /** @var list<callable(string, int): void> */
    private array $blockedCallbacks = [];

    /** @var list<array{0: string, 1: int}> */
    private array $pendingBlockedEvents = [];

    /** @var list<Http2WebTransportStream> */
    private array $pendingIncomingStreams = [];

    /** @var array<int, array{0: int, 1: int}> */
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

    private CapsuleDecoder $capsuleDecoder;

    /** @var list<array{0: string, 1: string}> */
    private array $connectHeaders;

    /**
     * @param list<array{0: string, 1: string}> $connectHeaders
     */
    public function __construct(
        private readonly StreamTransport $transport,
        public readonly int $sessionId,
        public readonly bool $isServer,
        int $initialMaxData = 1_048_576,
        int $initialMaxStreamsBidi = 100,
        int $initialMaxStreamsUni = 100,
        array $connectHeaders = [],
    ) {
        if ($initialMaxData < 0 || $initialMaxStreamsBidi < 0 || $initialMaxStreamsUni < 0) {
            throw new Http3Exception('WebTransport flow control limits must not be negative');
        }

        $this->sendMaxData = $initialMaxData;
        $this->sendMaxStreamsBidi = $initialMaxStreamsBidi;
        $this->sendMaxStreamsUni = $initialMaxStreamsUni;
        $this->capsuleDecoder = new CapsuleDecoder();
        $this->connectHeaders = $connectHeaders;

        if ($transport instanceof SessionAwareTransport) {
            $transport->bindSession($this);
        }
    }

    /**
     * @param array<string|int, mixed> $headers
     * @return list<array{0: string, 1: string}>
     */
    public static function connectHeaders(
        string $authority,
        string $path,
        array $headers = [],
        bool $schemeHttps = true,
    ): array {
        $pairs = [
            [':method', 'CONNECT'],
            [':protocol', self::PROTOCOL],
            [':scheme', $schemeHttps ? 'https' : 'http'],
            [':authority', $authority],
            [':path', $path],
        ];

        foreach (self::normalizeHeaders($headers) as $pair) {
            $pairs[] = $pair;
        }

        return $pairs;
    }

    /**
     * @param array<string|int, mixed> $headers
     */
    public static function isWebTransportConnect(array $headers): bool
    {
        try {
            self::validateConnectHeaders($headers);

            return true;
        } catch (Http3Exception) {
            return false;
        }
    }

    /**
     * @param array<string|int, mixed> $headers
     * @throws Http3Exception When the request is not a WebTransport extended CONNECT.
     */
    public static function validateConnectHeaders(array $headers): void
    {
        $pseudo = [];
        $seenRegular = false;

        foreach (self::normalizeHeaders($headers) as [$name, $value]) {
            if (!HeaderValidator::isValidName($name) || !HeaderValidator::isValidValue($value)) {
                throw new Http3Exception('Invalid HTTP/2 request header');
            }

            if ($name[0] === ':') {
                if ($seenRegular) {
                    throw new Http3Exception('Pseudo-header must precede regular headers');
                }

                if (!\in_array($name, [':method', ':protocol', ':scheme', ':authority', ':path'], true)) {
                    throw new Http3Exception('Unknown or misplaced HTTP/2 request pseudo-header: ' . $name);
                }

                if (isset($pseudo[$name])) {
                    throw new Http3Exception('Duplicate HTTP/2 pseudo-header: ' . $name);
                }

                $pseudo[$name] = $value;

                continue;
            }

            $seenRegular = true;

            if (\preg_match('/^[a-z0-9!#$%&\'*+\-.^_`|~]+$/', $name) !== 1) {
                throw new Http3Exception('Invalid HTTP/2 header name: ' . $name);
            }

            if (\in_array($name, ['connection', 'keep-alive', 'proxy-connection', 'transfer-encoding', 'upgrade'], true)) {
                throw new Http3Exception('Connection-specific HTTP/2 header is forbidden: ' . $name);
            }

            if ($name === 'te' && \strtolower(\trim($value)) !== 'trailers') {
                throw new Http3Exception('TE HTTP/2 header may only contain trailers');
            }
        }

        if (($pseudo[':method'] ?? null) !== 'CONNECT' || ($pseudo[':protocol'] ?? null) !== self::PROTOCOL) {
            throw new Http3Exception('HTTP/2 request is not a WebTransport extended CONNECT');
        }

        $scheme = $pseudo[':scheme'] ?? null;

        if ($scheme !== 'http' && $scheme !== 'https') {
            throw new Http3Exception('WebTransport extended CONNECT requires a valid :scheme pseudo-header');
        }

        $authority = $pseudo[':authority'] ?? null;

        if ($authority === null || $authority === '') {
            throw new Http3Exception('WebTransport extended CONNECT requires :authority');
        }

        $path = $pseudo[':path'] ?? null;

        if ($path === null || $path === '' || $path[0] !== '/') {
            throw new Http3Exception('WebTransport extended CONNECT requires a valid :path');
        }
    }

    /**
     * @param array<string|int, mixed> $headers
     */
    public static function openClient(
        StreamTransport $transport,
        string $authority,
        string $path,
        array $headers = [],
        int $initialMaxData = 1_048_576,
        int $initialMaxStreamsBidi = 100,
        int $initialMaxStreamsUni = 100,
        ?int $sessionId = null,
    ): self {
        $connectHeaders = self::connectHeaders($authority, $path, $headers);
        $streamId = $sessionId ?? $transport->openStream(0, true);
        $transport->sendHeaders($streamId, $connectHeaders, false);

        return new self(
            $transport,
            $streamId,
            false,
            $initialMaxData,
            $initialMaxStreamsBidi,
            $initialMaxStreamsUni,
            $connectHeaders,
        );
    }

    /**
     * @param array<string|int, mixed> $connectHeaders
     * @param array<string|int, mixed> $responseHeaders
     */
    public static function acceptServer(
        StreamTransport $transport,
        int $sessionId,
        array $connectHeaders,
        array $responseHeaders = [],
        int $status = 200,
        int $initialMaxData = 1_048_576,
        int $initialMaxStreamsBidi = 100,
        int $initialMaxStreamsUni = 100,
    ): self {
        if ($status < 200 || $status >= 300) {
            throw new Http3Exception('Successful WebTransport extended CONNECT must use a 2xx :status');
        }

        $normalized = self::normalizeHeaders($connectHeaders);
        self::validateConnectHeaders($normalized);

        $responsePairs = [[':status', (string) $status]];

        foreach (self::normalizeHeaders($responseHeaders) as $pair) {
            $responsePairs[] = $pair;
        }

        $transport->sendHeaders($sessionId, $responsePairs, false);
        $session = new self(
            $transport,
            $sessionId,
            true,
            $initialMaxData,
            $initialMaxStreamsBidi,
            $initialMaxStreamsUni,
            $normalized,
        );
        $session->markEstablished();

        return $session;
    }

    /**
     * @return list<array{0: string, 1: string}>
     */
    public function lastConnectHeaders(): array
    {
        return $this->connectHeaders;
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

    public function sendMaxData(): int
    {
        return $this->sendMaxData;
    }

    /**
     * @param callable(Http2WebTransportSession): void $callback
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
     * @param callable(Http2WebTransportSession): void $callback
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
     * @param callable(Http2WebTransportSession): void $callback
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
     * @param callable(Http2WebTransportStream): void $callback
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
            $this->pendingDatagramBytes = 0;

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

    /**
     * @param array<string|int, mixed> $headers
     */
    public function handleResponseHeaders(array $headers): void
    {
        $status = 0;

        foreach (self::normalizeHeaders($headers) as [$name, $value]) {
            if (\strtolower($name) === ':status') {
                $status = (int) $value;
                break;
            }
        }

        if ($status === 101) {
            $this->markRejected();

            return;
        }

        if ($status >= 100 && $status < 200) {
            return;
        }

        if ($status >= 200 && $status < 300) {
            $this->markEstablished();
        } else {
            $this->markRejected();
        }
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
        $this->sendCapsule(WebTransportCapsule::DRAIN_SESSION, $payload);
        $this->markDraining($hasMetadata ? $errorCode : null, $hasMetadata ? $reasonBytes : '');
    }

    public function close(int $errorCode = 0, string $reason = ''): void
    {
        if ($this->closed) {
            return;
        }

        $this->assertErrorCode($errorCode);
        $reasonBytes = \substr($reason, 0, 1024);
        $this->sendCapsule(WebTransportCapsule::CLOSE_SESSION, \pack('N', $errorCode) . $reasonBytes);
        $this->transport->sendData($this->sessionId, $this->sessionId, '', true);
        $this->finishClose($errorCode, $reasonBytes, false);
    }

    public function openBidirectionalStream(): Http2WebTransportStream
    {
        $this->assertOpen();

        if ($this->bidiStreamsOpened >= $this->sendMaxStreamsBidi) {
            $this->sendStreamsBlocked(true);

            throw new Http3Exception('WebTransport bidirectional stream limit exceeded');
        }

        if (\count($this->streams) >= self::MAX_TRACKED_STREAMS) {
            throw new Http3Exception('WebTransport session stream limit reached');
        }

        $streamId = $this->transport->openStream($this->sessionId, true);
        $this->bidiStreamsOpened++;
        $stream = new Http2WebTransportStream($this, $streamId, $this->sessionId, true, true);
        $this->streams[$streamId] = $stream;

        return $stream;
    }

    public function openUnidirectionalStream(): Http2WebTransportStream
    {
        $this->assertOpen();

        if ($this->uniStreamsOpened >= $this->sendMaxStreamsUni) {
            $this->sendStreamsBlocked(false);

            throw new Http3Exception('WebTransport unidirectional stream limit exceeded');
        }

        if (\count($this->streams) >= self::MAX_TRACKED_STREAMS) {
            throw new Http3Exception('WebTransport session stream limit reached');
        }

        $streamId = $this->transport->openStream($this->sessionId, false);
        $this->uniStreamsOpened++;
        $stream = new Http2WebTransportStream($this, $streamId, $this->sessionId, false, true);
        $this->streams[$streamId] = $stream;

        return $stream;
    }

    public function sendStreamData(int $streamId, string $data, bool $fin = false): void
    {
        $this->transport->sendData($this->sessionId, $streamId, $data, $fin);
    }

    public function resetStream(int $streamId, int $errorCode = 0, int $reliableSize = 0): void
    {
        $stream = $this->streams[$streamId] ?? null;
        $stream?->markReset($errorCode, $reliableSize);
        $this->transport->resetStream($this->sessionId, $streamId, $errorCode);
    }

    public function sendDatagram(string $payload): void
    {
        if ($this->closed) {
            throw new Http3Exception('WebTransport session is closed');
        }

        if (!$this->transport instanceof DatagramTransport) {
            throw new Http3Exception('Transport does not support WebTransport datagrams');
        }

        $this->transport->sendDatagram($this->sessionId, $payload);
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
        $this->sendCapsule(WebTransportCapsule::DATA_BLOCKED, VarInt::encode($limit));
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

        $this->sendCapsule($type, VarInt::encode($limit));
    }

    public function receivedStream(int $streamId): ?Http2WebTransportStream
    {
        return $this->streams[$streamId] ?? null;
    }

    /**
     * Checks whether a remote WebTransport stream can be accepted without
     * mutating the session. Used by adapters to reject streams before sending
     * a successful HTTP/2 response.
     */
    public function assertCanAcceptRemoteStream(int $streamId): void
    {
        if ($this->closed) {
            throw new Http3Exception('WebTransport session is closed');
        }

        if (!isset($this->streams[$streamId]) && \count($this->streams) >= self::MAX_TRACKED_STREAMS) {
            throw new Http3Exception('WebTransport session stream limit reached');
        }

        if (
            $this->streamCallbacks === []
            && \count($this->pendingIncomingStreams) >= self::MAX_PENDING_INCOMING_STREAMS
        ) {
            throw new Http3Exception('WebTransport pending incoming stream limit reached');
        }
    }

    public function acceptRemoteStream(
        int $streamId,
        bool $bidirectional,
        string $data = '',
        bool $fin = false,
    ): Http2WebTransportStream {
        $this->assertCanAcceptRemoteStream($streamId);

        $stream = new Http2WebTransportStream(
            $this,
            $streamId,
            $this->sessionId,
            true,
            $bidirectional,
        );
        $this->streams[$streamId] = $stream;

        if (isset($this->pendingResets[$streamId])) {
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

        if ($data !== '' || $fin) {
            $stream->receive($data, $fin);
        }

        return $stream;
    }

    public function receiveStreamData(int $streamId, string $data, bool $fin): bool
    {
        $stream = $this->streams[$streamId] ?? null;

        if ($stream === null) {
            throw new Http3Exception('Unknown WebTransport stream: ' . $streamId);
        }

        return $stream->receive($data, $fin);
    }

    public function releaseStreamCredit(int $streamId, int $bytes): void
    {
        if ($bytes <= 0) {
            return;
        }

        if ($this->transport instanceof Http2WebTransportAdapter) {
            $this->transport->releaseStreamCredit($streamId, $bytes);
        }
    }

    public function handleStreamReset(int $streamId, int $errorCode, int $reliableSize = 0): void
    {
        $stream = $this->streams[$streamId] ?? null;

        if ($stream === null) {
            if (!isset($this->pendingResets[$streamId]) && \count($this->pendingResets) >= self::MAX_PENDING_RESETS) {
                $oldest = \array_key_first($this->pendingResets);
                unset($this->pendingResets[$oldest]);
            }

            $this->pendingResets[$streamId] = [$errorCode, $reliableSize];

            return;
        }

        $stream->markReset($errorCode, $reliableSize);
        unset($this->streams[$streamId]);
        $this->removePendingIncomingStream($streamId);
    }

    /**
     * Called when the underlying HTTP/2 child stream left the connection's
     * active stream table (fully closed or reset).
     */
    public function handleChildStreamClosed(int $streamId): void
    {
        $stream = $this->streams[$streamId] ?? null;

        if ($stream === null) {
            return;
        }

        unset($this->streams[$streamId]);

        if ($stream->isReset()) {
            $this->removePendingIncomingStream($streamId);
        }
    }

    public function deliverDatagram(string $payload): void
    {
        if ($this->closed) {
            return;
        }

        if (!$this->established || $this->datagramCallbacks === []) {
            $length = \strlen($payload);

            if (
                \count($this->pendingDatagrams) >= self::MAX_PENDING_DATAGRAMS
                || $this->pendingDatagramBytes + $length > self::MAX_PENDING_DATAGRAM_BYTES
            ) {
                return;
            }

            $this->pendingDatagrams[] = $payload;
            $this->pendingDatagramBytes += $length;

            return;
        }

        foreach ($this->datagramCallbacks as $callback) {
            $callback($payload);
        }
    }

    public function grantMaxData(int $maxData): void
    {
        $this->sendCapsule(WebTransportCapsule::MAX_DATA, VarInt::encode($maxData));
    }

    public function grantMaxStreams(bool $bidirectional, int $maxStreams): void
    {
        $this->sendCapsule(
            $bidirectional ? WebTransportCapsule::MAX_STREAMS_BIDI : WebTransportCapsule::MAX_STREAMS_UNI,
            VarInt::encode($maxStreams),
        );
    }

    public function beforeSendData(int $length): void
    {
        if ($this->sendDataSent + $length > $this->sendMaxData) {
            $this->sendDataBlocked();

            throw new Http3Exception('WebTransport session data limit exceeded');
        }

        $this->sendDataSent += $length;
    }

    /**
     * Decodes a chunk of coalesced/partial session-stream capsules.
     */
    public function receiveCapsuleData(string $data): void
    {
        if ($this->closed) {
            return;
        }

        foreach ($this->capsuleDecoder->push($data) as $capsule) {
            $this->handleCapsule($capsule);

            if ($this->closed) {
                $this->capsuleDecoder->reset();

                return;
            }
        }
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
                case WebTransportCapsule::DATAGRAM:
                    $this->deliverDatagram($value);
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

    private function sendCapsule(int $type, string $value): void
    {
        $this->transport->sendData(
            $this->sessionId,
            $this->sessionId,
            CapsuleCodec::encode(new Capsule($type, $value)),
            false,
        );
    }

    private function emitBlocked(string $kind, int $limit): void
    {
        if ($this->blockedCallbacks === []) {
            if (\count($this->pendingBlockedEvents) >= self::MAX_PENDING_BLOCKED_EVENTS) {
                \array_shift($this->pendingBlockedEvents);
            }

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
        $this->pendingDatagrams = [];
        $this->pendingDatagramBytes = 0;
        $this->pendingBlockedEvents = [];
        $streams = $this->streams;

        foreach ($this->pendingIncomingStreams as $stream) {
            $streams[$stream->streamId] ??= $stream;
        }

        foreach ($streams as $stream) {
            $stream->discardPendingEvents();
        }

        foreach ($this->closedCallbacks as $callback) {
            $callback($this);
        }

        $this->closedCallbacks = [];
        $this->streams = [];
        $this->pendingIncomingStreams = [];
        $this->pendingResets = [];
    }

    private function removePendingIncomingStream(int $streamId): void
    {
        if ($this->pendingIncomingStreams === []) {
            return;
        }

        $remaining = [];

        foreach ($this->pendingIncomingStreams as $stream) {
            if ($stream->streamId !== $streamId) {
                $remaining[] = $stream;
            }
        }

        $this->pendingIncomingStreams = $remaining;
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

    /**
     * @param array<string|int, mixed> $headers
     * @return list<array{0: string, 1: string}>
     */
    private static function normalizeHeaders(array $headers): array
    {
        $result = [];

        if (\array_is_list($headers)) {
            foreach ($headers as $item) {
                if (!\is_array($item) || !isset($item[0], $item[1]) || !\is_string($item[0]) || !\is_string($item[1])) {
                    throw new Http3Exception('Invalid HTTP/2 header pair');
                }

                $result[] = [$item[0], $item[1]];
            }

            return $result;
        }

        foreach ($headers as $name => $value) {
            if (!\is_string($name)) {
                throw new Http3Exception('HTTP/2 header name must be a string');
            }

            if (\is_array($value)) {
                foreach ($value as $entry) {
                    if (!\is_string($entry)) {
                        throw new Http3Exception('HTTP/2 header value must be a string');
                    }

                    $result[] = [$name, $entry];
                }

                continue;
            }

            if (!\is_string($value)) {
                throw new Http3Exception('HTTP/2 header value must be a string');
            }

            $result[] = [$name, $value];
        }

        return $result;
    }
}
