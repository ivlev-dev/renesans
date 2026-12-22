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
use RuntimeException;
use Throwable;

/**
 * Transport-independent WebTransport-over-HTTP/2 session following
 * draft-ietf-webtrans-http2-16.
 *
 * One HTTP/2 extended CONNECT stream carries all WebTransport capsules:
 * logical streams (QUIC-style stream IDs), datagrams, flow control, resets and
 * session close/drain. Logical WebTransport streams never map to separate
 * HTTP/2 streams.
 */
final class Http2WebTransportSession
{
    public const string BLOCKED_DATA = 'data';
    public const string BLOCKED_STREAM_DATA = 'stream_data';
    public const string BLOCKED_STREAMS_BIDI = 'streams_bidi';
    public const string BLOCKED_STREAMS_UNI = 'streams_uni';

    public const string PROTOCOL = 'webtransport';

    public const int MAX_PENDING_DATAGRAMS = 1024;

    public const int MAX_PENDING_DATAGRAM_BYTES = 1_048_576;

    public const int MAX_PENDING_INCOMING_STREAMS = 256;

    public const int MAX_TRACKED_STREAMS = 1024;

    public const string HEADER_INIT = 'webtransport-init';

    private const int MAX_PENDING_BLOCKED_EVENTS = 64;

    private const int MAX_CLOSE_REASON_BYTES = 1024;

    private const int MAX_STREAM_DATA_CAPSULE_CHUNK = 65536;

    private const int MAX_DECODER_UNCREDITED_BYTES = 4096;

    private const int DEFAULT_INITIAL_LIMIT = 1_048_576;

    private bool $established = false;

    private bool $closed = false;

    private bool $rejected = false;

    private bool $draining = false;

    private bool $closedByPeer = false;

    private ?int $closeErrorCode = null;

    private string $closeReason = '';

    private ?int $drainErrorCode = null;

    private string $drainReason = '';

    private ?int $protocolErrorCode = null;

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

    private int $sendMaxData;

    private int $sendMaxStreamsBidi;

    private int $sendMaxStreamsUni;

    private int $sendMaxStreamDataUni;

    private int $sendMaxStreamDataLocalBidi;

    private int $sendMaxStreamDataRemoteBidi;

    private int $recvMaxData;

    private int $recvMaxStreamsBidi;

    private int $recvMaxStreamsUni;

    private int $recvMaxStreamDataUni;

    private int $recvMaxStreamDataLocalBidi;

    private int $recvMaxStreamDataRemoteBidi;

    private int $sendDataSent = 0;

    private int $recvDataReceived = 0;

    private int $bidiStreamsOpened = 0;

    private int $uniStreamsOpened = 0;

    private int $remoteBidiHighWater = 0;

    private int $remoteUniHighWater = 0;

    private ?int $blockedDataLimit = null;

    private ?int $blockedStreamsBidiLimit = null;

    private ?int $blockedStreamsUniLimit = null;

    private ?int $sentDataBlocked = null;

    private ?int $sentStreamsBlockedBidi = null;

    private ?int $sentStreamsBlockedUni = null;

    /** @var array<int, int> */
    private array $sentStreamDataBlocked = [];

    private CapsuleDecoder $capsuleDecoder;

    private int $decoderUncreditedBytes = 0;

    /** @var list<array{0: string, 1: string}> */
    private array $connectHeaders;

    /**
     * @param list<array{0: string, 1: string}> $connectHeaders
     */
    public function __construct(
        private readonly StreamTransport $transport,
        public readonly int $sessionId,
        public readonly bool $isServer,
        int $initialMaxData = self::DEFAULT_INITIAL_LIMIT,
        int $initialMaxStreamsBidi = 100,
        int $initialMaxStreamsUni = 100,
        array $connectHeaders = [],
        ?int $initialRecvMaxData = null,
        ?int $initialRecvMaxStreamsBidi = null,
        ?int $initialRecvMaxStreamsUni = null,
        ?int $initialSendStreamDataUni = null,
        ?int $initialSendStreamDataLocalBidi = null,
        ?int $initialSendStreamDataRemoteBidi = null,
        ?int $initialRecvStreamDataUni = null,
        ?int $initialRecvStreamDataLocalBidi = null,
        ?int $initialRecvStreamDataRemoteBidi = null,
    ) {
        $this->sendMaxData = $initialMaxData;
        $this->sendMaxStreamsBidi = $initialMaxStreamsBidi;
        $this->sendMaxStreamsUni = $initialMaxStreamsUni;
        $this->recvMaxData = $initialRecvMaxData ?? $initialMaxData;
        $this->recvMaxStreamsBidi = $initialRecvMaxStreamsBidi ?? $initialMaxStreamsBidi;
        $this->recvMaxStreamsUni = $initialRecvMaxStreamsUni ?? $initialMaxStreamsUni;
        $this->sendMaxStreamDataUni = $initialSendStreamDataUni ?? self::DEFAULT_INITIAL_LIMIT;
        $this->sendMaxStreamDataLocalBidi = $initialSendStreamDataLocalBidi ?? self::DEFAULT_INITIAL_LIMIT;
        $this->sendMaxStreamDataRemoteBidi = $initialSendStreamDataRemoteBidi ?? self::DEFAULT_INITIAL_LIMIT;
        $this->recvMaxStreamDataUni = $initialRecvStreamDataUni ?? self::DEFAULT_INITIAL_LIMIT;
        $this->recvMaxStreamDataLocalBidi = $initialRecvStreamDataLocalBidi ?? self::DEFAULT_INITIAL_LIMIT;
        $this->recvMaxStreamDataRemoteBidi = $initialRecvStreamDataRemoteBidi ?? self::DEFAULT_INITIAL_LIMIT;

        foreach ([
            $this->sendMaxData,
            $this->sendMaxStreamsBidi,
            $this->sendMaxStreamsUni,
            $this->sendMaxStreamDataUni,
            $this->sendMaxStreamDataLocalBidi,
            $this->sendMaxStreamDataRemoteBidi,
            $this->recvMaxData,
            $this->recvMaxStreamsBidi,
            $this->recvMaxStreamsUni,
            $this->recvMaxStreamDataUni,
            $this->recvMaxStreamDataLocalBidi,
            $this->recvMaxStreamDataRemoteBidi,
        ] as $limit) {
            if ($limit < 0) {
                throw new Http3Exception('WebTransport flow control limits must not be negative');
            }
        }

        foreach ([$this->sendMaxStreamsBidi, $this->sendMaxStreamsUni, $this->recvMaxStreamsBidi, $this->recvMaxStreamsUni] as $limit) {
            if ($limit > WebTransportHttp2Settings::MAX_STREAM_COUNT) {
                throw new Http3Exception('WebTransport stream limit exceeds 2^60');
            }
        }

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
        $normalized = self::normalizeHeaders($headers);
        $pseudo = [];
        $seenRegular = false;

        foreach ($normalized as [$name, $value]) {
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

        if ($scheme !== 'https') {
            throw new Http3Exception('WebTransport extended CONNECT requires :scheme=https');
        }

        $authority = $pseudo[':authority'] ?? null;

        if ($authority === null || $authority === '') {
            throw new Http3Exception('WebTransport extended CONNECT requires :authority');
        }

        $path = $pseudo[':path'] ?? null;

        if ($path === null || $path === '' || $path[0] !== '/') {
            throw new Http3Exception('WebTransport extended CONNECT requires a valid :path');
        }

        WebTransportInit::fromHeaders($normalized);
    }

    /**
     * @param array<string|int, mixed> $headers
     */
    public static function openClient(
        StreamTransport $transport,
        string $authority,
        string $path,
        array $headers = [],
        ?int $initialMaxData = self::DEFAULT_INITIAL_LIMIT,
        ?int $initialMaxStreamsBidi = 100,
        ?int $initialMaxStreamsUni = 100,
        ?int $sessionId = null,
        ?int $recvMaxData = null,
        ?int $recvMaxStreamsBidi = null,
        ?int $recvMaxStreamsUni = null,
        ?int $sendStreamDataUni = null,
        ?int $sendStreamDataLocalBidi = null,
        ?int $sendStreamDataRemoteBidi = null,
        ?int $recvStreamDataUni = null,
        ?int $recvStreamDataLocalBidi = null,
        ?int $recvStreamDataRemoteBidi = null,
    ): self {
        $connectHeaders = self::connectHeaders($authority, $path, $headers);
        self::validateConnectHeaders($connectHeaders);
        $streamId = $sessionId ?? $transport->openConnectStream();
        $transport->sendHeaders($streamId, $connectHeaders, false);

        return new self(
            $transport,
            $streamId,
            false,
            $initialMaxData ?? self::DEFAULT_INITIAL_LIMIT,
            $initialMaxStreamsBidi ?? 100,
            $initialMaxStreamsUni ?? 100,
            $connectHeaders,
            $recvMaxData ?? $initialMaxData ?? self::DEFAULT_INITIAL_LIMIT,
            $recvMaxStreamsBidi ?? $initialMaxStreamsBidi ?? 100,
            $recvMaxStreamsUni ?? $initialMaxStreamsUni ?? 100,
            $sendStreamDataUni,
            $sendStreamDataLocalBidi,
            $sendStreamDataRemoteBidi,
            $recvStreamDataUni,
            $recvStreamDataLocalBidi,
            $recvStreamDataRemoteBidi,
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
        ?int $initialMaxData = self::DEFAULT_INITIAL_LIMIT,
        ?int $initialMaxStreamsBidi = 100,
        ?int $initialMaxStreamsUni = 100,
        ?int $recvMaxData = null,
        ?int $recvMaxStreamsBidi = null,
        ?int $recvMaxStreamsUni = null,
        ?int $sendStreamDataUni = null,
        ?int $sendStreamDataLocalBidi = null,
        ?int $sendStreamDataRemoteBidi = null,
        ?int $recvStreamDataUni = null,
        ?int $recvStreamDataLocalBidi = null,
        ?int $recvStreamDataRemoteBidi = null,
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

        WebTransportInit::fromHeaders($responsePairs);

        $transport->sendHeaders($sessionId, $responsePairs, false);
        $session = new self(
            $transport,
            $sessionId,
            true,
            $initialMaxData ?? self::DEFAULT_INITIAL_LIMIT,
            $initialMaxStreamsBidi ?? 100,
            $initialMaxStreamsUni ?? 100,
            $normalized,
            $recvMaxData ?? $initialMaxData ?? self::DEFAULT_INITIAL_LIMIT,
            $recvMaxStreamsBidi ?? $initialMaxStreamsBidi ?? 100,
            $recvMaxStreamsUni ?? $initialMaxStreamsUni ?? 100,
            $sendStreamDataUni,
            $sendStreamDataLocalBidi,
            $sendStreamDataRemoteBidi,
            $recvStreamDataUni,
            $recvStreamDataLocalBidi,
            $recvStreamDataRemoteBidi,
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

    public function isRejected(): bool
    {
        return $this->rejected;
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

    public function protocolErrorCode(): ?int
    {
        return $this->protocolErrorCode;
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

    public function blockedStreamDataLimit(int $streamId): ?int
    {
        return ($this->streams[$streamId] ?? null)?->blockedSendLimit();
    }

    public function sendMaxData(): int
    {
        return $this->sendMaxData;
    }

    public function receiveMaxData(): int
    {
        return $this->recvMaxData;
    }

    public function sendMaxStreams(bool $bidirectional): int
    {
        return $bidirectional ? $this->sendMaxStreamsBidi : $this->sendMaxStreamsUni;
    }

    public function receiveMaxStreams(bool $bidirectional): int
    {
        return $bidirectional ? $this->recvMaxStreamsBidi : $this->recvMaxStreamsUni;
    }

    public function sendMaxStreamData(bool $unidirectional, bool $localBidi): int
    {
        if ($unidirectional) {
            return $this->sendMaxStreamDataUni;
        }

        return $localBidi ? $this->sendMaxStreamDataLocalBidi : $this->sendMaxStreamDataRemoteBidi;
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

        if ($this->datagramCallbacks !== [] && $this->pendingDatagrams !== []) {
            $datagrams = $this->pendingDatagrams;
            $this->pendingDatagrams = [];
            $this->pendingDatagramBytes = 0;

            foreach ($datagrams as $datagram) {
                foreach ($this->datagramCallbacks as $callback) {
                    $callback($datagram);
                }
            }
        }
    }

    public function markRejected(): void
    {
        if ($this->closed) {
            return;
        }

        $this->rejected = true;
        $this->finishClose(null, '', false);
    }

    /**
     * @param array<string|int, mixed> $headers
     */
    public function handleResponseHeaders(array $headers): void
    {
        $normalized = self::normalizeHeaders($headers);
        $status = 0;

        foreach ($normalized as [$name, $value]) {
            if (\strtolower($name) === ':status') {
                if (!\ctype_digit($value)) {
                    $this->markRejected();

                    return;
                }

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

        if ($status < 200 || $status >= 300) {
            $this->markRejected();

            return;
        }

        try {
            $headerLimits = WebTransportInit::fromHeaders($normalized);
        } catch (Http3Exception $exception) {
            $this->failProtocol(WebTransportHttp2Settings::WT_ERROR, $exception->getMessage());

            return;
        }

        $this->applyPeerHeaderLimits($headerLimits);
        $this->markEstablished();
    }

    /**
     * Applies the final initial receive limits computed by the adapter from
     * local SETTINGS acknowledged before the accepting response was sent and
     * the local WebTransport-Init header.
     */
    public function applyReceiveLimits(
        int $maxData,
        int $maxStreamsBidi,
        int $maxStreamsUni,
        int $streamDataUni,
        int $streamDataLocalBidi,
        int $streamDataRemoteBidi,
    ): void {
        if ($this->closed) {
            return;
        }

        $checks = [$maxData, $maxStreamsBidi, $maxStreamsUni, $streamDataUni, $streamDataLocalBidi, $streamDataRemoteBidi];

        foreach ($checks as $value) {
            if ($value < 0) {
                throw new Http3Exception('WebTransport flow control limits must not be negative');
            }
        }

        if ($maxStreamsBidi > WebTransportHttp2Settings::MAX_STREAM_COUNT || $maxStreamsUni > WebTransportHttp2Settings::MAX_STREAM_COUNT) {
            throw new Http3Exception('WebTransport stream limit exceeds 2^60');
        }

        $this->recvMaxData = $maxData;
        $this->recvMaxStreamsBidi = $maxStreamsBidi;
        $this->recvMaxStreamsUni = $maxStreamsUni;
        $this->recvMaxStreamDataUni = $streamDataUni;
        $this->recvMaxStreamDataLocalBidi = $streamDataLocalBidi;
        $this->recvMaxStreamDataRemoteBidi = $streamDataRemoteBidi;

        foreach ($this->streams as $stream) {
            $isRemote = !$stream->localInitiated;

            if (!$stream->canRead()) {
                continue;
            }

            if ($isRemote) {
                $stream->applyInitialReceiveLimit(
                    $stream->bidirectional ? $this->recvMaxStreamDataRemoteBidi : $this->recvMaxStreamDataUni,
                );
            } else {
                $stream->applyInitialReceiveLimit($this->recvMaxStreamDataLocalBidi);
            }
        }
    }

    public function markRemoteClosed(?int $errorCode = null, string $reason = '', bool $sendEndStream = true): void
    {
        if ($this->closed) {
            return;
        }

        if ($sendEndStream) {
            $this->endConnectStream();
        }

        $this->finishClose($errorCode ?? 0, $reason, true);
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

        // draft-16 section 6.13: WT_DRAIN_SESSION has a zero-length payload.
        try {
            $this->sendCapsule(WebTransportCapsule::DRAIN_SESSION, '');
        } catch (Throwable) {
            // The session may have been reset by the transport; still drain locally.
        }

        $this->markDraining(null, '');
    }

    public function close(int $errorCode = 0, string $reason = ''): void
    {
        if ($this->closed) {
            return;
        }

        $this->assertApplicationErrorCode($errorCode);
        $reasonBytes = self::truncateUtf8($reason, self::MAX_CLOSE_REASON_BYTES);

        try {
            $this->sendCapsule(WebTransportCapsule::CLOSE_SESSION, \pack('N', $errorCode) . $reasonBytes);
            $this->endConnectStream();
        } catch (Throwable) {
            // Ensure local session state is still finalized.
        }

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

        $streamId = ($this->isServer ? 1 : 0) + 4 * $this->bidiStreamsOpened;

        if ($streamId > WebTransportHttp2Settings::MAX_VARINT) {
            throw new Http3Exception('WebTransport stream identifiers exhausted');
        }

        $this->bidiStreamsOpened++;
        $stream = new Http2WebTransportStream(
            $this,
            $streamId,
            $this->sessionId,
            true,
            true,
            true,
            true,
            $this->sendMaxStreamDataLocalBidi,
            $this->recvMaxStreamDataLocalBidi,
        );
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

        $streamId = ($this->isServer ? 3 : 2) + 4 * $this->uniStreamsOpened;

        if ($streamId > WebTransportHttp2Settings::MAX_VARINT) {
            throw new Http3Exception('WebTransport stream identifiers exhausted');
        }

        $this->uniStreamsOpened++;
        $stream = new Http2WebTransportStream(
            $this,
            $streamId,
            $this->sessionId,
            false,
            true,
            true,
            false,
            $this->sendMaxStreamDataUni,
            0,
        );
        $this->streams[$streamId] = $stream;

        return $stream;
    }

    public function sendStreamData(int $streamId, string $data, bool $fin = false): void
    {
        $stream = $this->streams[$streamId] ?? null;

        if ($stream === null) {
            throw new Http3Exception('Unknown WebTransport stream: ' . $streamId);
        }

        $stream->write($data, $fin);
    }

    public function resetStream(int $streamId, int $errorCode = 0, int $reliableSize = 0): void
    {
        $stream = $this->streams[$streamId] ?? null;

        if ($stream === null) {
            throw new Http3Exception('Unknown WebTransport stream: ' . $streamId);
        }

        $stream->reset($errorCode);
    }

    public function sendDatagram(string $payload): void
    {
        if ($this->closed) {
            throw new Http3Exception('WebTransport session is closed');
        }

        if (\strlen($payload) > CapsuleCodec::MAX_CAPSULE_SIZE) {
            throw new Http3Exception('WebTransport datagram exceeds maximum capsule size');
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

        try {
            $this->sendCapsule(WebTransportCapsule::DATA_BLOCKED, VarInt::encode($limit));
        } catch (Throwable) {
            // Blocked feedback is best-effort.
        }
    }

    public function sendStreamDataBlocked(int $streamId, ?int $limit = null): void
    {
        if ($this->closed) {
            return;
        }

        $stream = $this->streams[$streamId] ?? null;

        if ($stream === null || !$stream->canWrite() || $stream->isLocalSendClosed()) {
            throw new Http3Exception('Cannot send STREAM_DATA_BLOCKED for inactive WebTransport stream');
        }

        $limit ??= $stream->sendMaxStreamData();

        if (($this->sentStreamDataBlocked[$streamId] ?? null) === $limit) {
            return;
        }

        $this->sentStreamDataBlocked[$streamId] = $limit;

        try {
            $this->ensureLocalStreamOpened($stream);
            $this->sendCapsule(
                WebTransportCapsule::STREAM_DATA_BLOCKED,
                VarInt::encode($streamId) . VarInt::encode($limit),
            );
        } catch (Throwable) {
            // Blocked feedback is best-effort.
        }
    }

    public function sendStreamsBlocked(bool $bidirectional, ?int $limit = null): void
    {
        if ($this->closed) {
            return;
        }

        $limit ??= $bidirectional ? $this->sendMaxStreamsBidi : $this->sendMaxStreamsUni;

        if ($limit < 0 || $limit > WebTransportHttp2Settings::MAX_STREAM_COUNT) {
            throw new Http3Exception('WebTransport maximum streams must be in range 0..2^60');
        }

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
            $this->sendCapsule($type, VarInt::encode($limit));
        } catch (Throwable) {
            // Blocked feedback is best-effort.
        }
    }

    public function receivedStream(int $streamId): ?Http2WebTransportStream
    {
        return $this->streams[$streamId] ?? null;
    }

    public function handleCapsule(Capsule $capsule): void
    {
        if ($this->closed) {
            return;
        }

        try {
            $this->processCapsule($capsule, 0);
        } catch (WebTransportHttp2ProtocolException $exception) {
            $this->failProtocol($exception->http2ErrorCode, $exception->getMessage());

            throw new Http3Exception($exception->getMessage(), 0, $exception);
        } catch (Http3Exception|QuicException $exception) {
            $this->failProtocol(WebTransportHttp2Settings::WT_ERROR, $exception->getMessage());

            throw new Http3Exception('Malformed WebTransport capsule', 0, $exception);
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
        if ($maxData < 0 || $maxData > WebTransportHttp2Settings::MAX_VARINT) {
            throw new Http3Exception('WebTransport maximum data must be a non-negative varint');
        }

        if ($maxData <= $this->recvMaxData) {
            throw new Http3Exception('WebTransport maximum data must strictly increase');
        }

        $this->recvMaxData = $maxData;
        $this->sendCapsule(WebTransportCapsule::MAX_DATA, VarInt::encode($maxData));
    }

    public function grantMaxStreams(bool $bidirectional, int $maxStreams): void
    {
        if ($maxStreams < 0 || $maxStreams > WebTransportHttp2Settings::MAX_STREAM_COUNT) {
            throw new Http3Exception('WebTransport maximum streams must be in range 0..2^60');
        }

        $current = $bidirectional ? $this->recvMaxStreamsBidi : $this->recvMaxStreamsUni;

        if ($maxStreams <= $current) {
            throw new Http3Exception('WebTransport maximum streams must strictly increase');
        }

        if ($bidirectional) {
            $this->recvMaxStreamsBidi = $maxStreams;
            $type = WebTransportCapsule::MAX_STREAMS_BIDI;
        } else {
            $this->recvMaxStreamsUni = $maxStreams;
            $type = WebTransportCapsule::MAX_STREAMS_UNI;
        }

        $this->sendCapsule($type, VarInt::encode($maxStreams));
    }

    public function grantMaxStreamData(int $streamId, int $maxStreamData): void
    {
        if ($maxStreamData < 0 || $maxStreamData > WebTransportHttp2Settings::MAX_VARINT) {
            throw new Http3Exception('WebTransport maximum stream data must be a non-negative varint');
        }

        $stream = $this->streams[$streamId] ?? null;

        if ($stream === null || !$stream->canRead() || $stream->isRemoteSendClosed()) {
            throw new Http3Exception('Unknown or inactive WebTransport stream: ' . $streamId);
        }

        if ($stream->hasSentStopSending()) {
            throw new Http3Exception('Cannot send MAX_STREAM_DATA after STOP_SENDING');
        }

        if ($maxStreamData <= $stream->receiveMaxStreamData()) {
            throw new Http3Exception('WebTransport maximum stream data must strictly increase');
        }

        $stream->grantReceiveLimit($maxStreamData);
        $this->ensureLocalStreamOpened($stream);
        $this->sendCapsule(
            WebTransportCapsule::MAX_STREAM_DATA,
            VarInt::encode($streamId) . VarInt::encode($maxStreamData),
        );
    }

    public function beforeSendData(int $length): void
    {
        if ($this->closed) {
            throw new Http3Exception('WebTransport session is closed');
        }

        if ($length < 0) {
            throw new Http3Exception('WebTransport write length must not be negative');
        }

        if ($this->sendDataSent + $length > $this->sendMaxData) {
            $this->sendDataBlocked();

            throw new Http3Exception('WebTransport session data limit exceeded');
        }

        $this->sendDataSent += $length;
    }

    public function assertCanSendStreamData(Http2WebTransportStream $stream, int $length): void
    {
        if ($length < 0) {
            throw new Http3Exception('WebTransport write length must not be negative');
        }

        $sessionBlocked = $this->sendDataSent + $length > $this->sendMaxData;
        $streamBlocked = $stream->sentDataBytes() + $length > $stream->sendMaxStreamData();

        if ($sessionBlocked) {
            $this->sendDataBlocked();
        }

        if ($streamBlocked) {
            $this->sendStreamDataBlocked($stream->id(), $stream->sendMaxStreamData());
        }

        if ($sessionBlocked) {
            throw new Http3Exception('WebTransport session data limit exceeded');
        }

        if ($streamBlocked) {
            throw new Http3Exception('WebTransport stream data limit exceeded');
        }
    }

    public function recordSentStreamData(int $length): void
    {
        $this->sendDataSent += $length;
    }

    public function sendStreamDataCapsules(int $streamId, string $data, bool $fin = false): void
    {
        $streamIdBytes = VarInt::encode($streamId);
        $length = \strlen($data);
        $offset = 0;
        $markedOpened = false;

        while ($offset < $length) {
            $chunk = \substr($data, $offset, self::MAX_STREAM_DATA_CAPSULE_CHUNK);
            $offset += \strlen($chunk);
            $type = ($fin && $offset >= $length) ? WebTransportCapsule::STREAM_FIN : WebTransportCapsule::STREAM;
            $this->sendCapsule($type, $streamIdBytes . $chunk);

            if (!$markedOpened) {
                $this->markLocalStreamOpened($streamId);
                $markedOpened = true;
            }
        }
    }

    public function sendStreamFinCapsule(int $streamId): void
    {
        $this->sendCapsule(WebTransportCapsule::STREAM_FIN, VarInt::encode($streamId));
        $this->markLocalStreamOpened($streamId);
    }

    public function sendResetStreamCapsule(int $streamId, int $errorCode, int $reliableSize): void
    {
        $this->assertApplicationErrorCode($errorCode);

        if ($reliableSize < 0 || $reliableSize > WebTransportHttp2Settings::MAX_VARINT) {
            throw new Http3Exception('WebTransport reliable size out of range');
        }

        $this->ensureLocalStreamOpenedById($streamId);
        $this->sendCapsule(
            WebTransportCapsule::RESET_STREAM,
            VarInt::encode($streamId) . VarInt::encode($errorCode) . VarInt::encode($reliableSize),
        );
    }

    public function sendStopSendingCapsule(int $streamId, int $errorCode): void
    {
        $this->assertApplicationErrorCode($errorCode);
        $this->ensureLocalStreamOpenedById($streamId);
        $this->sendCapsule(
            WebTransportCapsule::STOP_SENDING,
            VarInt::encode($streamId) . VarInt::encode($errorCode),
        );
    }

    private function ensureLocalStreamOpened(Http2WebTransportStream $stream): void
    {
        if (!$stream->localInitiated || $stream->isOpenedOnTransport()) {
            return;
        }

        $this->sendCapsule(WebTransportCapsule::STREAM, VarInt::encode($stream->id()));
        $stream->markOpenedOnTransport();
    }

    private function ensureLocalStreamOpenedById(int $streamId): void
    {
        $stream = $this->streams[$streamId] ?? null;

        if ($stream !== null) {
            $this->ensureLocalStreamOpened($stream);
        }
    }

    private function markLocalStreamOpened(int $streamId): void
    {
        $stream = $this->streams[$streamId] ?? null;

        if ($stream !== null && $stream->localInitiated) {
            $stream->markOpenedOnTransport();
        }
    }

    public function releaseTransportCredit(int $bytes): void
    {
        if ($bytes <= 0 || $this->transport->isConnectStreamClosed($this->sessionId)) {
            return;
        }

        $this->transport->releaseStreamCredit($this->sessionId, $bytes);
    }

    public function removeStreamIfClosed(Http2WebTransportStream $stream): void
    {
        if (($this->streams[$stream->streamId] ?? null) === $stream) {
            unset($this->streams[$stream->streamId], $this->sentStreamDataBlocked[$stream->streamId]);
        }
    }

    /**
     * Decodes a chunk of coalesced/partial capsules carried in HTTP/2 DATA
     * frames and returns how many bytes of this chunk were consumed
     * synchronously (and can therefore get HTTP/2 flow-control credit now).
     */
    public function receiveCapsuleData(string $data): int
    {
        $dataLength = \strlen($data);

        if ($this->closed) {
            return $dataLength;
        }

        if ($dataLength === 0) {
            return 0;
        }

        $oldBuffered = $this->capsuleDecoder->bufferedBytes();
        $oldUncredited = \min($this->decoderUncreditedBytes, $oldBuffered);

        try {
            $entries = $this->capsuleDecoder->pushDetailed($data);
        } catch (Http3Exception $exception) {
            $this->failProtocol(WebTransportHttp2Settings::WT_ERROR, $exception->getMessage());

            return 0;
        }

        $position = 0;
        $consumedCurrent = 0;
        $releaseOld = 0;

        foreach ($entries as $entry) {
            $length = $entry['bytes'];
            $start = $position;
            $end = $start + $length;
            $position = $end;
            $uncreditedOld = \max(0, \min($end, $oldUncredited) - $start);
            $oldPart = \max(0, \min($end, $oldBuffered) - $start);
            $currentPart = $length - $oldPart;
            $uncreditedBytes = $uncreditedOld + $currentPart;

            try {
                $consumedSynchronously = $this->processCapsule($entry['capsule'], $uncreditedBytes);
            } catch (WebTransportHttp2ProtocolException $exception) {
                $this->failProtocol($exception->http2ErrorCode, $exception->getMessage());

                return 0;
            } catch (Http3Exception|QuicException $exception) {
                $this->failProtocol(WebTransportHttp2Settings::WT_ERROR, $exception->getMessage());

                return 0;
            }

            if ($consumedSynchronously) {
                $consumedCurrent += $currentPart;
                $releaseOld += $uncreditedOld;
            }

            if ($this->isClosed()) {
                break;
            }
        }

        if ($this->isClosed()) {
            $this->decoderUncreditedBytes = 0;

            return \max(0, $dataLength - ($position > $oldBuffered ? $position - $oldBuffered : 0));
        }

        $decodedCurrent = $position > $oldBuffered ? $position - $oldBuffered : 0;
        $leftoverCurrent = \max(0, $dataLength - $decodedCurrent);
        $newBuffered = $this->capsuleDecoder->bufferedBytes();
        $newUncredited = \min($newBuffered, self::MAX_DECODER_UNCREDITED_BYTES);
        $oldLeftoverUncredited = $entries === [] ? $oldUncredited : 0;
        $additionalWithheldCurrent = \max(0, $newUncredited - $oldLeftoverUncredited);

        if ($additionalWithheldCurrent > $leftoverCurrent) {
            $additionalWithheldCurrent = $leftoverCurrent;
        }

        $consumedCurrent += $leftoverCurrent - $additionalWithheldCurrent;
        $this->decoderUncreditedBytes = $newUncredited;

        if ($releaseOld > 0) {
            try {
                $this->transport->releaseStreamCredit($this->sessionId, $releaseOld);
            } catch (Throwable) {
                // Transport closed concurrently; no credit accounting remains.
            }
        }

        return \min($dataLength, $consumedCurrent);
    }

    public function assertApplicationErrorCode(int $errorCode): void
    {
        if ($errorCode < 0 || $errorCode > WebTransportHttp2Settings::MAX_ERROR_CODE) {
            throw new Http3Exception('WebTransport error code must be an unsigned 32-bit integer');
        }
    }

    private function processCapsule(Capsule $capsule, int $rawBytes): bool
    {
        $value = $capsule->value;
        $offset = 0;

        switch ($capsule->type) {
            case WebTransportCapsule::PADDING:
                // Receivers are not obligated to verify padding contents.
                return true;
            case WebTransportCapsule::DATAGRAM:
                $this->deliverDatagram($value);

                return true;
            case WebTransportCapsule::MAX_DATA:
                $max = $this->decodeVarInt($value, $offset);
                $this->assertCapsuleEnd($offset, $value);

                if ($max <= $this->sendMaxData) {
                    throw $this->flowError('WT_MAX_DATA must strictly increase');
                }

                $this->sendMaxData = $max;
                $this->sentDataBlocked = null;

                return true;
            case WebTransportCapsule::MAX_STREAM_DATA:
                $streamId = $this->decodeVarInt($value, $offset);
                $max = $this->decodeVarInt($value, $offset);
                $this->assertCapsuleEnd($offset, $value);
                $stream = $this->requireStream($streamId);

                if (!$stream->canWrite() || $stream->isLocalSendClosed()) {
                    throw $this->streamStateError('WT_MAX_STREAM_DATA for non-writable stream');
                }

                if ($stream->hasReceivedStopSending()) {
                    throw $this->streamStateError('WT_MAX_STREAM_DATA received after STOP_SENDING');
                }

                if ($max <= $stream->sendMaxStreamData()) {
                    throw $this->flowError('WT_MAX_STREAM_DATA must strictly increase');
                }

                $stream->increaseSendLimit($max);
                unset($this->sentStreamDataBlocked[$streamId]);

                return true;
            case WebTransportCapsule::MAX_STREAMS_BIDI:
            case WebTransportCapsule::MAX_STREAMS_UNI:
                $max = $this->decodeVarInt($value, $offset);
                $this->assertCapsuleEnd($offset, $value);

                if ($max > WebTransportHttp2Settings::MAX_STREAM_COUNT) {
                    throw $this->flowError('WT_MAX_STREAMS exceeds 2^60');
                }

                if ($capsule->type === WebTransportCapsule::MAX_STREAMS_BIDI) {
                    if ($max <= $this->sendMaxStreamsBidi) {
                        throw $this->flowError('WT_MAX_STREAMS (bidi) must strictly increase');
                    }

                    $this->sendMaxStreamsBidi = $max;
                    $this->sentStreamsBlockedBidi = null;
                } else {
                    if ($max <= $this->sendMaxStreamsUni) {
                        throw $this->flowError('WT_MAX_STREAMS (uni) must strictly increase');
                    }

                    $this->sendMaxStreamsUni = $max;
                    $this->sentStreamsBlockedUni = null;
                }

                return true;
            case WebTransportCapsule::DATA_BLOCKED:
                $limit = $this->decodeVarInt($value, $offset);
                $this->assertCapsuleEnd($offset, $value);
                $this->blockedDataLimit = $limit;
                $this->emitBlocked(self::BLOCKED_DATA, $limit);

                return true;
            case WebTransportCapsule::STREAM_DATA_BLOCKED:
                $streamId = $this->decodeVarInt($value, $offset);
                $limit = $this->decodeVarInt($value, $offset);
                $this->assertCapsuleEnd($offset, $value);
                $stream = $this->requireStream($streamId);

                if ($stream->isRemoteSendClosed() || !$stream->canRead()) {
                    throw $this->streamStateError('WT_STREAM_DATA_BLOCKED for inactive stream');
                }

                $stream->recordBlockedSendLimit($limit);
                $this->emitBlocked(self::BLOCKED_STREAM_DATA, $limit);

                return true;
            case WebTransportCapsule::STREAMS_BLOCKED_BIDI:
            case WebTransportCapsule::STREAMS_BLOCKED_UNI:
                $limit = $this->decodeVarInt($value, $offset);
                $this->assertCapsuleEnd($offset, $value);

                if ($limit > WebTransportHttp2Settings::MAX_STREAM_COUNT) {
                    throw $this->flowError('WT_STREAMS_BLOCKED exceeds 2^60');
                }

                if ($capsule->type === WebTransportCapsule::STREAMS_BLOCKED_BIDI) {
                    $this->blockedStreamsBidiLimit = $limit;
                    $this->emitBlocked(self::BLOCKED_STREAMS_BIDI, $limit);
                } else {
                    $this->blockedStreamsUniLimit = $limit;
                    $this->emitBlocked(self::BLOCKED_STREAMS_UNI, $limit);
                }

                return true;
            case WebTransportCapsule::RESET_STREAM:
                $streamId = $this->decodeVarInt($value, $offset);
                $errorCode = $this->decodeVarInt($value, $offset);
                $reliableSize = $this->decodeVarInt($value, $offset);
                $this->assertCapsuleEnd($offset, $value);

                if ($errorCode > WebTransportHttp2Settings::MAX_ERROR_CODE) {
                    throw $this->protocolError(WebTransportHttp2Settings::WT_ERROR, 'WT_RESET_STREAM error code exceeds 32 bits');
                }

                $stream = $this->requireStream($streamId);

                if (!$stream->canRead() || $stream->isRemoteSendClosed()) {
                    throw $this->streamStateError('WT_RESET_STREAM for stream in invalid state');
                }

                if ($reliableSize !== $stream->receivedDataBytes()) {
                    throw $this->streamStateError('WT_RESET_STREAM reliable size mismatch');
                }

                $stream->markRemoteReset($errorCode, $reliableSize);

                return true;
            case WebTransportCapsule::STOP_SENDING:
                $streamId = $this->decodeVarInt($value, $offset);
                $errorCode = $this->decodeVarInt($value, $offset);
                $this->assertCapsuleEnd($offset, $value);

                if ($errorCode > WebTransportHttp2Settings::MAX_ERROR_CODE) {
                    throw $this->protocolError(WebTransportHttp2Settings::WT_ERROR, 'WT_STOP_SENDING error code exceeds 32 bits');
                }

                $stream = $this->requireStream($streamId);

                if (!$stream->canWrite() || $stream->hasReceivedStopSending()) {
                    throw $this->streamStateError('WT_STOP_SENDING for stream in invalid state or duplicate');
                }

                $stream->markStopSendingReceived($errorCode);

                return true;
            case WebTransportCapsule::STREAM:
            case WebTransportCapsule::STREAM_FIN:
                $streamId = $this->decodeVarInt($value, $offset);
                $streamData = $offset >= \strlen($value) ? '' : \substr($value, $offset);
                $fin = $capsule->type === WebTransportCapsule::STREAM_FIN;

                return $this->handleIncomingStreamCapsule($streamId, $streamData, $fin, $rawBytes);
            case WebTransportCapsule::CLOSE_SESSION:
                [$errorCode, $reason] = $this->parseClosePayload($value);
                $this->markRemoteClosed($errorCode, $reason, true);

                return true;
            case WebTransportCapsule::DRAIN_SESSION:
                if ($value !== '') {
                    throw $this->protocolError(WebTransportHttp2Settings::WT_ERROR, 'WT_DRAIN_SESSION payload must be empty');
                }

                $this->markRemoteDraining(null, '');

                return true;
            default:
                // Unknown capsule types are ignored.
                return true;
        }
    }

    private function handleIncomingStreamCapsule(int $streamId, string $data, bool $fin, int $rawBytes): bool
    {
        if ($streamId < 0 || $streamId > WebTransportHttp2Settings::MAX_VARINT) {
            throw $this->streamStateError('Invalid WebTransport stream ID');
        }

        $length = \strlen($data);
        $isNewStream = false;
        $initiatorBit = $streamId & 0x01;
        $localInitiatorBit = $this->isServer ? 1 : 0;
        $remoteInitiated = $initiatorBit !== $localInitiatorBit;
        $unidirectional = ($streamId & 0x02) !== 0;

        if (!$remoteInitiated && $unidirectional) {
            throw $this->streamStateError('Peer sent data on a locally-initiated unidirectional stream');
        }

        if (!$remoteInitiated) {
            $stream = $this->streams[$streamId] ?? null;

            if ($stream === null) {
                throw $this->streamStateError('WT_STREAM for unknown or closed stream: ' . $streamId);
            }

            if ($stream->isRemoteSendClosed()) {
                throw $this->streamStateError('WT_STREAM after FIN or reset');
            }
        } else {
            $stream = $this->streams[$streamId] ?? null;
            $streamIndex = ($streamId >> 2) + 1;
            $highWater = $unidirectional ? $this->remoteUniHighWater : $this->remoteBidiHighWater;
            $streamLimit = $unidirectional ? $this->recvMaxStreamsUni : $this->recvMaxStreamsBidi;

            if ($stream === null) {
                if ($streamIndex <= $highWater) {
                    throw $this->streamStateError('WT_STREAM for closed stream: ' . $streamId);
                }

                if ($streamIndex > $streamLimit) {
                    throw $this->flowError('Peer opened a WebTransport stream over the limit');
                }

                $implicitNew = $streamIndex - $highWater;

                if (\count($this->streams) + $implicitNew > self::MAX_TRACKED_STREAMS) {
                    throw $this->protocolError(WebTransportHttp2Settings::WT_ERROR, 'WebTransport session stream limit reached');
                }

                if ($this->recvDataReceived + $length > $this->recvMaxData) {
                    throw $this->flowError('WebTransport session data limit exceeded');
                }

                $initialStreamLimit = $unidirectional
                    ? $this->recvMaxStreamDataUni
                    : $this->recvMaxStreamDataRemoteBidi;

                if ($length > $initialStreamLimit) {
                    throw $this->flowError('WebTransport stream data limit exceeded');
                }

                for ($index = $highWater + 1; $index <= $streamIndex; $index++) {
                    $newId = (($index - 1) << 2) | ($initiatorBit) | ($unidirectional ? 0x02 : 0x00);
                    $newStream = $this->createStream($newId, true, $unidirectional);
                    $this->registerIncomingStream($newStream);
                }

                $stream = $this->streams[$streamId] ?? null;

                if ($stream === null) {
                    throw $this->protocolError(WebTransportHttp2Settings::WT_ERROR, 'Failed to create WebTransport stream');
                }

                $isNewStream = true;

                if ($unidirectional) {
                    $this->remoteUniHighWater = $streamIndex;
                } else {
                    $this->remoteBidiHighWater = $streamIndex;
                }
            } else {
                if ($stream->isRemoteSendClosed()) {
                    throw $this->streamStateError('WT_STREAM after FIN or reset');
                }
            }
        }

        if ($data === '' && !$fin) {
            // Empty WT_STREAM is only valid when it opens a stream.
            if ($isNewStream) {
                return true;
            }

            throw $this->streamStateError('Empty WT_STREAM does not open or close a stream');
        }

        if ($this->recvDataReceived + $length > $this->recvMaxData) {
            throw $this->flowError('WebTransport session data limit exceeded');
        }

        if ($stream->receivedDataBytes() + $length > $stream->receiveMaxStreamData()) {
            throw $this->flowError('WebTransport stream data limit exceeded');
        }

        $this->recvDataReceived += $length;

        return $stream->receive($data, $fin, $rawBytes);
    }

    private function createStream(int $streamId, bool $remoteInitiated, bool $unidirectional): Http2WebTransportStream
    {
        if ($remoteInitiated) {
            $canRead = true;
            $canWrite = !$unidirectional;

            if ($unidirectional) {
                $sendLimit = 0;
                $recvLimit = $this->recvMaxStreamDataUni;
            } else {
                $sendLimit = $this->sendMaxStreamDataRemoteBidi;
                $recvLimit = $this->recvMaxStreamDataRemoteBidi;
            }
        } else {
            $canRead = !$unidirectional;
            $canWrite = true;

            if ($unidirectional) {
                $sendLimit = $this->sendMaxStreamDataUni;
                $recvLimit = 0;
            } else {
                $sendLimit = $this->sendMaxStreamDataLocalBidi;
                $recvLimit = $this->recvMaxStreamDataLocalBidi;
            }
        }

        $stream = new Http2WebTransportStream(
            $this,
            $streamId,
            $this->sessionId,
            $canRead,
            $canWrite,
            !$remoteInitiated,
            !$unidirectional,
            $sendLimit,
            $recvLimit,
        );
        $this->streams[$streamId] = $stream;

        return $stream;
    }

    private function registerIncomingStream(Http2WebTransportStream $stream): void
    {
        if ($this->streamCallbacks === []) {
            if (\count($this->pendingIncomingStreams) >= self::MAX_PENDING_INCOMING_STREAMS) {
                throw $this->protocolError(
                    WebTransportHttp2Settings::WT_ERROR,
                    'WebTransport pending incoming stream limit reached',
                );
            }

            $this->pendingIncomingStreams[] = $stream;

            return;
        }

        foreach ($this->streamCallbacks as $callback) {
            $callback($stream);
        }
    }

    private function requireStream(int $streamId): Http2WebTransportStream
    {
        $stream = $this->streams[$streamId] ?? null;

        if ($stream === null) {
            throw $this->streamStateError('Unknown WebTransport stream: ' . $streamId);
        }

        return $stream;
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

    private function endConnectStream(): void
    {
        try {
            $this->transport->sendData($this->sessionId, $this->sessionId, '', true);
        } catch (Throwable) {
            // The CONNECT stream may already be gone or reset.
        }
    }

    /**
     * @param array<string, int> $limits
     */
    private function applyPeerHeaderLimits(array $limits): void
    {
        if (isset($limits['u'])) {
            $this->sendMaxStreamDataUni = \max($this->sendMaxStreamDataUni, $limits['u']);
        }

        if (isset($limits['bl'])) {
            $this->sendMaxStreamDataRemoteBidi = \max($this->sendMaxStreamDataRemoteBidi, $limits['bl']);
        }

        if (isset($limits['br'])) {
            $this->sendMaxStreamDataLocalBidi = \max($this->sendMaxStreamDataLocalBidi, $limits['br']);
        }

        foreach ($this->streams as $stream) {
            if (!$stream->canWrite()) {
                continue;
            }

            $isRemote = !$stream->localInitiated;

            if ($isRemote) {
                $stream->increaseSendLimit(
                    $stream->bidirectional ? $this->sendMaxStreamDataRemoteBidi : 0,
                );
            } else {
                $stream->increaseSendLimit(
                    $stream->bidirectional ? $this->sendMaxStreamDataLocalBidi : $this->sendMaxStreamDataUni,
                );
            }
        }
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
        if (\strlen($value) < 4) {
            throw $this->protocolError(WebTransportHttp2Settings::WT_ERROR, 'Malformed WT_CLOSE_SESSION payload');
        }

        $unpacked = \unpack('Ncode', \substr($value, 0, 4));

        if ($unpacked === false) {
            throw $this->protocolError(WebTransportHttp2Settings::WT_ERROR, 'Malformed WT_CLOSE_SESSION payload');
        }

        $reason = \substr($value, 4);

        if (\strlen($reason) > self::MAX_CLOSE_REASON_BYTES) {
            throw $this->protocolError(WebTransportHttp2Settings::WT_ERROR, 'WT_CLOSE_SESSION reason exceeds 1024 bytes');
        }

        if ($reason !== '' && \preg_match('//u', $reason) !== 1) {
            throw $this->protocolError(WebTransportHttp2Settings::WT_ERROR, 'WT_CLOSE_SESSION reason is not valid UTF-8');
        }

        return [(int) $unpacked['code'], $reason];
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
        if ($this->closed) {
            return;
        }

        $this->closed = true;
        $this->closedByPeer = $byPeer;
        $this->closeErrorCode = $errorCode;
        $this->closeReason = $reason;
        $this->pendingDatagrams = [];
        $this->pendingDatagramBytes = 0;
        $this->pendingBlockedEvents = [];
        $this->capsuleDecoder->reset();
        $this->decoderUncreditedBytes = 0;

        $allStreams = [];

        foreach ($this->streams as $stream) {
            $allStreams[\spl_object_id($stream)] = $stream;
        }

        foreach ($this->pendingIncomingStreams as $stream) {
            $allStreams[\spl_object_id($stream)] = $stream;
        }

        foreach ($allStreams as $stream) {
            $stream->discardPendingEvents();
        }

        $callbacks = $this->closedCallbacks;
        $this->closedCallbacks = [];
        $this->streams = [];
        $this->pendingIncomingStreams = [];
        $this->sentStreamDataBlocked = [];

        foreach ($callbacks as $callback) {
            $callback($this);
        }
    }

    private function failProtocol(int $http2ErrorCode, string $message): void
    {
        if ($this->closed) {
            return;
        }

        $this->protocolErrorCode = $http2ErrorCode;
        $reason = self::truncateUtf8($message, self::MAX_CLOSE_REASON_BYTES);

        try {
            $this->sendCapsule(
                WebTransportCapsule::CLOSE_SESSION,
                \pack('N', $http2ErrorCode) . $reason,
            );
        } catch (Throwable) {
            // Best effort before resetting the CONNECT stream.
        }

        $this->finishClose($http2ErrorCode, $reason, false);
    }

    private function assertOpen(): void
    {
        if ($this->closed) {
            throw new Http3Exception('WebTransport session is closed');
        }
    }

    private function decodeVarInt(string $value, int &$offset): int
    {
        try {
            $decoded = VarInt::decode($value, $offset);
        } catch (QuicException $exception) {
            throw $this->protocolError(WebTransportHttp2Settings::WT_ERROR, 'Malformed WebTransport capsule varint');
        }

        if ($decoded < 0) {
            throw $this->protocolError(WebTransportHttp2Settings::WT_ERROR, 'Malformed WebTransport capsule varint');
        }

        return $decoded;
    }

    private function assertCapsuleEnd(int $offset, string $value): void
    {
        if ($offset !== \strlen($value)) {
            throw $this->protocolError(WebTransportHttp2Settings::WT_ERROR, 'Trailing bytes in WebTransport capsule');
        }
    }

    private function protocolError(int $http2ErrorCode, string $message): WebTransportHttp2ProtocolException
    {
        return new WebTransportHttp2ProtocolException($http2ErrorCode, $message);
    }

    private function streamStateError(string $message): WebTransportHttp2ProtocolException
    {
        return new WebTransportHttp2ProtocolException(WebTransportHttp2Settings::WT_STREAM_STATE_ERROR, $message);
    }

    private function flowError(string $message): WebTransportHttp2ProtocolException
    {
        return new WebTransportHttp2ProtocolException(WebTransportHttp2Settings::WT_FLOW_CONTROL_ERROR, $message);
    }

    private static function truncateUtf8(string $value, int $maxBytes): string
    {
        if (\strlen($value) <= $maxBytes) {
            return \preg_match('//u', $value) === 1 ? $value : '';
        }

        $cut = \substr($value, 0, $maxBytes);

        while ($cut !== '' && \preg_match('//u', $cut) !== 1) {
            $cut = \substr($cut, 0, -1);
        }

        return $cut;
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
