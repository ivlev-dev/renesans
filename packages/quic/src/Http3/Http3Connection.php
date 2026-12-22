<?php

declare(strict_types=1);

namespace Renesans\Quic\Http3;

use Renesans\Quic\QuicConnection;
use Renesans\Quic\QuicException;
use Renesans\Quic\VarInt;
use Renesans\Quic\WebTransport\WebTransportCapsule;
use Renesans\Quic\WebTransport\WebTransportSession;

/**
 * Minimal HTTP/3 connection layer over QuicConnection, with QPACK literal
 * headers, extended CONNECT and WebTransport-h3 draft session support.
 */
final class Http3Connection
{
    private const string KIND_PENDING = 'pending';
    private const string KIND_CONTROL = 'control';
    private const string KIND_REQUEST = 'request';
    private const string KIND_WT = 'wt';
    private const string KIND_IGNORED = 'ignored';

    private bool $initialized = false;

    private bool $ready = false;

    private int $controlStreamId = 0;

    /** @var array<int, int> */
    private array $localSettings;

    /** @var array<int, int> */
    private array $peerSettings = [];

    /** @var array<int, string> */
    private array $streamKinds = [];

    /** @var array<int, string> */
    private array $streamBuffers = [];

    /** @var array<int, bool> */
    private array $streamFins = [];

    /** @var array<int, Http3FrameParser> */
    private array $streamParsers = [];

    /** @var array<int, int> */
    private array $streamSessions = [];

    /** @var array<int, Http3Request> */
    private array $requests = [];

    /** @var array<int, Http3Response> */
    private array $responses = [];

    /** @var array<int, list<callable(Http3Response): void>> */
    private array $responseCallbacks = [];

    /** @var list<callable(Http3Request): void> */
    private array $requestCallbacks = [];

    /** @var list<callable(Http3Connection): void> */
    private array $readyCallbacks = [];

    /** @var array<int, WebTransportSession> */
    private array $webTransportSessions = [];

    /** @var array<int, list<string>> */
    private array $pendingDatagrams = [];

    /** @var array<int, list<array{streamId: int, bidirectional: bool, data: string, fin: bool, header: bool}>> */
    private array $pendingWtStreamEvents = [];

    /** @var array<int, string> */
    private array $capsuleBuffers = [];

    private ?WebTransportSession $pendingClientWtSession = null;

    /**
     * @param array<int, int>|null $settings
     */
    public function __construct(
        private readonly QuicConnection $quic,
        private readonly bool $isServer,
        ?array $settings = null,
    ) {
        $this->localSettings = $settings ?? [
            Http3Setting::ENABLE_CONNECT_PROTOCOL => 1,
            Http3Setting::H3_DATAGRAM => 1,
            Http3Setting::WT_ENABLED => 1,
            Http3Setting::WT_INITIAL_MAX_STREAMS_UNI => 100,
            Http3Setting::WT_INITIAL_MAX_STREAMS_BIDI => 100,
            Http3Setting::WT_INITIAL_MAX_DATA => 1_048_576,
        ];
        $this->quic->onStreamData($this->handleStreamData(...));
        $this->quic->onDatagram($this->handleDatagram(...));
        $this->quic->onConnected(function (): void {
            $this->initialize();
        });

        if ($this->quic->isConnected()) {
            $this->initialize();
        }
    }

    public function isServer(): bool
    {
        return $this->isServer;
    }

    public function quic(): QuicConnection
    {
        return $this->quic;
    }

    public function isReady(): bool
    {
        return $this->ready;
    }

    /**
     * @return array<int, int>
     */
    public function peerSettings(): array
    {
        return $this->peerSettings;
    }

    /**
     * @return array<int, int>
     */
    public function localSettings(): array
    {
        return $this->localSettings;
    }

    /**
     * @param callable(Http3Request): void $callback
     */
    public function onRequest(callable $callback): self
    {
        $this->requestCallbacks[] = $callback;

        return $this;
    }

    /**
     * @param callable(Http3Connection): void $callback
     */
    public function onReady(callable $callback): self
    {
        if ($this->ready) {
            $callback($this);

            return $this;
        }

        $this->readyCallbacks[] = $callback;

        return $this;
    }

    /**
     * @param array<string|int, mixed> $headers
     * @param (callable(Http3Response): void)|null $onResponse
     */
    public function request(
        string $method,
        string $path,
        array $headers = [],
        string $body = '',
        bool $fin = true,
        ?string $protocol = null,
        ?callable $onResponse = null,
        string $authority = 'localhost',
        bool $schemeHttps = true,
    ): int {
        $this->assertInitialized();
        $streamId = $this->quic->openBidirectionalStream();
        $pairs = [
            [':method', $method],
            [':scheme', $schemeHttps ? 'https' : 'http'],
            [':authority', $authority],
            [':path', $path],
        ];

        if ($protocol !== null) {
            $pairs[] = [':protocol', $protocol];
        }

        foreach ($this->normalizeHeaders($headers) as $pair) {
            $pairs[] = $pair;
        }

        $bytes = Http3FrameCodec::encodeFrame(Http3FrameType::HEADERS, QPack::encode($pairs));

        if ($body !== '') {
            $bytes .= Http3FrameCodec::encodeFrame(Http3FrameType::DATA, $body);
        }

        $this->registerRequestStream($streamId, $onResponse);
        $this->quic->writeStream($streamId, $bytes, $fin);

        return $streamId;
    }

    /**
     * @param array<string|int, mixed> $headers
     */
    public function respond(
        int $streamId,
        int $status,
        array $headers = [],
        string $body = '',
        bool $fin = true,
    ): void {
        $pairs = [[':status', (string) $status]];

        foreach ($this->normalizeHeaders($headers) as $pair) {
            $pairs[] = $pair;
        }

        $bytes = Http3FrameCodec::encodeFrame(Http3FrameType::HEADERS, QPack::encode($pairs));

        if ($body !== '') {
            $bytes .= Http3FrameCodec::encodeFrame(Http3FrameType::DATA, $body);
        }

        $this->quic->writeStream($streamId, $bytes, $fin);
    }

    /**
     * @param array<string|int, mixed> $headers
     */
    public function openWebTransportSession(string $authority, string $path, array $headers = []): WebTransportSession
    {
        if ($this->isServer) {
            throw new Http3Exception('Server cannot initiate a WebTransport session');
        }

        if (!$this->ready) {
            throw new Http3Exception('HTTP/3 peer SETTINGS are not available');
        }

        if (!$this->supportsWebTransport()) {
            throw new Http3Exception('Peer does not advertise WebTransport over HTTP/3 support');
        }

        $streamId = $this->request(
            'CONNECT',
            $path,
            $headers,
            '',
            false,
            'webtransport-h3',
            null,
            $authority,
        );
        $session = new WebTransportSession($this, $streamId, false);
        $this->webTransportSessions[$streamId] = $session;
        $this->pendingClientWtSession = $session;

        return $session;
    }

    /**
     * @param array<string|int, mixed> $headers
     */
    public function acceptWebTransport(Http3Request $request, array $headers = []): WebTransportSession
    {
        if (!$this->isServer) {
            throw new Http3Exception('Only server can accept WebTransport sessions');
        }

        if ($request->protocol !== 'webtransport-h3') {
            throw new Http3Exception('Request is not a WebTransport-h3 extended CONNECT');
        }

        $sessionId = $request->streamId;

        if (($sessionId & 0x03) !== 0x00) {
            throw new Http3Exception('WebTransport session ID must be a client-initiated bidirectional stream');
        }

        $session = new WebTransportSession($this, $sessionId, true);
        $this->registerWebTransportSession($session);
        $session->markEstablished();
        $this->respond($sessionId, 200, $headers, '', false);

        return $session;
    }

    public function registerWebTransportSession(WebTransportSession $session): void
    {
        $id = $session->sessionId;
        $this->webTransportSessions[$id] = $session;

        if (isset($this->pendingDatagrams[$id])) {
            foreach ($this->pendingDatagrams[$id] as $payload) {
                $session->deliverDatagram($payload);
            }

            unset($this->pendingDatagrams[$id]);
        }

        if (isset($this->pendingWtStreamEvents[$id])) {
            foreach ($this->pendingWtStreamEvents[$id] as $event) {
                if ($event['header']) {
                    $session->acceptRemoteStream(
                        $event['streamId'],
                        $event['bidirectional'],
                        $event['data'],
                        $event['fin'],
                    );
                } else {
                    $session->receiveStreamData($event['streamId'], $event['data'], $event['fin']);
                }
            }

            unset($this->pendingWtStreamEvents[$id]);
        }
    }

    public function unregisterWebTransportSession(int $sessionId): void
    {
        unset($this->webTransportSessions[$sessionId]);
    }

    public function webTransportSession(int $sessionId): ?WebTransportSession
    {
        return $this->webTransportSessions[$sessionId] ?? null;
    }

    public function supportsWebTransport(): bool
    {
        $transport = $this->quic->peerTransportParameters();

        return $this->ready
            && ($this->peerSettings[Http3Setting::ENABLE_CONNECT_PROTOCOL] ?? 0) === 1
            && ($this->peerSettings[Http3Setting::H3_DATAGRAM] ?? 0) === 1
            && ($this->peerSettings[Http3Setting::WT_ENABLED] ?? 0) === 1
            && $transport !== null
            && $transport->maxDatagramFrameSize !== null
            && $transport->maxDatagramFrameSize > 0;
    }

    public function openBidirectionalStream(): int
    {
        return $this->quic->openBidirectionalStream();
    }

    public function openUnidirectionalStream(): int
    {
        return $this->quic->openUnidirectionalStream();
    }

    public function writeStream(int $streamId, string $data, bool $fin = false): void
    {
        $this->quic->writeStream($streamId, $data, $fin);
    }

    public function finishStream(int $streamId): void
    {
        $this->quic->writeStream($streamId, '', true);
    }

    /**
     * @return list<string>
     */
    public function flush(): array
    {
        return $this->quic->flush();
    }

    public function registerWebTransportStream(int $sessionId, int $streamId): void
    {
        $this->streamKinds[$streamId] = self::KIND_WT;
        $this->streamSessions[$streamId] = $sessionId;
    }

    public function sendWebTransportDatagram(int $sessionId, string $payload): void
    {
        if (($sessionId & 0x03) !== 0x00) {
            throw new Http3Exception('Invalid WebTransport session ID');
        }

        if (!$this->supportsWebTransport()) {
            throw new Http3Exception('WebTransport datagrams are not negotiated');
        }

        $this->quic->sendDatagram(VarInt::encode(\intdiv($sessionId, 4)) . $payload);
    }

    public function sendWebTransportCapsule(int $sessionId, int $type, string $value): void
    {
        $frame = Http3FrameCodec::encodeFrame(
            Http3FrameType::DATA,
            CapsuleCodec::encode(new Capsule($type, $value)),
        );
        $this->quic->writeStream($sessionId, $frame, false);
    }

    public function resetWebTransportStream(int $sessionId, int $streamId, int $errorCode, int $reliableSize): void
    {
        $this->quic->resetStreamAt($streamId, $errorCode, $reliableSize);
    }

    private function initialize(): void
    {
        if ($this->initialized) {
            return;
        }

        $this->initialized = true;
        $this->controlStreamId = $this->quic->openUnidirectionalStream();
        $this->streamKinds[$this->controlStreamId] = self::KIND_IGNORED;
        $settings = Http3FrameCodec::encodeFrame(
            Http3FrameType::SETTINGS,
            Http3Settings::encode($this->localSettings),
        );
        $this->quic->writeStream($this->controlStreamId, VarInt::encode(0x00) . $settings, false);
    }

    private function handleStreamData(int $streamId, string $data, bool $fin): void
    {
        $kind = $this->streamKinds[$streamId] ?? self::KIND_PENDING;

        if ($kind === self::KIND_PENDING) {
            $this->streamKinds[$streamId] = self::KIND_PENDING;
            $this->streamBuffers[$streamId] = ($this->streamBuffers[$streamId] ?? '') . $data;
            $this->streamFins[$streamId] = ($this->streamFins[$streamId] ?? false) || $fin;
            $this->classifyRemoteStream($streamId);

            return;
        }

        if ($kind === self::KIND_IGNORED) {
            return;
        }

        if ($kind === self::KIND_WT) {
            $this->routeWebTransportData($streamId, $data, $fin);

            return;
        }

        if ($kind === self::KIND_CONTROL) {
            $this->processControlData($streamId, $data);

            return;
        }

        if ($kind === self::KIND_REQUEST) {
            $this->processRequestStreamData($streamId, $data, $fin);
        }
    }

    private function classifyRemoteStream(int $streamId): void
    {
        $buffer = $this->streamBuffers[$streamId] ?? '';
        $fin = $this->streamFins[$streamId] ?? false;
        $consumed = 0;
        $first = self::tryReadVarInt($buffer, 0, $consumed);

        if ($first === null) {
            return;
        }

        $streamIdBits = $streamId & 0x03;
        $isUnidirectional = ($streamIdBits & 0x02) !== 0;
        $remoteInitiated = ($streamId & 1) === ($this->isServer ? 0 : 1);

        if (!$remoteInitiated) {
            $this->streamKinds[$streamId] = self::KIND_IGNORED;
            unset($this->streamBuffers[$streamId], $this->streamFins[$streamId]);

            return;
        }

        if ($isUnidirectional) {
            if ($first === 0x00) {
                $this->streamKinds[$streamId] = self::KIND_CONTROL;
                $this->streamParsers[$streamId] = new Http3FrameParser();
                $remaining = \substr($buffer, $consumed);
                unset($this->streamBuffers[$streamId], $this->streamFins[$streamId]);
                $this->processControlData($streamId, $remaining);

                return;
            }

            if ($first === 0x54) {
                $consumedSession = 0;
                $sessionId = self::tryReadVarInt($buffer, $consumed, $consumedSession);

                if ($sessionId === null) {
                    return;
                }

                $this->streamKinds[$streamId] = self::KIND_WT;
                $this->streamSessions[$streamId] = $sessionId;
                $remaining = \substr($buffer, $consumed + $consumedSession);
                unset($this->streamBuffers[$streamId], $this->streamFins[$streamId]);
                $this->openAndRouteWebTransportStream($streamId, $sessionId, false, $remaining, $fin);

                return;
            }

            $this->streamKinds[$streamId] = self::KIND_IGNORED;
            unset($this->streamBuffers[$streamId], $this->streamFins[$streamId]);

            return;
        }

        if ($first === 0x41) {
            $consumedSession = 0;
            $sessionId = self::tryReadVarInt($buffer, $consumed, $consumedSession);

            if ($sessionId === null) {
                return;
            }

            $this->streamKinds[$streamId] = self::KIND_WT;
            $this->streamSessions[$streamId] = $sessionId;
            $remaining = \substr($buffer, $consumed + $consumedSession);
            unset($this->streamBuffers[$streamId], $this->streamFins[$streamId]);
            $this->openAndRouteWebTransportStream($streamId, $sessionId, true, $remaining, $fin);

            return;
        }

        if (!$this->isServer) {
            throw new Http3Exception('Unexpected server-initiated bidirectional stream');
        }

        $this->streamKinds[$streamId] = self::KIND_REQUEST;
        $this->streamParsers[$streamId] = new Http3FrameParser();
        unset($this->streamBuffers[$streamId], $this->streamFins[$streamId]);
        $this->processRequestStreamData($streamId, $buffer, $fin);
    }

    private function openAndRouteWebTransportStream(
        int $streamId,
        int $sessionId,
        bool $bidirectional,
        string $data,
        bool $fin,
    ): void {
        $session = $this->webTransportSessions[$sessionId] ?? null;

        if ($session === null) {
            $this->pendingWtStreamEvents[$sessionId][] = [
                'streamId' => $streamId,
                'bidirectional' => $bidirectional,
                'data' => $data,
                'fin' => $fin,
                'header' => true,
            ];

            return;
        }

        $session->acceptRemoteStream($streamId, $bidirectional, $data, $fin);
    }

    private function routeWebTransportData(int $streamId, string $data, bool $fin): void
    {
        $sessionId = $this->streamSessions[$streamId] ?? null;

        if ($sessionId === null) {
            throw new Http3Exception('WebTransport stream has no session');
        }

        $session = $this->webTransportSessions[$sessionId] ?? null;

        if ($session === null) {
            $this->pendingWtStreamEvents[$sessionId][] = [
                'streamId' => $streamId,
                'bidirectional' => false,
                'data' => $data,
                'fin' => $fin,
                'header' => false,
            ];

            return;
        }

        $session->receiveStreamData($streamId, $data, $fin);
    }

    private function processControlData(int $streamId, string $data): void
    {
        $parser = $this->streamParsers[$streamId] ?? new Http3FrameParser();
        $this->streamParsers[$streamId] = $parser;

        foreach ($parser->push($data) as $frame) {
            if ($frame->type === Http3FrameType::SETTINGS) {
                $this->peerSettings = Http3Settings::decode($frame->payload);
                $this->ready = true;

                foreach ($this->readyCallbacks as $callback) {
                    $callback($this);
                }

                $this->readyCallbacks = [];
            }
        }
    }

    private function processRequestStreamData(int $streamId, string $data, bool $fin): void
    {
        $parser = $this->streamParsers[$streamId] ?? new Http3FrameParser();
        $this->streamParsers[$streamId] = $parser;

        foreach ($parser->push($data) as $frame) {
            if ($frame->type === Http3FrameType::HEADERS) {
                $this->handleHeadersFrame($streamId, QPack::decode($frame->payload));

                continue;
            }

            if ($frame->type === Http3FrameType::DATA) {
                if (isset($this->requests[$streamId])) {
                    $this->requests[$streamId]->body .= $frame->payload;
                }

                if (isset($this->responses[$streamId])) {
                    $this->responses[$streamId]->body .= $frame->payload;
                }

                if (isset($this->webTransportSessions[$streamId])) {
                    $this->handleWebTransportCapsuleData($streamId, $frame->payload);
                }
            }
        }

        if ($fin) {
            if (isset($this->requests[$streamId])) {
                $this->requests[$streamId]->finished = true;
            }

            if (isset($this->responses[$streamId])) {
                $this->responses[$streamId]->finished = true;
                $this->invokeResponseCallbacks($streamId);
            }

            if (isset($this->webTransportSessions[$streamId])) {
                $this->webTransportSessions[$streamId]->markRemoteClosed();
            }
        }
    }

    /**
     * @param list<array{0: string, 1: string}> $headers
     */
    private function handleHeadersFrame(int $streamId, array $headers): void
    {
        if ($this->isServer) {
            if (isset($this->requests[$streamId])) {
                return;
            }

            $pseudo = [];
            $regular = [];

            foreach ($headers as $pair) {
                if (\str_starts_with($pair[0], ':')) {
                    $pseudo[$pair[0]] = $pair[1];
                } else {
                    $regular[] = $pair;
                }
            }

            foreach ([':method', ':path', ':authority', ':scheme'] as $required) {
                if (!isset($pseudo[$required])) {
                    throw new Http3Exception('Missing HTTP/3 pseudo-header: ' . $required);
                }
            }

            $request = new Http3Request(
                $streamId,
                $pseudo[':method'],
                $pseudo[':path'],
                $pseudo[':authority'],
                $pseudo[':scheme'],
                $pseudo[':protocol'] ?? null,
                $regular,
            );
            $this->requests[$streamId] = $request;

            foreach ($this->requestCallbacks as $callback) {
                $callback($request);
            }

            return;
        }

        $pseudo = [];
        $regular = [];

        foreach ($headers as $pair) {
            if (\str_starts_with($pair[0], ':')) {
                $pseudo[$pair[0]] = $pair[1];
            } else {
                $regular[] = $pair;
            }
        }

        $status = isset($pseudo[':status']) ? (int) $pseudo[':status'] : 0;

        if ($status < 100) {
            throw new Http3Exception('HTTP/3 response has no valid :status');
        }

        $response = new Http3Response($streamId, $status, $regular);

        if ($this->pendingClientWtSession !== null && $this->pendingClientWtSession->sessionId === $streamId) {
            $session = $this->pendingClientWtSession;
            $this->pendingClientWtSession = null;

            if ($status >= 200 && $status < 300) {
                $session->markEstablished();
            } else {
                $session->markRejected();
            }
        }

        $this->responses[$streamId] = $response;
        $this->invokeResponseCallbacks($streamId);
    }

    private function invokeResponseCallbacks(int $streamId): void
    {
        $response = $this->responses[$streamId] ?? null;

        if ($response === null || !isset($this->responseCallbacks[$streamId])) {
            return;
        }

        $callbacks = $this->responseCallbacks[$streamId];
        $this->responseCallbacks[$streamId] = [];

        foreach ($callbacks as $callback) {
            $callback($response);
        }
    }

    private function registerRequestStream(int $streamId, ?callable $onResponse): void
    {
        $this->streamKinds[$streamId] = self::KIND_REQUEST;
        $this->streamParsers[$streamId] = new Http3FrameParser();

        if ($onResponse !== null) {
            $this->responseCallbacks[$streamId][] = $onResponse;
        }
    }

    private function handleWebTransportCapsuleData(int $streamId, string $data): void
    {
        $session = $this->webTransportSessions[$streamId] ?? null;

        if ($session === null) {
            return;
        }

        $buffer = ($this->capsuleBuffers[$streamId] ?? '') . $data;
        $offset = 0;

        while (($capsule = CapsuleCodec::decodeFrom($buffer, $offset)) !== null) {
            if ($capsule->type === WebTransportCapsule::CLOSE_SESSION
                || $capsule->type === WebTransportCapsule::DRAIN_SESSION) {
                $session->markRemoteClosed();

                return;
            }

            $session->handleCapsule($capsule);
        }

        $this->capsuleBuffers[$streamId] = \substr($buffer, $offset);
    }

    private function handleDatagram(string $payload): void
    {
        $offset = 0;

        try {
            $quarterStreamId = VarInt::decode($payload, $offset);
        } catch (QuicException) {
            return;
        }

        $sessionId = $quarterStreamId * 4;
        $applicationPayload = \substr($payload, $offset);
        $session = $this->webTransportSessions[$sessionId] ?? null;

        if ($session === null) {
            $this->pendingDatagrams[$sessionId][] = $applicationPayload;

            return;
        }

        $session->deliverDatagram($applicationPayload);
    }

    private function assertInitialized(): void
    {
        if (!$this->initialized) {
            if ($this->quic->isConnected()) {
                $this->initialize();
            } else {
                throw new Http3Exception('HTTP/3 connection is not initialized');
            }
        }
    }

    /**
     * @param array<string|int, mixed> $headers
     * @return list<array{0: string, 1: string}>
     */
    private function normalizeHeaders(array $headers): array
    {
        $result = [];

        if (\array_is_list($headers)) {
            foreach ($headers as $item) {
                if (!\is_array($item) || !isset($item[0], $item[1]) || !\is_string($item[0]) || !\is_string($item[1])) {
                    throw new Http3Exception('Invalid HTTP/3 header pair');
                }

                $result[] = [$item[0], $item[1]];
            }

            return $result;
        }

        foreach ($headers as $name => $value) {
            if (!\is_string($name)) {
                throw new Http3Exception('HTTP/3 header name must be a string');
            }

            if (\is_array($value)) {
                foreach ($value as $entry) {
                    if (!\is_string($entry)) {
                        throw new Http3Exception('HTTP/3 header value must be a string');
                    }

                    $result[] = [$name, $entry];
                }

                continue;
            }

            if (!\is_string($value)) {
                throw new Http3Exception('HTTP/3 header value must be a string');
            }

            $result[] = [$name, $value];
        }

        return $result;
    }

    private static function tryReadVarInt(string $buffer, int $offset, int &$consumed): ?int
    {
        $length = \strlen($buffer);

        if ($offset >= $length) {
            $consumed = 0;

            return null;
        }

        $first = \ord($buffer[$offset]);
        $width = 1 << ($first >> 6);

        if ($offset + $width > $length) {
            $consumed = 0;

            return null;
        }

        $value = $first & 0x3F;

        for ($index = 1; $index < $width; $index++) {
            $value = ($value << 8) | \ord($buffer[$offset + $index]);
        }

        $consumed = $width;

        return $value;
    }
}
