# Пакет `renesans/quic`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\Quic`, `Renesans\Quic\Congestion`, `Renesans\Quic\Crypto`, `Renesans\Quic\Frame`, `Renesans\Quic\Http3`, `Renesans\Quic\Observability`, `Renesans\Quic\Packet`, `Renesans\Quic\Tls`, `Renesans\Quic\Transport`, `Renesans\Quic\WebTransport`, `Renesans\Quic\WebTransport\Http2`. Публичных типов: 131.

## `Renesans\Quic\Congestion\CongestionController`

**final class** · namespace `Renesans\Quic\Congestion`

Minimal NewReno-style congestion controller (slow start, congestion avoidance, loss response). It accounts for bytes in flight and exposes a simple cwnd limit.

**Methods**

- `public function __construct(int $initialWindow = 14720, int $maxDatagramSize = 1200)`
- `public function bytesInFlight(): int`
- `public function canSend(int $bytes): bool`
- `public function maxDatagramSize(): int`
- `public function onCongestionEvent(): void`
- `public function onPacketSent(int $bytes): void`
- `public function onPacketsAcked(int $bytes): void`
- `public function onPacketsLost(int $bytes): void`
- `public function slowStartThreshold(): int`
- `public function window(): int`

## `Renesans\Quic\Congestion\Pacer`

**final class** · namespace `Renesans\Quic\Congestion`

Simple byte-token-bucket pacer for QUIC 1-RTT sending.

**Methods**

- `public function __construct(float $capacity = 12000.0, float $gain = 1.25, ?float $now = null)`
- `public function canSend(float $now, int $bytes, float $rate): bool`
- `public function canSendBurst(int $bytes): bool`
- `public function delay(float $now, int $bytes, float $rate): float`
- `public function onAck(int $acknowledgedBytes): void`
- `public function onPacketSent(int $bytes): void`
- `public function setCapacity(float $capacity): void`
- `public function tokens(): float`

## `Renesans\Quic\ConnectionId`

**final readonly class** · namespace `Renesans\Quic`

QUIC Connection ID (RFC 9000 Section 5.1): 0..20 bytes in QUIC v1.

**Cases / Constants**

- `public const int MAX_LENGTH = 20`

**Properties**

- `public readonly string $bytes`

**Methods**

- `public function __construct(string $bytes)`
- `public static function empty(): Renesans\Quic\ConnectionId`
- `public function equals(Renesans\Quic\ConnectionId $other): bool`
- `public static function fromHex(string $hex): Renesans\Quic\ConnectionId`
- `public function isEmpty(): bool`
- `public function length(): int`
- `public function toHex(): string`

## `Renesans\Quic\Crypto\Hkdf`

**final class** · namespace `Renesans\Quic\Crypto`

HKDF-SHA256 and TLS 1.3 HKDF-Expand-Label (RFC 5869, RFC 8446 Section 7.1).

**Cases / Constants**

- `public const int HASH_LENGTH = 32`

**Methods**

- `public static function expand(string $prk, string $info, int $length): string`
- `public static function expandLabel(string $secret, string $label, string $context, int $length): string`
- `public static function extract(string $salt, string $ikm): string`

## `Renesans\Quic\Crypto\InitialSecrets`

**final readonly class** · namespace `Renesans\Quic\Crypto`

QUIC v1 Initial secrets and keys (RFC 9001 Section 5.2).

**Properties**

- `public readonly string $clientSecret`
- `public readonly string $serverSecret`

**Methods**

- `public function clientKeys(): Renesans\Quic\Crypto\PacketKeys`
- `public static function derive(Renesans\Quic\ConnectionId $destinationConnectionId): Renesans\Quic\Crypto\InitialSecrets`
- `public static function keysFromSecret(string $secret): Renesans\Quic\Crypto\PacketKeys`
- `public function serverKeys(): Renesans\Quic\Crypto\PacketKeys`

## `Renesans\Quic\Crypto\PacketCipher`

**final class** · namespace `Renesans\Quic\Crypto`

AES-128-GCM QUIC v1 packet protection and header protection (RFC 9001 Section 5).

**Methods**

- `public static function headerMask(string $sample, string $hpKey): string`
- `public static function nonce(string $iv, int $packetNumber): string`
- `public static function open(string $protectedPacket, Renesans\Quic\Crypto\PacketKeys $keys, int $shortDestinationIdLength = 0, int $largestReceived = -1): Renesans\Quic\Packet\Packet`
- `public static function openRaw(string $protectedPacket, Renesans\Quic\Crypto\PacketKeys $keys, int $shortDestinationIdLength = 0, bool $needSourceConnectionId = false, int $largestReceived = -1): array` — Fast path for QuicConnection: validates/decrypts a packet without building destination/token metadata and optional Packet objects.
- `public static function protect(Renesans\Quic\Packet\Packet $packet, Renesans\Quic\Crypto\PacketKeys $keys): string`
- `public static function protectRaw(string $headerBytes, string $payload, int $packetNumber, int $packetNumberLength, bool $isLong, Renesans\Quic\Crypto\PacketKeys $keys): string`

## `Renesans\Quic\Crypto\PacketKeys`

**final readonly class** · namespace `Renesans\Quic\Crypto`

**Properties**

- `public readonly string $hpKey`
- `public readonly string $iv`
- `public readonly string $key`

**Methods**

- `public function __construct(string $key, string $iv, string $hpKey)`

## `Renesans\Quic\Crypto\RetryIntegrity`

**final class** · namespace `Renesans\Quic\Crypto`

QUIC v1 Retry integrity tag (RFC 9000 Section 5.8).

**Methods**

- `public static function computeTag(Renesans\Quic\ConnectionId $originalDestinationId, string $retryPacketWithoutTag): string`
- `public static function sign(Renesans\Quic\ConnectionId $originalDestinationId, Renesans\Quic\ConnectionId $destinationConnectionId, Renesans\Quic\ConnectionId $sourceConnectionId, string $retryToken, int $version = Renesans\Quic\PacketCodec::VERSION_1): Renesans\Quic\Packet\RetryPacket`
- `public static function verify(Renesans\Quic\ConnectionId $originalDestinationId, Renesans\Quic\Packet\RetryPacket $packet): bool`

## `Renesans\Quic\Crypto\StatelessReset`

**final class** · namespace `Renesans\Quic\Crypto`

QUIC stateless reset token and packet helpers (RFC 9000 Section 10.3).

**Cases / Constants**

- `public const int MIN_PACKET_LENGTH = 21`
- `public const int TOKEN_LENGTH = 16`

**Methods**

- `public static function createPacket(string $token, int $maxLength = 64, ?string $random = null): string` — Builds a stateless reset datagram ending with the 16-byte reset token. The prefix is random-looking (fixed bit set, header form 0) so the receiver can only identify the reset by the token tail.
- `public static function createToken(string $secret, string $connectionIdBytes): string`
- `public static function matchesPacket(string $packet, string $expectedToken): bool` — Constant-time verification that a datagram carries the expected stateless reset token and has a plausible short-header shape.
- `public static function verifyToken(string $secret, string $connectionIdBytes, string $token): bool`

## `Renesans\Quic\FrameCodec`

**final class** · namespace `Renesans\Quic`

QUIC v1 frame codec (RFC 9000 Section 19).

**Methods**

- `public static function decode(string $payload, int &$offset = 0): Renesans\Quic\Frame\Frame`
- `public static function decodeAll(string $payload): array`
- `public static function encode(Renesans\Quic\Frame\Frame $frame): string`
- `public static function encodePrefixed(Renesans\Quic\Frame\Frame $frame, string $prefix): string`
- `public static function encodedSize(Renesans\Quic\Frame\Frame $frame): int`

## `Renesans\Quic\Frame\AckEcnCounts`

**final readonly class** · namespace `Renesans\Quic\Frame`

**Properties**

- `public readonly int $ce`
- `public readonly int $ect0`
- `public readonly int $ect1`

**Methods**

- `public function __construct(int $ect0, int $ect1, int $ce)`

## `Renesans\Quic\Frame\AckFrame`

**final readonly class** · namespace `Renesans\Quic\Frame`

- Реализует: `Renesans\Quic\Frame\Frame`

**Properties**

- `public readonly ?Renesans\Quic\Frame\AckEcnCounts $ecn`
- `public readonly array $ackRanges`
- `public readonly int $ackDelay`
- `public readonly int $firstAckRange`
- `public readonly int $largestAcknowledged`

**Methods**

- `public function __construct(int $largestAcknowledged, int $ackDelay = 0, int $firstAckRange = 0, array $ackRanges = [], ?Renesans\Quic\Frame\AckEcnCounts $ecn = null)`

## `Renesans\Quic\Frame\ConnectionCloseFrame`

**final readonly class** · namespace `Renesans\Quic\Frame`

- Реализует: `Renesans\Quic\Frame\Frame`

**Properties**

- `public readonly bool $application`
- `public readonly int $errorCode`
- `public readonly int $frameType`
- `public readonly string $reason`

**Methods**

- `public function __construct(int $errorCode, int $frameType = 0, string $reason = '', bool $application = false)`

## `Renesans\Quic\Frame\CryptoFrame`

**final readonly class** · namespace `Renesans\Quic\Frame`

- Реализует: `Renesans\Quic\Frame\Frame`

**Properties**

- `public readonly int $offset`
- `public readonly string $data`

**Methods**

- `public function __construct(int $offset, string $data)`

## `Renesans\Quic\Frame\DataBlockedFrame`

**final readonly class** · namespace `Renesans\Quic\Frame`

- Реализует: `Renesans\Quic\Frame\Frame`

**Properties**

- `public readonly int $limit`

**Methods**

- `public function __construct(int $limit)`

## `Renesans\Quic\Frame\DatagramFrame`

**final readonly class** · namespace `Renesans\Quic\Frame`

- Реализует: `Renesans\Quic\Frame\Frame`

**Properties**

- `public readonly bool $lengthPresent`
- `public readonly string $data`

**Methods**

- `public function __construct(string $data, bool $lengthPresent = true)`

## `Renesans\Quic\Frame\Frame`

**interface** · namespace `Renesans\Quic\Frame`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Quic\Frame\FrameType`

**final enum** · namespace `Renesans\Quic\Frame`

- Реализует: `BackedEnum`, `UnitEnum`

**Properties**

- `public readonly int $value`
- `public readonly string $name`

**Methods**

- `public static function cases(): array`
- `public static function from(string|int $value): static`
- `public static function isStreamType(int $type): bool`
- `public static function tryFrom(string|int $value): ?static`

## `Renesans\Quic\Frame\HandshakeDoneFrame`

**final readonly class** · namespace `Renesans\Quic\Frame`

- Реализует: `Renesans\Quic\Frame\Frame`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Quic\Frame\MaxDataFrame`

**final readonly class** · namespace `Renesans\Quic\Frame`

- Реализует: `Renesans\Quic\Frame\Frame`

**Properties**

- `public readonly int $maxData`

**Methods**

- `public function __construct(int $maxData)`

## `Renesans\Quic\Frame\MaxStreamDataFrame`

**final readonly class** · namespace `Renesans\Quic\Frame`

- Реализует: `Renesans\Quic\Frame\Frame`

**Properties**

- `public readonly int $maxStreamData`
- `public readonly int $streamId`

**Methods**

- `public function __construct(int $streamId, int $maxStreamData)`

## `Renesans\Quic\Frame\MaxStreamsFrame`

**final readonly class** · namespace `Renesans\Quic\Frame`

- Реализует: `Renesans\Quic\Frame\Frame`

**Properties**

- `public readonly bool $bidirectional`
- `public readonly int $maxStreams`

**Methods**

- `public function __construct(int $maxStreams, bool $bidirectional = true)`

## `Renesans\Quic\Frame\NewConnectionIdFrame`

**final readonly class** · namespace `Renesans\Quic\Frame`

- Реализует: `Renesans\Quic\Frame\Frame`

**Properties**

- `public readonly Renesans\Quic\ConnectionId $connectionId`
- `public readonly int $retirePriorTo`
- `public readonly int $sequenceNumber`
- `public readonly string $statelessResetToken`

**Methods**

- `public function __construct(int $sequenceNumber, int $retirePriorTo, Renesans\Quic\ConnectionId $connectionId, string $statelessResetToken)`

## `Renesans\Quic\Frame\NewTokenFrame`

**final readonly class** · namespace `Renesans\Quic\Frame`

- Реализует: `Renesans\Quic\Frame\Frame`

**Properties**

- `public readonly string $token`

**Methods**

- `public function __construct(string $token)`

## `Renesans\Quic\Frame\PaddingFrame`

**final readonly class** · namespace `Renesans\Quic\Frame`

- Реализует: `Renesans\Quic\Frame\Frame`

**Properties**

- `public readonly int $length`

**Methods**

- `public function __construct(int $length)`

## `Renesans\Quic\Frame\PathChallengeFrame`

**final readonly class** · namespace `Renesans\Quic\Frame`

- Реализует: `Renesans\Quic\Frame\Frame`

**Properties**

- `public readonly string $data`

**Methods**

- `public function __construct(string $data)`

## `Renesans\Quic\Frame\PathResponseFrame`

**final readonly class** · namespace `Renesans\Quic\Frame`

- Реализует: `Renesans\Quic\Frame\Frame`

**Properties**

- `public readonly string $data`

**Methods**

- `public function __construct(string $data)`

## `Renesans\Quic\Frame\PingFrame`

**final readonly class** · namespace `Renesans\Quic\Frame`

- Реализует: `Renesans\Quic\Frame\Frame`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Quic\Frame\ResetStreamAtFrame`

**final readonly class** · namespace `Renesans\Quic\Frame`

- Реализует: `Renesans\Quic\Frame\Frame`

**Properties**

- `public readonly int $errorCode`
- `public readonly int $finalSize`
- `public readonly int $reliableSize`
- `public readonly int $streamId`

**Methods**

- `public function __construct(int $streamId, int $errorCode, int $finalSize, int $reliableSize)`

## `Renesans\Quic\Frame\ResetStreamFrame`

**final readonly class** · namespace `Renesans\Quic\Frame`

- Реализует: `Renesans\Quic\Frame\Frame`

**Properties**

- `public readonly int $errorCode`
- `public readonly int $finalSize`
- `public readonly int $streamId`

**Methods**

- `public function __construct(int $streamId, int $errorCode, int $finalSize)`

## `Renesans\Quic\Frame\RetireConnectionIdFrame`

**final readonly class** · namespace `Renesans\Quic\Frame`

- Реализует: `Renesans\Quic\Frame\Frame`

**Properties**

- `public readonly int $sequenceNumber`

**Methods**

- `public function __construct(int $sequenceNumber)`

## `Renesans\Quic\Frame\StopSendingFrame`

**final readonly class** · namespace `Renesans\Quic\Frame`

- Реализует: `Renesans\Quic\Frame\Frame`

**Properties**

- `public readonly int $errorCode`
- `public readonly int $streamId`

**Methods**

- `public function __construct(int $streamId, int $errorCode)`

## `Renesans\Quic\Frame\StreamDataBlockedFrame`

**final readonly class** · namespace `Renesans\Quic\Frame`

- Реализует: `Renesans\Quic\Frame\Frame`

**Properties**

- `public readonly int $limit`
- `public readonly int $streamId`

**Methods**

- `public function __construct(int $streamId, int $limit)`

## `Renesans\Quic\Frame\StreamFrame`

**final readonly class** · namespace `Renesans\Quic\Frame`

- Реализует: `Renesans\Quic\Frame\Frame`

**Properties**

- `public readonly bool $fin`
- `public readonly bool $lengthPresent`
- `public readonly int $offset`
- `public readonly int $streamId`
- `public readonly string $data`

**Methods**

- `public function __construct(int $streamId, int $offset = 0, string $data = '', bool $fin = false, bool $lengthPresent = true)`
- `public function frameType(): int`

## `Renesans\Quic\Frame\StreamsBlockedFrame`

**final readonly class** · namespace `Renesans\Quic\Frame`

- Реализует: `Renesans\Quic\Frame\Frame`

**Properties**

- `public readonly bool $bidirectional`
- `public readonly int $limit`

**Methods**

- `public function __construct(int $limit, bool $bidirectional = true)`

## `Renesans\Quic\Http3\Capsule`

**final readonly class** · namespace `Renesans\Quic\Http3`

**Properties**

- `public readonly int $type`
- `public readonly string $value`

**Methods**

- `public function __construct(int $type, string $value)`

## `Renesans\Quic\Http3\CapsuleCodec`

**final class** · namespace `Renesans\Quic\Http3`

**Cases / Constants**

- `public const int MAX_CAPSULE_SIZE = 1048576`
- `public const int MAX_HEADER_SIZE = 16`

**Methods**

- `public static function decodeFrom(string $buffer, int &$offset, int $maxSize = self::MAX_CAPSULE_SIZE): ?Renesans\Quic\Http3\Capsule`
- `public static function decodeOne(string $buffer, int $maxSize = self::MAX_CAPSULE_SIZE): ?Renesans\Quic\Http3\Capsule`
- `public static function encode(Renesans\Quic\Http3\Capsule $capsule): string`
- `public static function tryReadFrame(string $buffer, int $offset = 0): ?array`

## `Renesans\Quic\Http3\CapsuleDecoder`

**final class** · namespace `Renesans\Quic\Http3`

Incremental capsule decoder for a WebTransport session stream. Handles partial and coalesced capsules and bounds the buffered amount of data declared by an untrusted peer. A single push may contain any number of complete capsules; only the incomplete trailing capsule is retained.

**Methods**

- `public function __construct(int $maxCapsuleSize = Renesans\Quic\Http3\CapsuleCodec::MAX_CAPSULE_SIZE)`
- `public function bufferedBytes(): int`
- `public function maxCapsuleSize(): int`
- `public function push(string $data): array`
- `public function pushDetailed(string $data): array` — Decodes all complete capsules and returns each capsule together with the number of raw transport bytes it occupied (type + length + value).
- `public function reset(): void`

## `Renesans\Quic\Http3\Http3Connection`

**final class** · namespace `Renesans\Quic\Http3`

Minimal HTTP/3 connection layer over QuicConnection, with QPACK literal headers, extended CONNECT and WebTransport-h3 draft session support.

**Cases / Constants**

- `public const int DEFAULT_MAX_PUSH_ID = 100`

**Methods**

- `public function __construct(Renesans\Quic\QuicConnection $quic, bool $isServer, ?array $settings = null)`
- `public function acceptWebTransport(Renesans\Quic\Http3\Http3Request $request, array $headers = []): Renesans\Quic\WebTransport\WebTransportSession`
- `public function cancelPush(int $pushId, int $errorCode = self::ERROR_REQUEST_CANCELLED): void`
- `public function cancelStream(int $streamId, int $errorCode = 0): void`
- `public function cancelledErrorCode(int $streamId): ?int`
- `public function cancelledStreams(): array`
- `public function failWebTransportSession(int $sessionId, int $errorCode): void`
- `public function finishStream(int $streamId): void`
- `public function flush(): array`
- `public function flushPendingWrites(): int`
- `public function goAway(int $id, int $errorCode = 0): void`
- `public function handleStopSending(int $streamId, int $errorCode = 0): void`
- `public function handleStreamReset(int $streamId, int $errorCode, int $reliableSize = 0): void`
- `public function isGoingAway(): bool`
- `public function isReady(): bool`
- `public function isServer(): bool`
- `public function isStreamCancelled(int $streamId): bool`
- `public function isStreamStopped(int $streamId): bool`
- `public function localGoAwayErrorCode(): int`
- `public function localGoAwayStreamId(): ?int`
- `public function localMaxPushId(): int`
- `public function localSettings(): array`
- `public function nextPushId(): int`
- `public function onCancel(callable $callback): Renesans\Quic\Http3\Http3Connection`
- `public function onGoAway(callable $callback): Renesans\Quic\Http3\Http3Connection`
- `public function onPush(callable $callback): Renesans\Quic\Http3\Http3Connection`
- `public function onPushPromise(callable $callback): Renesans\Quic\Http3\Http3Connection`
- `public function onReady(callable $callback): Renesans\Quic\Http3\Http3Connection`
- `public function onRequest(callable $callback): Renesans\Quic\Http3\Http3Connection`
- `public function openBidirectionalStream(): int`
- `public function openUnidirectionalStream(): int`
- `public function openWebTransportSession(string $authority, string $path, array $headers = []): Renesans\Quic\WebTransport\WebTransportSession`
- `public function peerGoAwayErrorCode(): int`
- `public function peerGoAwayStreamId(): ?int`
- `public function peerMaxPushId(): ?int`
- `public function peerSettings(): array`
- `public function pendingWriteStreamIds(): array`
- `public function pollStreamCancellations(): void`
- `public function push(int $pushId): ?Renesans\Quic\Http3\Http3Push`
- `public function pushPromise(int $requestStreamId, string $method, string $path, array $headers = [], string $body = '', bool $fin = true, int $status = 200, array $responseHeaders = [], string $authority = 'localhost', bool $schemeHttps = true): int`
- `public function pushes(): array`
- `public function queueStreamData(int $streamId, string $data, bool $fin = false): void`
- `public function quic(): Renesans\Quic\QuicConnection`
- `public function registerWebTransportSession(Renesans\Quic\WebTransport\WebTransportSession $session): void`
- `public function registerWebTransportStream(int $sessionId, int $streamId): void`
- `public function request(string $method, string $path, array $headers = [], string $body = '', bool $fin = true, ?string $protocol = null, ?callable $onResponse = null, string $authority = 'localhost', bool $schemeHttps = true, bool $defer = false): int`
- `public function resetWebTransportStream(int $sessionId, int $streamId, int $errorCode, int $reliableSize): void`
- `public function respond(int $streamId, int $status, array $headers = [], string $body = '', bool $fin = true): void`
- `public function sendMaxPushId(int $maxPushId): void`
- `public function sendPriorityUpdate(int $elementId, Renesans\Quic\Http3\Http3Priority $priority, bool $push = false): void`
- `public function sendWebTransportCapsule(int $sessionId, int $type, string $value, bool $fin = false): void`
- `public function sendWebTransportDatagram(int $sessionId, string $payload): void`
- `public function setStreamPriority(int $streamId, int $urgency, bool $incremental = false): void`
- `public function stopStream(int $streamId, int $errorCode = 0): void`
- `public function streamPriority(int $streamId): array`
- `public function streamPriorityObject(int $streamId): Renesans\Quic\Http3\Http3Priority`
- `public function supportsWebTransport(): bool`
- `public function unregisterWebTransportSession(int $sessionId): void`
- `public function webTransportSession(int $sessionId): ?Renesans\Quic\WebTransport\WebTransportSession`
- `public function writeStream(int $streamId, string $data, bool $fin = false): void`

## `Renesans\Quic\Http3\Http3ErrorCode`

**final class** · namespace `Renesans\Quic\Http3`

**Cases / Constants**

- `public const int H3_CLOSED_CRITICAL_STREAM = 260`
- `public const int H3_CONNECT_ERROR = 271`
- `public const int H3_EXCESSIVE_LOAD = 263`
- `public const int H3_FRAME_ERROR = 262`
- `public const int H3_FRAME_UNEXPECTED = 261`
- `public const int H3_GENERAL_PROTOCOL_ERROR = 257`
- `public const int H3_ID_ERROR = 264`
- `public const int H3_INTERNAL_ERROR = 258`
- `public const int H3_MESSAGE_ERROR = 270`
- `public const int H3_MISSING_SETTINGS = 266`
- `public const int H3_NO_ERROR = 256`
- `public const int H3_REQUEST_CANCELLED = 268`
- `public const int H3_REQUEST_INCOMPLETE = 269`
- `public const int H3_REQUEST_REJECTED = 267`
- `public const int H3_SETTINGS_ERROR = 265`
- `public const int H3_STREAM_CREATION_ERROR = 259`
- `public const int H3_VERSION_FALLBACK = 272`
- `public const int QPACK_DECODER_STREAM_ERROR = 514`
- `public const int QPACK_DECOMPRESSION_FAILED = 512`
- `public const int QPACK_ENCODER_STREAM_ERROR = 513`

## `Renesans\Quic\Http3\Http3Exception`

**final class** · namespace `Renesans\Quic\Http3`

- Наследует: `RuntimeException`
- Реализует: `Stringable`, `Throwable`

**Methods**

- `public function __construct(string $message = '', int $code = 0, ?Throwable $previous = null, ?int $h3ErrorCode = null, ?int $streamId = null)`
- `public function errorCode(): ?int`
- `public function streamId(): ?int`

## `Renesans\Quic\Http3\Http3Frame`

**final readonly class** · namespace `Renesans\Quic\Http3`

**Properties**

- `public readonly int $type`
- `public readonly string $payload`

**Methods**

- `public function __construct(int $type, string $payload)`

## `Renesans\Quic\Http3\Http3FrameCodec`

**final class** · namespace `Renesans\Quic\Http3`

**Methods**

- `public static function decode(string $data): Renesans\Quic\Http3\Http3Frame`
- `public static function encode(Renesans\Quic\Http3\Http3Frame $frame): string`
- `public static function encodeFrame(int $type, string $payload): string`

## `Renesans\Quic\Http3\Http3FrameParser`

**final class** · namespace `Renesans\Quic\Http3`

Incremental HTTP/3 frame parser for a single QUIC stream.

**Cases / Constants**

- `public const int DEFAULT_MAX_FRAME_PAYLOAD_SIZE = 16777216`

**Methods**

- `public function __construct(int $maxFramePayloadSize = self::DEFAULT_MAX_FRAME_PAYLOAD_SIZE)`
- `public function bufferedBytes(): int`
- `public function hasIncompleteFrame(): bool`
- `public function push(string $data): array`

## `Renesans\Quic\Http3\Http3FrameType`

**final class** · namespace `Renesans\Quic\Http3`

**Cases / Constants**

- `public const int CANCEL_PUSH = 3`
- `public const int DATA = 0`
- `public const int GOAWAY = 7`
- `public const int HEADERS = 1`
- `public const int MAX_PUSH_ID = 13`
- `public const int PRIORITY_UPDATE_PUSH = 984833`
- `public const int PRIORITY_UPDATE_REQUEST = 984832`
- `public const int PUSH_PROMISE = 5`
- `public const int SETTINGS = 4`
- `public const int WT_STREAM = 65`

## `Renesans\Quic\Http3\Http3Priority`

**final readonly class** · namespace `Renesans\Quic\Http3`

RFC 9218 Extensible Priorities structured field dictionary for HTTP/3.

**Cases / Constants**

- `public const int DEFAULT_URGENCY = 3`
- `public const int MAX_URGENCY = 7`
- `public const int MIN_URGENCY = 0`

**Properties**

- `public readonly bool $incremental`
- `public readonly int $urgency`

**Methods**

- `public function __construct(int $urgency = self::DEFAULT_URGENCY, bool $incremental = false)`
- `public static function default(): Renesans\Quic\Http3\Http3Priority`
- `public static function parse(string $header): Renesans\Quic\Http3\Http3Priority`
- `public static function parseHeader(?string $header): Renesans\Quic\Http3\Http3Priority`
- `public function toArray(): array`
- `public function toHeader(): string`

## `Renesans\Quic\Http3\Http3Push`

**final class** · namespace `Renesans\Quic\Http3`

State of an HTTP/3 server push: the PUSH\_PROMISE request metadata together with the response delivered on the push stream.

**Properties**

- `public ?Renesans\Quic\Http3\Http3Priority $priority`
- `public ?int $cancelErrorCode = null`
- `public ?int $status = null`
- `public ?int $streamId = null`
- `public array $responseHeaders = []`
- `public array $trailers = []`
- `public bool $cancelled = false`
- `public bool $finished = false`
- `public bool $headersReceived = false`
- `public bool $promiseReceived = false`
- `public readonly array $requestHeaders`
- `public readonly int $pushId`
- `public readonly int $requestStreamId`
- `public readonly string $authority`
- `public readonly string $method`
- `public readonly string $path`
- `public readonly string $scheme`
- `public string $body = ''`

**Methods**

- `public function __construct(int $pushId, int $requestStreamId, string $method, string $path, string $authority, string $scheme, array $requestHeaders = [], ?Renesans\Quic\Http3\Http3Priority $priority = null)`
- `public function header(string $name): ?string`
- `public function requestHeader(string $name): ?string`
- `public function responseHeader(string $name): ?string`

## `Renesans\Quic\Http3\Http3Request`

**final class** · namespace `Renesans\Quic\Http3`

**Properties**

- `public ?Renesans\Quic\Http3\Http3Priority $priority`
- `public ?int $cancelErrorCode`
- `public array $trailers`
- `public bool $cancelled`
- `public bool $finished`
- `public readonly ?string $protocol`
- `public readonly array $headers`
- `public readonly int $streamId`
- `public readonly string $authority`
- `public readonly string $method`
- `public readonly string $path`
- `public readonly string $scheme`
- `public string $body`

**Methods**

- `public function __construct(int $streamId, string $method, string $path, string $authority, string $scheme, ?string $protocol, array $headers, string $body = '', bool $finished = false, bool $cancelled = false, ?int $cancelErrorCode = null, ?Renesans\Quic\Http3\Http3Priority $priority = null, array $trailers = [])`
- `public function header(string $name): ?string`

## `Renesans\Quic\Http3\Http3Response`

**final class** · namespace `Renesans\Quic\Http3`

**Properties**

- `public ?Renesans\Quic\Http3\Http3Priority $priority`
- `public ?int $cancelErrorCode`
- `public array $trailers`
- `public bool $cancelled`
- `public bool $finished`
- `public readonly array $headers`
- `public readonly int $status`
- `public readonly int $streamId`
- `public string $body`

**Methods**

- `public function __construct(int $streamId, int $status, array $headers, string $body = '', bool $finished = false, bool $cancelled = false, ?int $cancelErrorCode = null, ?Renesans\Quic\Http3\Http3Priority $priority = null, array $trailers = [])`
- `public function header(string $name): ?string`

## `Renesans\Quic\Http3\Http3Setting`

**final class** · namespace `Renesans\Quic\Http3`

**Cases / Constants**

- `public const int ENABLE_CONNECT_PROTOCOL = 8`
- `public const int H3_DATAGRAM = 51`
- `public const int MAX_FIELD_SECTION_SIZE = 6`
- `public const int QPACK_BLOCKED_STREAMS = 7`
- `public const int QPACK_MAX_TABLE_CAPACITY = 1`
- `public const int WT_ENABLED = 548967227`
- `public const int WT_INITIAL_MAX_DATA = 11105`
- `public const int WT_INITIAL_MAX_STREAMS_BIDI = 11109`
- `public const int WT_INITIAL_MAX_STREAMS_UNI = 11108`

## `Renesans\Quic\Http3\Http3Settings`

**final class** · namespace `Renesans\Quic\Http3`

**Methods**

- `public static function decode(string $payload): array`
- `public static function encode(array $settings): string`

## `Renesans\Quic\Http3\QPack`

**final class** · namespace `Renesans\Quic\Http3`

QPACK codec (RFC 9204) with static table, Huffman strings and optional stateful dynamic table support through QPackEncoder/QPackDecoder.

**Methods**

- `public static function decode(string $block, ?Renesans\Quic\Http3\QPackDecoder $decoder = null): array`
- `public static function decodeInt(string $data, int &$offset, int $prefixBits): int`
- `public static function decodeIntFromByte(string $data, int &$offset, int $prefixBits, int $firstByte): int`
- `public static function decodeString(string $data, int &$offset, int $prefixBits, int $huffmanBit = 128): string`
- `public static function encode(array $headers, Renesans\Quic\Http3\QPackEncoder|bool|null $encoder = null, bool $huffman = true, ?int $streamId = null): string`
- `public static function encodeInt(int $value, int $prefixBits, int $firstByte = 0): string`
- `public static function encodeLiteralSection(array $headers, bool $huffman = true): string`
- `public static function encodeString(string $value, int $prefixBits, int $firstByte, bool $huffman = true, int $huffmanBit = 128): string`
- `public static function staticEntry(int $index): array`
- `public static function staticIndex(string $name, string $value): ?int`
- `public static function staticNameIndex(string $name): ?int`
- `public static function staticTable(): array`

## `Renesans\Quic\Http3\QPackBlockedException`

**final class** · namespace `Renesans\Quic\Http3`

- Наследует: `RuntimeException`
- Реализует: `Stringable`, `Throwable`

**Properties**

- `public readonly int $requiredInsertCount`
- `public readonly int $streamId`

**Methods**

- `public function __construct(int $streamId, int $requiredInsertCount)`

## `Renesans\Quic\Http3\QPackDecoder`

**final class** · namespace `Renesans\Quic\Http3`

Stateful QPACK decoder with dynamic table, encoder stream instruction processing, blocked field sections and decoder stream feedback (RFC 9204).

**Cases / Constants**

- `public const int MAX_BLOCKED_BYTES = 1048576`
- `public const int MAX_ENCODER_STREAM_BUFFER = 65536`

**Methods**

- `public function __construct(int $maxTableCapacity = 0, int $maxBlockedStreams = 0, int $maxBlockedBytes = self::MAX_BLOCKED_BYTES, int $maxEncoderStreamBuffer = self::MAX_ENCODER_STREAM_BUFFER)`
- `public function blockedStreams(): array`
- `public function cancelStream(int $streamId): void`
- `public function decode(string $block, int $streamId = 0): array`
- `public function feedEncoderStream(string $data): void`
- `public function hasPendingDecoderInstructions(): bool`
- `public function insertCount(): int`
- `public function isBlocked(int $streamId): bool`
- `public function maxBlockedStreams(): int`
- `public function maxTableCapacity(): int`
- `public function resumeBlocked(): array`
- `public function resumeStream(int $streamId): ?array`
- `public function setMaxTableCapacity(int $maxTableCapacity): void`
- `public function table(): Renesans\Quic\Http3\QPackDynamicTable`
- `public function tableCapacity(): int`
- `public function takeDecoderInstructions(): string`
- `public function tryDecode(string $block, int $streamId = 0): ?array`

## `Renesans\Quic\Http3\QPackDynamicTable`

**final class** · namespace `Renesans\Quic\Http3`

QPACK dynamic table (RFC 9204, section 3.2) with FIFO eviction. Absolute indices are zero-based and monotonically increasing: the entry inserted first has absolute index 0. Insert count equals the number of entries ever inserted, matching the QPACK Required Insert Count semantics.

**Cases / Constants**

- `public const int ENTRY_OVERHEAD = 32`

**Methods**

- `public function __construct(int $capacity = 0)`
- `public function canInsert(string $name, string $value): bool`
- `public function capacity(): int`
- `public function clear(): void`
- `public function count(): int`
- `public function droppedCount(): int`
- `public function entries(): array`
- `public function entrySize(string $name, string $value): int`
- `public function evictionCandidates(int $newEntrySize): array` — Returns absolute indices of entries that would be evicted by inserting an entry of the given size.
- `public function findExact(string $name, string $value): ?int` — Returns the newest absolute index matching both name and value.
- `public function findName(string $name): ?int` — Returns the newest absolute index matching the field name.
- `public function get(int $absoluteIndex): array`
- `public function has(int $absoluteIndex): bool`
- `public function insert(string $name, string $value): int` — Inserts an entry and returns its absolute index.
- `public function insertCount(): int`
- `public function setCapacity(int $capacity): void`
- `public function size(): int`

## `Renesans\Quic\Http3\QPackEncoder`

**final class** · namespace `Renesans\Quic\Http3`

Stateful QPACK encoder with dynamic table, encoder stream instructions and decoder stream acknowledgements (RFC 9204).

**Methods**

- `public function __construct(int $maxTableCapacity = 0, bool $huffman = true, int $maxBlockedStreams = 0)`
- `public function blockedStreamCount(): int`
- `public function encode(array $headers, ?int $streamId = null): string`
- `public function feedDecoderStream(string $data): void`
- `public function hasPendingEncoderInstructions(): bool`
- `public function isStreamBlocked(int $streamId): bool`
- `public function knownReceivedCount(): int`
- `public function maxTableCapacity(): int`
- `public function setMaxTableCapacity(int $maxTableCapacity): void`
- `public function setTableCapacity(int $capacity): void`
- `public function table(): Renesans\Quic\Http3\QPackDynamicTable`
- `public function tableCapacity(): int`
- `public function takeEncoderInstructions(): string`

## `Renesans\Quic\Http3\QPackHuffman`

**final class** · namespace `Renesans\Quic\Http3`

**Cases / Constants**

- `public const int EOS = 256`

**Methods**

- `public static function decode(string $data): string`
- `public static function decodeSlice(string $data, int $offset, int $length): string`
- `public static function encode(string $data): string`

## `Renesans\Quic\Observability\QuicMetrics`

**final readonly class** · namespace `Renesans\Quic\Observability`

Immutable snapshot of QUIC connection transport and recovery metrics.

**Properties**

- `public readonly bool $closed`
- `public readonly bool $connected`
- `public readonly bool $earlyDataAccepted`
- `public readonly bool $pathValidated`
- `public readonly float $latestRttMs`
- `public readonly float $minRttMs`
- `public readonly float $smoothedRttMs`
- `public readonly int $bytesInFlight`
- `public readonly int $bytesReceived`
- `public readonly int $bytesSent`
- `public readonly int $congestionWindow`
- `public readonly int $packetsLost`
- `public readonly int $packetsReceived`
- `public readonly int $packetsSent`
- `public readonly int $pendingSendFrames`
- `public readonly int $retransmissions`
- `public readonly int $slowStartThreshold`
- `public readonly string $role`

**Methods**

- `public function __construct(string $role, bool $connected, bool $closed, bool $earlyDataAccepted, bool $pathValidated, float $smoothedRttMs, float $latestRttMs, float $minRttMs, int $congestionWindow, int $bytesInFlight, int $slowStartThreshold, int $packetsSent, int $packetsReceived, int $packetsLost, int $retransmissions, int $bytesSent, int $bytesReceived, int $pendingSendFrames)`
- `public function toArray(): array`

## `Renesans\Quic\PacketCodec`

**final class** · namespace `Renesans\Quic`

QUIC v1 packet header codec (RFC 9000 Section 17). Operates on unprotected packet numbers and payloads; TLS/header protection and packet encryption are layered above this codec.

**Cases / Constants**

- `public const int VERSION_1 = 1`
- `public const int VERSION_2 = 1798521807`

**Methods**

- `public static function decode(string $datagram, int &$offset = 0, int $shortDestinationIdLength = 0): Renesans\Quic\Packet\Packet`
- `public static function decodeDatagram(string $datagram, int $shortDestinationIdLength = 0): array`
- `public static function encode(Renesans\Quic\Packet\Packet $packet): string`
- `public static function header(Renesans\Quic\Packet\Packet $packet, ?int $payloadLength = null): Renesans\Quic\Packet\PacketHeader` — Builds the unprotected header including the packet number field. For long-header packets $payloadLength must include the AEAD tag when the packet will be protected.
- `public static function headerBytes(Renesans\Quic\Packet\Packet $packet, ?int $payloadLength = null): string`
- `public static function longHeaderBytes(Renesans\Quic\Packet\LongPacketType $type, int $version, Renesans\Quic\ConnectionId $destinationConnectionId, Renesans\Quic\ConnectionId $sourceConnectionId, ?string $token, int $packetNumber, int $packetNumberLength, int $payloadLength): string`
- `public static function shortHeaderBytesFor(Renesans\Quic\ConnectionId $destinationConnectionId, int $packetNumber, int $packetNumberLength, bool $spinBit = false, bool $keyPhase = false, int $reserved = 0): string`
- `public static function splitDatagram(string $datagram, int $shortDestinationIdLength = 0): array`

## `Renesans\Quic\PacketNumber`

**final class** · namespace `Renesans\Quic`

Packet number encoding and decoding (RFC 9000 Section 17.1 and Appendix A).

**Cases / Constants**

- `public const int MAX = 4611686018427387903`

**Methods**

- `public static function decode(string $bytes, int $largestReceived): int`
- `public static function encode(int $full, int $largestAcknowledged): string`
- `public static function encodeWithLength(int $full, int $length): string`
- `public static function fieldLength(int $full, int $largestAcknowledged): int`

## `Renesans\Quic\Packet\HandshakePacket`

**final readonly class** · namespace `Renesans\Quic\Packet`

- Реализует: `Renesans\Quic\Packet\Packet`

**Properties**

- `public readonly Renesans\Quic\ConnectionId $destinationConnectionId`
- `public readonly Renesans\Quic\ConnectionId $sourceConnectionId`
- `public readonly int $packetNumber`
- `public readonly int $packetNumberLength`
- `public readonly int $version`
- `public readonly string $payload`

**Methods**

- `public function __construct(int $version, Renesans\Quic\ConnectionId $destinationConnectionId, Renesans\Quic\ConnectionId $sourceConnectionId, int $packetNumber = 0, string $payload = '', int $packetNumberLength = 4)`

## `Renesans\Quic\Packet\InitialPacket`

**final readonly class** · namespace `Renesans\Quic\Packet`

- Реализует: `Renesans\Quic\Packet\Packet`

**Properties**

- `public readonly Renesans\Quic\ConnectionId $destinationConnectionId`
- `public readonly Renesans\Quic\ConnectionId $sourceConnectionId`
- `public readonly int $packetNumber`
- `public readonly int $packetNumberLength`
- `public readonly int $version`
- `public readonly string $payload`
- `public readonly string $token`

**Methods**

- `public function __construct(int $version, Renesans\Quic\ConnectionId $destinationConnectionId, Renesans\Quic\ConnectionId $sourceConnectionId, string $token = '', int $packetNumber = 0, string $payload = '', int $packetNumberLength = 4)`

## `Renesans\Quic\Packet\LongPacketType`

**final enum** · namespace `Renesans\Quic\Packet`

- Реализует: `BackedEnum`, `UnitEnum`

**Properties**

- `public readonly int $value`
- `public readonly string $name`

**Methods**

- `public static function cases(): array`
- `public static function from(string|int $value): static`
- `public static function fromHeaderByte(int $headerByte): Renesans\Quic\Packet\LongPacketType`
- `public static function tryFrom(string|int $value): ?static`

## `Renesans\Quic\Packet\Packet`

**interface** · namespace `Renesans\Quic\Packet`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Quic\Packet\PacketHeader`

**final readonly class** · namespace `Renesans\Quic\Packet`

**Properties**

- `public readonly int $packetNumberLength`
- `public readonly int $packetNumberOffset`
- `public readonly string $bytes`

**Methods**

- `public function __construct(string $bytes, int $packetNumberOffset, int $packetNumberLength)`

## `Renesans\Quic\Packet\RetryPacket`

**final readonly class** · namespace `Renesans\Quic\Packet`

- Реализует: `Renesans\Quic\Packet\Packet`

**Properties**

- `public readonly Renesans\Quic\ConnectionId $destinationConnectionId`
- `public readonly Renesans\Quic\ConnectionId $sourceConnectionId`
- `public readonly int $version`
- `public readonly string $integrityTag`
- `public readonly string $retryToken`

**Methods**

- `public function __construct(int $version, Renesans\Quic\ConnectionId $destinationConnectionId, Renesans\Quic\ConnectionId $sourceConnectionId, string $retryToken, string $integrityTag)`

## `Renesans\Quic\Packet\ShortPacket`

**final readonly class** · namespace `Renesans\Quic\Packet`

- Реализует: `Renesans\Quic\Packet\Packet`

**Properties**

- `public readonly Renesans\Quic\ConnectionId $destinationConnectionId`
- `public readonly bool $keyPhase`
- `public readonly bool $spinBit`
- `public readonly int $packetNumber`
- `public readonly int $packetNumberLength`
- `public readonly int $reserved`
- `public readonly string $payload`

**Methods**

- `public function __construct(Renesans\Quic\ConnectionId $destinationConnectionId, int $packetNumber = 0, string $payload = '', int $packetNumberLength = 4, bool $spinBit = false, bool $keyPhase = false, int $reserved = 0)`

## `Renesans\Quic\Packet\VersionNegotiationPacket`

**final readonly class** · namespace `Renesans\Quic\Packet`

- Реализует: `Renesans\Quic\Packet\Packet`

**Properties**

- `public readonly Renesans\Quic\ConnectionId $destinationConnectionId`
- `public readonly Renesans\Quic\ConnectionId $sourceConnectionId`
- `public readonly array $versions`

**Methods**

- `public function __construct(Renesans\Quic\ConnectionId $destinationConnectionId, Renesans\Quic\ConnectionId $sourceConnectionId, array $versions)`

## `Renesans\Quic\Packet\ZeroRttPacket`

**final readonly class** · namespace `Renesans\Quic\Packet`

- Реализует: `Renesans\Quic\Packet\Packet`

**Properties**

- `public readonly Renesans\Quic\ConnectionId $destinationConnectionId`
- `public readonly Renesans\Quic\ConnectionId $sourceConnectionId`
- `public readonly int $packetNumber`
- `public readonly int $packetNumberLength`
- `public readonly int $version`
- `public readonly string $payload`

**Methods**

- `public function __construct(int $version, Renesans\Quic\ConnectionId $destinationConnectionId, Renesans\Quic\ConnectionId $sourceConnectionId, int $packetNumber = 0, string $payload = '', int $packetNumberLength = 4)`

## `Renesans\Quic\QuicClient`

**final class** · namespace `Renesans\Quic`

UDP client wrapping a single QUIC connection.

**Methods**

- `public function __construct(Renesans\Server\UdpSocket|string|null $bindAddress = null, ?Closure $clock = null)`
- `public function closeReceiveStream(int $streamId): void`
- `public function connect(string $address, ?Renesans\Quic\Transport\TransportParameters $parameters = null, string $alpn = 'h3', ?Renesans\Quic\Tls\CertificateValidator $certificateValidator = null, ?string $serverName = null, OpenSSLAsymmetricKey|string|null $clientPrivateKey = null, ?string $clientCertificatePem = null, int $clientSignatureScheme = Renesans\Quic\Tls\CertificateVerify::ECDSA_SECP256R1_SHA256, ?Renesans\Quic\Tls\ClientResumptionTicket $resumptionTicket = null, bool $insecure = false, ?Closure $clock = null): Renesans\Quic\QuicConnection`
- `public function connection(): ?Renesans\Quic\QuicConnection`
- `public function consumeStreamData(int $streamId): string`
- `public function flush(): void`
- `public function getAddress(): string`
- `public function isEarlyDataAccepted(): bool`
- `public function isStreamFinished(int $streamId): bool`
- `public function onDatagram(callable $callback): Renesans\Quic\QuicClient`
- `public function openBidirectionalStream(): int`
- `public function openUnidirectionalStream(): int`
- `public function receivedStreamData(int $streamId): string`
- `public function resumptionTicket(): ?Renesans\Quic\Tls\ClientResumptionTicket`
- `public function sendDatagram(string $data): void`
- `public function stop(): void`
- `public function writeStream(int $streamId, string $data, bool $fin = false): void`

## `Renesans\Quic\QuicConnection`

**final class** · namespace `Renesans\Quic`

QUIC v1 connection state machine for client and server over datagram transport. Handles Initial/Handshake/1-RTT packet protection, TLS 1.3 CRYPTO exchange, ACK generation, transport parameters and reliable STREAM delivery/reassembly. Congestion control and loss recovery timers are intentionally minimal.

**Methods**

- `public function bufferedStreamBytes(): int`
- `public function bytesInFlight(): int`
- `public function cancelPathChallenge(): void`
- `public static function client(?Renesans\Quic\Transport\TransportParameters $parameters = null, string $alpn = 'h3', ?Renesans\Quic\Tls\CertificateValidator $certificateValidator = null, ?string $serverName = null, OpenSSLAsymmetricKey|string|null $clientPrivateKey = null, ?string $clientCertificatePem = null, int $clientSignatureScheme = Renesans\Quic\Tls\CertificateVerify::ECDSA_SECP256R1_SHA256, ?Renesans\Quic\Tls\ClientResumptionTicket $resumptionTicket = null, bool $insecure = false, ?Closure $clock = null): Renesans\Quic\QuicConnection`
- `public function clientCertificate(): ?Renesans\Quic\Tls\CertificateMessage`
- `public function close(int $errorCode = 0, string $reason = '', bool $flush = true, bool $application = false): array`
- `public function closeErrorCode(): ?int`
- `public function closeReason(): string`
- `public function closeReceiveStream(int $streamId): void`
- `public function congestionWindow(): int`
- `public function consumeStreamData(int $streamId): string`
- `public function encodePathChallengeDatagram(?string $challenge = null, bool $trackLossRecovery = false): array`
- `public function flush(?float $now = null): array`
- `public function initiatePathChallenge(?string $data = null): array`
- `public function initiatePathChallengeDatagram(?string $data = null, bool $trackLossRecovery = true): array`
- `public function isAddressValidated(): bool`
- `public function isClosed(): bool`
- `public function isConnected(): bool`
- `public function isDrainingComplete(?float $now = null): bool`
- `public function isEarlyDataAccepted(): bool`
- `public function isEarlyDataAuthenticated(): bool` — True when this server connection accepted and authenticated a 0-RTT ticket (validated ticket/replay state and derived early traffic keys).
- `public function isHandshakeConfirmed(): bool`
- `public function isPathValidated(): bool`
- `public function isStreamFinished(int $streamId): bool`
- `public function isStreamReset(int $streamId): bool`
- `public function issueNewConnectionId(): int`
- `public function issueNewSessionTicket(int $lifetime = 86400, int $ageAdd = 0, int $maxEarlyData = 0): array` — Issues a TLS 1.3 NewSessionTicket in the 1-RTT CRYPTO stream.
- `public function localConnectionId(): Renesans\Quic\ConnectionId`
- `public function localConnectionIds(): array`
- `public function localTransportParameters(): ?Renesans\Quic\Transport\TransportParameters`
- `public function matchesLocalConnectionId(string $bytes): bool`
- `public function metrics(): Renesans\Quic\Observability\QuicMetrics`
- `public function nextTimeout(?float $now = null): ?float`
- `public function onClose(callable $callback): Renesans\Quic\QuicConnection`
- `public function onConnected(callable $callback): Renesans\Quic\QuicConnection`
- `public function onDatagram(callable $callback): Renesans\Quic\QuicConnection`
- `public function onStopSending(callable $callback): Renesans\Quic\QuicConnection`
- `public function onStreamData(callable $callback): Renesans\Quic\QuicConnection`
- `public function onStreamReset(callable $callback): Renesans\Quic\QuicConnection`
- `public function onTimeout(?float $now = null): array`
- `public function openBidirectionalStream(): int`
- `public function openUnidirectionalStream(): int`
- `public function peerConnectionId(): ?Renesans\Quic\ConnectionId`
- `public function peerTransportParameters(): ?Renesans\Quic\Transport\TransportParameters`
- `public function pendingPathChallenge(): ?string`
- `public function pendingSendFrameCount(): int` — Number of packet-sized entries waiting in the send scheduler queue.
- `public function pendingStreamOrder(): array` — Stream IDs in the order their queued STREAM frames will be sent. Control-frame entries are not represented by a stream ID and are omitted.
- `public function receiveDatagram(string $datagram, ?float $now = null): array`
- `public function receivedStreamData(int $streamId): string`
- `public function resetErrorCode(int $streamId): ?int`
- `public function resetReliableSize(int $streamId): ?int`
- `public function resetStream(int $streamId, int $errorCode = 0): void`
- `public function resetStreamAt(int $streamId, int $errorCode, int $reliableSize): void`
- `public function resumptionTicket(): ?Renesans\Quic\Tls\ClientResumptionTicket`
- `public function retransmitUnacked(): array`
- `public function rotatePeerConnectionId(): array`
- `public function sendDatagram(string $data): void`
- `public function sendKeyUpdate(bool $requestPeerUpdate = false): array` — Sends a TLS 1.3 KeyUpdate in 1-RTT CRYPTO stream and rotates this endpoint's send keys.
- `public static function server(array|string $certificate, OpenSSLAsymmetricKey|string $privateKey, ?Renesans\Quic\Transport\TransportParameters $parameters = null, int $signatureScheme = Renesans\Quic\Tls\CertificateVerify::ECDSA_SECP256R1_SHA256, string $alpn = 'h3', bool $requireRetry = false, ?string $retrySecret = null, ?Renesans\Quic\Tls\CertificateValidator $clientCertificateValidator = null, ?Renesans\Quic\Tls\ServerTicketStore $ticketStore = null, ?string $retryPeerAddress = null, int $retryTokenTtl = self::DEFAULT_RETRY_TOKEN_TTL, ?string $statelessResetSecret = null, ?Closure $clock = null, ?Renesans\Quic\ConnectionId $localConnectionId = null): Renesans\Quic\QuicConnection`
- `public function serverCertificate(): ?Renesans\Quic\Tls\CertificateMessage`
- `public function setConnectionIdChangeListener(?callable $listener): void`
- `public function setStreamPriority(int $streamId, int $urgency = self::DEFAULT_STREAM_URGENCY, bool $incremental = false): void` — Sets RFC 9218 stream priority used by the application-data send scheduler. Lower urgency is sent first, non-incremental streams are preferred over incremental streams with the same urgency, and equal priorities preserve FIFO order (and therefore STREAM offsets within one stream).
- `public function start(): array` — Starts the client handshake and returns outgoing Initial datagrams.
- `public function statelessResetToken(): ?string`
- `public function stopSending(int $streamId, int $errorCode = 0): void`
- `public function stopSendingErrorCode(int $streamId): ?int`
- `public function streamPriority(int $streamId): array`
- `public function writeStream(int $streamId, string $data, bool $fin = false): void`

## `Renesans\Quic\QuicException`

**final class** · namespace `Renesans\Quic`

- Наследует: `RuntimeException`
- Реализует: `Stringable`, `Throwable`

**Methods**

- `public function __construct(string $message = '', ?int $transportErrorCode = null, ?Throwable $previous = null)`
- `public function transportErrorCode(): ?int`

## `Renesans\Quic\QuicServer`

**final class** · namespace `Renesans\Quic`

UDP server binding QUIC connections per peer address.

**Methods**

- `public function __construct(string $address, array|string $certificate, OpenSSLAsymmetricKey|string $privateKey, ?Renesans\Quic\Transport\TransportParameters $parameters = null, int $signatureScheme = Renesans\Quic\Tls\CertificateVerify::ECDSA_SECP256R1_SHA256, string $alpn = 'h3', bool $requireRetry = true, ?Renesans\Quic\Tls\CertificateValidator $clientCertificateValidator = null, ?Renesans\Quic\Tls\ServerTicketStore $ticketStore = null, ?string $retrySecret = null, int $retryTokenTtl = 60, ?string $statelessResetSecret = null, int $maxConnections = 1024, int $maxConnectionsPerPeer = 8, float $rateLimitPerSecond = 100.0, int $rateLimitBurst = 200, ?Closure $clock = null)`
- `public function connections(): array`
- `public function getAddress(): string`
- `public function getHost(): string`
- `public function getPort(): int`
- `public function isRunning(): bool`
- `public function onConnection(callable $callback): Renesans\Quic\QuicServer`
- `public function start(): void`
- `public function stop(): void`

## `Renesans\Quic\Tls\CertificateEntry`

**final readonly class** · namespace `Renesans\Quic\Tls`

**Properties**

- `public readonly array $extensions`
- `public readonly string $certificate`

**Methods**

- `public function __construct(string $certificate, array $extensions = [])`
- `public static function decode(Renesans\Quic\Tls\Internal\TlsReader $reader): Renesans\Quic\Tls\CertificateEntry`
- `public function encode(): string`

## `Renesans\Quic\Tls\CertificateMessage`

**final readonly class** · namespace `Renesans\Quic\Tls`

**Properties**

- `public readonly array $entries`
- `public readonly string $requestContext`

**Methods**

- `public function __construct(array $entries = [], string $requestContext = '')`
- `public static function decodeBody(string $body): Renesans\Quic\Tls\CertificateMessage`
- `public function encode(): string`
- `public function encodeBody(): string`
- `public static function fromMessage(Renesans\Quic\Tls\HandshakeMessage $message): Renesans\Quic\Tls\CertificateMessage`
- `public function toMessage(): Renesans\Quic\Tls\HandshakeMessage`

## `Renesans\Quic\Tls\CertificateRequest`

**final readonly class** · namespace `Renesans\Quic\Tls`

**Properties**

- `public readonly array $extensions`
- `public readonly string $context`

**Methods**

- `public function __construct(string $context = '', array $extensions = [])`
- `public static function decodeBody(string $body): Renesans\Quic\Tls\CertificateRequest`
- `public static function default(): Renesans\Quic\Tls\CertificateRequest`
- `public function encode(): string`
- `public function encodeBody(): string`
- `public static function fromMessage(Renesans\Quic\Tls\HandshakeMessage $message): Renesans\Quic\Tls\CertificateRequest`
- `public function signatureAlgorithms(): array`
- `public function toMessage(): Renesans\Quic\Tls\HandshakeMessage`

## `Renesans\Quic\Tls\CertificateSigner`

**final class** · namespace `Renesans\Quic\Tls`

**Methods**

- `public static function sign(string $transcriptHash, OpenSSLAsymmetricKey|string $privateKey, int $signatureScheme, bool $server = true): Renesans\Quic\Tls\CertificateVerify`

## `Renesans\Quic\Tls\CertificateValidator`

**final class** · namespace `Renesans\Quic\Tls`

X.509 trust store and chain/hostname validator for TLS 1.3 client handshakes. Pure OpenSSL extension; no external CA bundle is required unless configured.

**Methods**

- `public function __construct(array $trustedCertificatesPem, array $crlsPem = [], array $allowedPolicies = [], Renesans\Quic\Tls\Internal\RevocationTransport|callable|null $revocationFetcher = null, bool $strictRevocation = false, ?Renesans\Quic\Tls\Internal\RevocationCache $revocationCache = null, bool $allowCommonNameFallback = false, bool $allowInsecureRevocationUrls = false)`
- `public static function fromFile(string $path, bool $allowCommonNameFallback = false, bool $allowInsecureRevocationUrls = false): Renesans\Quic\Tls\CertificateValidator`
- `public static function fromPem(string $pem, array $crlsPem = [], array $allowedPolicies = [], Renesans\Quic\Tls\Internal\RevocationTransport|callable|null $revocationFetcher = null, bool $strictRevocation = false, ?Renesans\Quic\Tls\Internal\RevocationCache $revocationCache = null, bool $allowCommonNameFallback = false, bool $allowInsecureRevocationUrls = false): Renesans\Quic\Tls\CertificateValidator`
- `public static function fromSystemStore(): Renesans\Quic\Tls\CertificateValidator`
- `public function validate(Renesans\Quic\Tls\CertificateMessage $certificate, string $hostname, ?int $now = null, string $purpose = 'server', ?string $ocspResponseDer = null): void`
- `public function validateChain(Renesans\Quic\Tls\CertificateMessage $certificate, ?int $now = null, string $purpose = 'server', ?string $ocspResponseDer = null): void`

## `Renesans\Quic\Tls\CertificateVerifier`

**final class** · namespace `Renesans\Quic\Tls`

**Methods**

- `public static function verify(Renesans\Quic\Tls\CertificateMessage $certificate, Renesans\Quic\Tls\CertificateVerify $verify, string $transcriptHash, bool $server = true): bool`

## `Renesans\Quic\Tls\CertificateVerify`

**final readonly class** · namespace `Renesans\Quic\Tls`

**Cases / Constants**

- `public const int ECDSA_SECP256R1_SHA256 = 1027`
- `public const int ECDSA_SECP384R1_SHA384 = 1283`
- `public const int ED25519 = 2055`
- `public const int RSA_PSS_PSS_SHA256 = 2057`
- `public const int RSA_PSS_PSS_SHA384 = 2058`
- `public const int RSA_PSS_RSAE_SHA256 = 2052`
- `public const int RSA_PSS_RSAE_SHA384 = 2053`

**Properties**

- `public readonly int $signatureScheme`
- `public readonly string $signature`

**Methods**

- `public function __construct(int $signatureScheme, string $signature)`
- `public static function decodeBody(string $body): Renesans\Quic\Tls\CertificateVerify`
- `public function encode(): string`
- `public function encodeBody(): string`
- `public static function fromMessage(Renesans\Quic\Tls\HandshakeMessage $message): Renesans\Quic\Tls\CertificateVerify`
- `public static function signingContent(string $transcriptHash, bool $server = true): string`
- `public function toMessage(): Renesans\Quic\Tls\HandshakeMessage`

## `Renesans\Quic\Tls\ClientHello`

**final readonly class** · namespace `Renesans\Quic\Tls`

**Cases / Constants**

- `public const int LEGACY_VERSION = 771`

**Properties**

- `public readonly array $cipherSuites`
- `public readonly array $extensions`
- `public readonly int $legacyVersion`
- `public readonly string $compressionMethods`
- `public readonly string $random`
- `public readonly string $sessionId`

**Methods**

- `public function __construct(string $random, string $sessionId = '', array $cipherSuites = [0 => 4865], string $compressionMethods = '' . "\0" . '', array $extensions = [], int $legacyVersion = self::LEGACY_VERSION)`
- `public function alpnProtocols(): array`
- `public static function decodeBody(string $body): Renesans\Quic\Tls\ClientHello`
- `public function encode(): string`
- `public function encodeBody(): string`
- `public function extension(int $type): ?string`
- `public static function fromMessage(Renesans\Quic\Tls\HandshakeMessage $message): Renesans\Quic\Tls\ClientHello`
- `public function pskKeyExchangeModes(): array`
- `public function signatureAlgorithms(): array`
- `public function supportedVersions(): array`
- `public function toMessage(): Renesans\Quic\Tls\HandshakeMessage`
- `public function x25519KeyShare(): ?string`

## `Renesans\Quic\Tls\ClientResumptionTicket`

**final readonly class** · namespace `Renesans\Quic\Tls`

**Properties**

- `public readonly ?Renesans\Quic\Transport\TransportParameters $serverTransportParameters`
- `public readonly ?int $expiresAt`
- `public readonly ?int $issuedAt`
- `public readonly int $ageAdd`
- `public readonly int $maxEarlyDataSize`
- `public readonly string $psk`
- `public readonly string $ticket`

**Methods**

- `public function __construct(string $ticket, string $psk, int $maxEarlyDataSize = 0, ?Renesans\Quic\Transport\TransportParameters $serverTransportParameters = null, int $ageAdd = 0, ?int $expiresAt = null, ?int $issuedAt = null)`
- `public function isExpired(?int $now = null): bool`
- `public function obfuscatedAge(?int $now = null): int`

## `Renesans\Quic\Tls\EarlyDataReplayCache`

**interface** · namespace `Renesans\Quic\Tls`

Atomic anti-replay store for 0-RTT early-data ticket consumption. Implementations MUST atomically claim a ticket so that concurrent connections (including across server replicas sharing a backend) cannot both accept early data for the same ticket. A claim must remain effective at least until the ticket expiry timestamp.

**Methods**

- `public function claim(string $ticket, int $expiresAt): bool` — Atomically claims the ticket for a single 0-RTT acceptance.

## `Renesans\Quic\Tls\EncryptedExtensions`

**final readonly class** · namespace `Renesans\Quic\Tls`

**Properties**

- `public readonly array $extensions`

**Methods**

- `public function __construct(array $extensions = [])`
- `public function alpnProtocols(): array`
- `public static function decodeBody(string $body): Renesans\Quic\Tls\EncryptedExtensions`
- `public function encode(): string`
- `public function encodeBody(): string`
- `public function extension(int $type): ?string`
- `public static function fromMessage(Renesans\Quic\Tls\HandshakeMessage $message): Renesans\Quic\Tls\EncryptedExtensions`
- `public function toMessage(): Renesans\Quic\Tls\HandshakeMessage`

## `Renesans\Quic\Tls\EncryptionLevel`

**final enum** · namespace `Renesans\Quic\Tls`

- Реализует: `BackedEnum`, `UnitEnum`

**Properties**

- `public readonly int $value`
- `public readonly string $name`

**Methods**

- `public static function cases(): array`
- `public static function from(string|int $value): static`
- `public static function tryFrom(string|int $value): ?static`

## `Renesans\Quic\Tls\ExtensionCodec`

**final class** · namespace `Renesans\Quic\Tls`

**Methods**

- `public static function decodeAll(string $data): array`
- `public static function encodeAll(array $extensions): string`
- `public static function find(array $extensions, int $type): ?string`

## `Renesans\Quic\Tls\ExtensionType`

**final class** · namespace `Renesans\Quic\Tls`

**Cases / Constants**

- `public const int ALPN = 16`
- `public const int COOKIE = 44`
- `public const int EARLY_DATA = 42`
- `public const int GROUP_X25519 = 29`
- `public const int KEY_SHARE = 51`
- `public const int PRE_SHARED_KEY = 41`
- `public const int PSK_KEY_EXCHANGE_MODES = 45`
- `public const int QUIC_TRANSPORT_PARAMETERS = 57`
- `public const int SERVER_NAME = 0`
- `public const int SIGNATURE_ALGORITHMS = 13`
- `public const int SUPPORTED_GROUPS = 10`
- `public const int SUPPORTED_VERSIONS = 43`
- `public const int TLS_AES_128_GCM_SHA256 = 4865`
- `public const int VERSION_TLS_1_3 = 772`

## `Renesans\Quic\Tls\Finished`

**final readonly class** · namespace `Renesans\Quic\Tls`

**Properties**

- `public readonly string $verifyData`

**Methods**

- `public function __construct(string $verifyData)`
- `public function encode(): string`
- `public static function fromMessage(Renesans\Quic\Tls\HandshakeMessage $message): Renesans\Quic\Tls\Finished`
- `public function toMessage(): Renesans\Quic\Tls\HandshakeMessage`

## `Renesans\Quic\Tls\HandshakeBuffer`

**final class** · namespace `Renesans\Quic\Tls`

**Cases / Constants**

- `public const int DEFAULT_MAX_BUFFER_BYTES = 65536`
- `public const int DEFAULT_MAX_MESSAGE_BYTES = 65536`

**Methods**

- `public function __construct(int $maxMessageBytes = self::DEFAULT_MAX_MESSAGE_BYTES, int $maxBufferBytes = self::DEFAULT_MAX_BUFFER_BYTES)`
- `public function bufferedBytes(): int`
- `public function push(string $data): array`

## `Renesans\Quic\Tls\HandshakeCodec`

**final class** · namespace `Renesans\Quic\Tls`

**Methods**

- `public static function decodeAll(string $data): array`
- `public static function encode(Renesans\Quic\Tls\HandshakeMessage $message): string`

## `Renesans\Quic\Tls\HandshakeMessage`

**final class** · namespace `Renesans\Quic\Tls`

**Properties**

- `public readonly Renesans\Quic\Tls\HandshakeType $type`
- `public readonly string $body`

**Methods**

- `public function __construct(Renesans\Quic\Tls\HandshakeType $type, string $body)`
- `public static function decode(string $data, int &$offset = 0): Renesans\Quic\Tls\HandshakeMessage`
- `public function encode(): string`

## `Renesans\Quic\Tls\HandshakeOutput`

**final readonly class** · namespace `Renesans\Quic\Tls`

**Properties**

- `public readonly Renesans\Quic\Tls\EncryptionLevel $level`
- `public readonly array $messages`

**Methods**

- `public function __construct(Renesans\Quic\Tls\EncryptionLevel $level, array $messages)`
- `public function encode(): string`

## `Renesans\Quic\Tls\HandshakeType`

**final enum** · namespace `Renesans\Quic\Tls`

- Реализует: `BackedEnum`, `UnitEnum`

**Properties**

- `public readonly int $value`
- `public readonly string $name`

**Methods**

- `public static function cases(): array`
- `public static function from(string|int $value): static`
- `public static function tryFrom(string|int $value): ?static`

## `Renesans\Quic\Tls\InMemoryEarlyDataReplayCache`

**final class** · namespace `Renesans\Quic\Tls`

Single-process in-memory 0-RTT replay cache.

- Реализует: `Renesans\Quic\Tls\EarlyDataReplayCache`

**Methods**

- `public function __construct(?Closure $clock = null)`
- `public function claim(string $ticket, int $expiresAt): bool`
- `public function claimAt(string $ticket, int $expiresAt, int $now): bool`
- `public function claimCount(): int`

## `Renesans\Quic\Tls\KeyUpdate`

**final readonly class** · namespace `Renesans\Quic\Tls`

**Properties**

- `public readonly bool $requestPeerUpdate`

**Methods**

- `public function __construct(bool $requestPeerUpdate = false)`
- `public function encode(): string`
- `public static function fromMessage(Renesans\Quic\Tls\HandshakeMessage $message): Renesans\Quic\Tls\KeyUpdate`
- `public function toMessage(): Renesans\Quic\Tls\HandshakeMessage`

## `Renesans\Quic\Tls\NewSessionTicket`

**final readonly class** · namespace `Renesans\Quic\Tls`

**Properties**

- `public readonly array $extensions`
- `public readonly int $ageAdd`
- `public readonly int $lifetime`
- `public readonly string $nonce`
- `public readonly string $ticket`

**Methods**

- `public function __construct(int $lifetime = 86400, int $ageAdd = 0, string $nonce = '', string $ticket = '', array $extensions = [])`
- `public static function decodeBody(string $body): Renesans\Quic\Tls\NewSessionTicket`
- `public function encode(): string`
- `public function encodeBody(): string`
- `public static function fromMessage(Renesans\Quic\Tls\HandshakeMessage $message): Renesans\Quic\Tls\NewSessionTicket`
- `public function maxEarlyDataSize(): int`
- `public function toMessage(): Renesans\Quic\Tls\HandshakeMessage`

## `Renesans\Quic\Tls\PreSharedKey`

**final class** · namespace `Renesans\Quic\Tls`

TLS 1.3 PreSharedKey client extension codec (RFC 8446 Section 4.2.11).

**Methods**

- `public static function clientExtension(string $ticket, string $binder, int $age = 0): Renesans\Quic\Tls\TlsExtension`
- `public static function clientExtensionData(string $ticket, string $binder, int $age = 0): string`
- `public static function parse(string $data): array`
- `public static function serverSelection(int $identityIndex = 0): Renesans\Quic\Tls\TlsExtension`
- `public static function truncateClientHello(string $clientHelloBytes, string $pskExtensionData): string`

## `Renesans\Quic\Tls\ServerHello`

**final readonly class** · namespace `Renesans\Quic\Tls`

**Cases / Constants**

- `public const int LEGACY_VERSION = 771`

**Properties**

- `public readonly array $extensions`
- `public readonly int $cipherSuite`
- `public readonly int $compressionMethod`
- `public readonly int $legacyVersion`
- `public readonly string $random`
- `public readonly string $sessionId`

**Methods**

- `public function __construct(string $random, string $sessionId = '', int $cipherSuite = Renesans\Quic\Tls\ExtensionType::TLS_AES_128_GCM_SHA256, int $compressionMethod = 0, array $extensions = [], int $legacyVersion = self::LEGACY_VERSION)`
- `public static function decodeBody(string $body): Renesans\Quic\Tls\ServerHello`
- `public function encode(): string`
- `public function encodeBody(): string`
- `public function extension(int $type): ?string`
- `public static function fromMessage(Renesans\Quic\Tls\HandshakeMessage $message): Renesans\Quic\Tls\ServerHello`
- `public function selectedVersion(): ?int`
- `public function toMessage(): Renesans\Quic\Tls\HandshakeMessage`
- `public function x25519KeyShare(): ?string`

## `Renesans\Quic\Tls\ServerTicketStore`

**final class** · namespace `Renesans\Quic\Tls`

**Methods**

- `public function __construct(?Renesans\Quic\Tls\EarlyDataReplayCache $replayCache = null, ?Closure $clock = null, bool $requireSharedReplayCache = false, ?Renesans\Quic\Tls\SessionTicketStorage $storage = null)`
- `public function consumeEarlyData(string $ticket): bool` — Atomically consumes the single allowed 0-RTT use of a ticket. 1-RTT PSK resumption remains available after this call; only early data is rejected on replay.
- `public static function forMultiWorker(Renesans\Quic\Tls\EarlyDataReplayCache $replayCache, ?Closure $clock = null, ?Renesans\Quic\Tls\SessionTicketStorage $storage = null): Renesans\Quic\Tls\ServerTicketStore` — Creates a fail-closed ticket store for multi-worker/multi-node deployments. Pass a shared backend such as Internal\\RedisEarlyDataReplayCache (SET NX PX).
- `public function get(string $ticket): ?array`
- `public function remove(string $ticket): void`
- `public function store(string $ticket, string $psk, int $lifetime, int $maxEarlyData = 0, int $ageAdd = 0): void`
- `public function usesSharedReplayCache(): bool` — Whether 0-RTT replay protection uses a backend shared across workers/processes.

## `Renesans\Quic\Tls\SessionTicketStorage`

**interface** · namespace `Renesans\Quic\Tls`

**Methods**

- `public function delete(string $ticket): void`
- `public function get(string $ticket): ?array`
- `public function put(string $ticket, array $entry): void`

## `Renesans\Quic\Tls\Tls13Client`

**final class** · namespace `Renesans\Quic\Tls`

Client-side TLS 1.3 1-RTT handshake state machine for QUIC CRYPTO streams.

**Methods**

- `public function __construct(?string $alpn = 'h3', string $quicTransportParameters = '', ?Renesans\Quic\Tls\CertificateValidator $certificateValidator = null, ?string $serverName = null, OpenSSLAsymmetricKey|string|null $clientPrivateKey = null, ?string $clientCertificatePem = null, int $clientSignatureScheme = Renesans\Quic\Tls\CertificateVerify::ECDSA_SECP256R1_SHA256, ?Renesans\Quic\Tls\ClientResumptionTicket $resumptionTicket = null, bool $insecure = false)`
- `public function applicationSecrets(): ?Renesans\Quic\Tls\TrafficSecrets`
- `public function consumeKeyUpdateRequest(): bool`
- `public function createKeyUpdateMessage(bool $requestPeerUpdate = false): Renesans\Quic\Tls\HandshakeMessage`
- `public function earlyDataAccepted(): ?bool` — Returns null until EncryptedExtensions is processed for a client that offered early data; true if the server accepted it, false if rejected.
- `public function earlyKeys(): ?Renesans\Quic\Crypto\PacketKeys`
- `public function handshakeSecrets(): ?Renesans\Quic\Tls\TrafficSecrets`
- `public function isComplete(): bool`
- `public function masterSecret(): ?string`
- `public function nextPeerApplicationKeys(): ?Renesans\Quic\Crypto\PacketKeys`
- `public function offersEarlyData(): bool`
- `public function peerTransportParameters(): ?Renesans\Quic\Transport\TransportParameters`
- `public function receive(string $cryptoData): array`
- `public function resumptionTicket(): ?Renesans\Quic\Tls\ClientResumptionTicket`
- `public function rotateSendApplicationSecret(): void`
- `public function serverCertificate(): ?Renesans\Quic\Tls\CertificateMessage`
- `public function start(): Renesans\Quic\Tls\HandshakeOutput`
- `public function transcriptHash(): string`

## `Renesans\Quic\Tls\Tls13Extensions`

**final class** · namespace `Renesans\Quic\Tls`

**Methods**

- `public static function alpn(array $protocols): Renesans\Quic\Tls\TlsExtension`
- `public static function earlyData(): Renesans\Quic\Tls\TlsExtension`
- `public static function keyShareClient(string $x25519PublicKey): Renesans\Quic\Tls\TlsExtension`
- `public static function keyShareServer(string $x25519PublicKey): Renesans\Quic\Tls\TlsExtension`
- `public static function parseAlpn(string $data): array`
- `public static function parseClientSupportedVersions(string $data): array`
- `public static function parseClientX25519KeyShare(string $data): ?string`
- `public static function parsePskKeyExchangeModes(string $data): array`
- `public static function parseServerName(string $data): ?string`
- `public static function parseServerSupportedVersion(string $data): int`
- `public static function parseServerX25519KeyShare(string $data): ?string`
- `public static function pskKeyExchangeModes(array $modes = [0 => 1]): Renesans\Quic\Tls\TlsExtension`
- `public static function quicTransportParameters(string $parameters): Renesans\Quic\Tls\TlsExtension`
- `public static function serverName(string $hostname): Renesans\Quic\Tls\TlsExtension`
- `public static function signatureAlgorithms(array $schemes): Renesans\Quic\Tls\TlsExtension`
- `public static function supportedGroups(array $groups = [0 => 29]): Renesans\Quic\Tls\TlsExtension`
- `public static function supportedVersionsClient(): Renesans\Quic\Tls\TlsExtension`
- `public static function supportedVersionsServer(): Renesans\Quic\Tls\TlsExtension`

## `Renesans\Quic\Tls\Tls13KeySchedule`

**final class** · namespace `Renesans\Quic\Tls`

TLS 1.3 key schedule for TLS\_AES\_128\_GCM\_SHA256 (RFC 8446 Section 7.1), with QUIC packet key labels (RFC 9001 Section 5.1).

**Cases / Constants**

- `public const int HASH_LENGTH = 32`

**Methods**

- `public static function binder(string $psk, string $truncatedClientHello): string`
- `public static function binderKey(string $psk): string`
- `public static function binderWithEarlySecret(string $earlySecret, string $truncatedClientHello): string`
- `public static function clientApplicationTrafficSecret(string $masterSecret, string $transcriptHash): string`
- `public static function clientHandshakeTrafficSecret(string $handshakeSecret, string $transcriptHash): string`
- `public static function deriveSecret(string $secret, string $label, string $transcriptHash): string`
- `public static function earlySecret(?string $psk = null): string`
- `public static function earlyTrafficSecret(string $psk, string $clientHelloHash): string`
- `public static function earlyTrafficSecretWithEarlySecret(string $earlySecret, string $clientHelloHash): string`
- `public static function emptyHash(): string`
- `public static function finishedKey(string $trafficSecret): string`
- `public static function finishedVerifyData(string $trafficSecret, string $transcriptHash): string`
- `public static function handshakeSecret(string $earlySecret, string $sharedSecret): string`
- `public static function masterSecret(string $handshakeSecret): string`
- `public static function nextTrafficSecret(string $trafficSecret): string`
- `public static function packetKeys(string $trafficSecret): Renesans\Quic\Crypto\PacketKeys`
- `public static function resumptionMasterSecret(string $masterSecret, string $transcriptHash): string`
- `public static function resumptionPsk(string $resumptionMasterSecret, string $ticketNonce): string`
- `public static function serverApplicationTrafficSecret(string $masterSecret, string $transcriptHash): string`
- `public static function serverHandshakeTrafficSecret(string $handshakeSecret, string $transcriptHash): string`
- `public static function transcriptHash(string ...$handshakeMessages): string`
- `public static function updatedPacketKeys(string $trafficSecret, string $hpKey): Renesans\Quic\Crypto\PacketKeys`
- `public static function verifyFinished(string $trafficSecret, string $transcriptHash, string $verifyData): bool`

## `Renesans\Quic\Tls\Tls13Server`

**final class** · namespace `Renesans\Quic\Tls`

Server-side TLS 1.3 1-RTT handshake state machine for QUIC CRYPTO streams. Supports TLS\_AES\_128\_GCM\_SHA256 with X25519 and ECDSA/Ed25519 certificates.

**Methods**

- `public function __construct(OpenSSLAsymmetricKey|string $privateKey, array|string $certificate, int $signatureScheme = Renesans\Quic\Tls\CertificateVerify::ECDSA_SECP256R1_SHA256, ?string $alpn = 'h3', string $quicTransportParameters = '', ?Renesans\Quic\Tls\CertificateValidator $clientCertificateValidator = null, ?Renesans\Quic\Tls\ServerTicketStore $ticketStore = null)`
- `public function applicationSecrets(): ?Renesans\Quic\Tls\TrafficSecrets`
- `public function clientCertificate(): ?Renesans\Quic\Tls\CertificateMessage`
- `public function consumeKeyUpdateRequest(): bool`
- `public function createKeyUpdateMessage(bool $requestPeerUpdate = false): Renesans\Quic\Tls\HandshakeMessage`
- `public function earlyDataLimit(): int`
- `public function earlyKeys(): ?Renesans\Quic\Crypto\PacketKeys`
- `public function handshakeSecrets(): ?Renesans\Quic\Tls\TrafficSecrets`
- `public function isComplete(): bool`
- `public function isEarlyDataAccepted(): bool`
- `public function issueNewSessionTicket(int $lifetime = 86400, int $ageAdd = 0, int $maxEarlyData = 0): Renesans\Quic\Tls\NewSessionTicket`
- `public function masterSecret(): ?string`
- `public function nextPeerApplicationKeys(): ?Renesans\Quic\Crypto\PacketKeys`
- `public function peerTransportParameters(): ?Renesans\Quic\Transport\TransportParameters`
- `public function receive(string $cryptoData): array`
- `public function rotateSendApplicationSecret(): void`
- `public function transcriptHash(): string`

## `Renesans\Quic\Tls\TlsExtension`

**final readonly class** · namespace `Renesans\Quic\Tls`

**Properties**

- `public readonly int $type`
- `public readonly string $data`

**Methods**

- `public function __construct(int $type, string $data)`

## `Renesans\Quic\Tls\TlsSignature`

**final class** · namespace `Renesans\Quic\Tls`

**Methods**

- `public static function opensslAlgorithm(int $scheme): string|int`
- `public static function parameters(int $scheme): array`
- `public static function supportedSchemes(): array`

## `Renesans\Quic\Tls\TrafficSecrets`

**final readonly class** · namespace `Renesans\Quic\Tls`

**Properties**

- `public readonly Renesans\Quic\Crypto\PacketKeys $clientKeys`
- `public readonly Renesans\Quic\Crypto\PacketKeys $serverKeys`
- `public readonly string $clientSecret`
- `public readonly string $serverSecret`

**Methods**

- `public function __construct(string $clientSecret, string $serverSecret, Renesans\Quic\Crypto\PacketKeys $clientKeys, Renesans\Quic\Crypto\PacketKeys $serverKeys)`

## `Renesans\Quic\Tls\Transcript`

**final class** · namespace `Renesans\Quic\Tls`

**Cases / Constants**

- `public const int DEFAULT_MAX_BYTES = 262144`

**Methods**

- `public function __construct(int $maxBytes = self::DEFAULT_MAX_BYTES)`
- `public function bytes(): string`
- `public function hash(): string`
- `public function update(string $handshakeMessage): void`

## `Renesans\Quic\Tls\X25519`

**final class** · namespace `Renesans\Quic\Tls`

**Methods**

- `public static function fromPrivateKey(string $privateKeyBytes): Renesans\Quic\Tls\X25519KeyPair`
- `public static function generate(): Renesans\Quic\Tls\X25519KeyPair`

## `Renesans\Quic\Tls\X25519KeyPair`

**final readonly class** · namespace `Renesans\Quic\Tls`

**Properties**

- `public readonly string $privateKeyBytes`
- `public readonly string $publicKey`

**Methods**

- `public function __construct(string $privateKeyBytes, string $publicKey, ?OpenSSLAsymmetricKey $openSslPrivateKey = null)`
- `public function sharedSecret(string $peerPublicKey): string`

## `Renesans\Quic\Tls\X509`

**final class** · namespace `Renesans\Quic\Tls`

**Methods**

- `public static function derFromPem(string $pem): string`
- `public static function dersFromPem(string $pem): array`
- `public static function pemFromDer(string $der): string`

## `Renesans\Quic\Transport\TransportParameters`

**final class** · namespace `Renesans\Quic\Transport`

QUIC transport parameters (RFC 9000 Section 18, RFC 9221 DATAGRAM extension).

**Cases / Constants**

- `public const int ACK_DELAY_EXPONENT = 10`
- `public const int ACTIVE_CONNECTION_ID_LIMIT = 14`
- `public const int DISABLE_ACTIVE_MIGRATION = 12`
- `public const int INITIAL_MAX_DATA = 4`
- `public const int INITIAL_MAX_STREAMS_BIDI = 8`
- `public const int INITIAL_MAX_STREAMS_UNI = 9`
- `public const int INITIAL_MAX_STREAM_DATA_BIDI_LOCAL = 5`
- `public const int INITIAL_MAX_STREAM_DATA_BIDI_REMOTE = 6`
- `public const int INITIAL_MAX_STREAM_DATA_UNI = 7`
- `public const int INITIAL_SOURCE_CONNECTION_ID = 15`
- `public const int MAX_ACK_DELAY = 11`
- `public const int MAX_DATAGRAM_FRAME_SIZE = 32`
- `public const int MAX_IDLE_TIMEOUT = 1`
- `public const int MAX_UDP_PAYLOAD_SIZE = 3`
- `public const int ORIGINAL_DESTINATION_CONNECTION_ID = 0`
- `public const int PREFERRED_ADDRESS = 13`
- `public const int RESET_STREAM_AT = 29`
- `public const int RETRY_SOURCE_CONNECTION_ID = 16`
- `public const int STATELESS_RESET_TOKEN = 2`

**Properties**

- `public ?Renesans\Quic\ConnectionId $initialSourceConnectionId`
- `public ?Renesans\Quic\ConnectionId $originalDestinationConnectionId`
- `public ?Renesans\Quic\ConnectionId $retrySourceConnectionId`
- `public ?int $maxDatagramFrameSize`
- `public ?string $statelessResetToken`
- `public bool $disableActiveMigration`
- `public bool $resetStreamAt`
- `public int $ackDelayExponent`
- `public int $activeConnectionIdLimit`
- `public int $initialMaxData`
- `public int $initialMaxStreamDataBidiLocal`
- `public int $initialMaxStreamDataBidiRemote`
- `public int $initialMaxStreamDataUni`
- `public int $initialMaxStreamsBidi`
- `public int $initialMaxStreamsUni`
- `public int $maxAckDelay`
- `public int $maxIdleTimeout`
- `public int $maxUdpPayloadSize`

**Methods**

- `public function __construct(?Renesans\Quic\ConnectionId $originalDestinationConnectionId = null, int $maxIdleTimeout = 0, ?string $statelessResetToken = null, int $maxUdpPayloadSize = 65527, int $initialMaxData = 0, int $initialMaxStreamDataBidiLocal = 0, int $initialMaxStreamDataBidiRemote = 0, int $initialMaxStreamDataUni = 0, int $initialMaxStreamsBidi = 0, int $initialMaxStreamsUni = 0, int $ackDelayExponent = 3, int $maxAckDelay = 25, bool $disableActiveMigration = false, int $activeConnectionIdLimit = 2, ?Renesans\Quic\ConnectionId $initialSourceConnectionId = null, ?Renesans\Quic\ConnectionId $retrySourceConnectionId = null, ?int $maxDatagramFrameSize = null, bool $resetStreamAt = false)`
- `public static function decode(string $data, ?string $role = null): Renesans\Quic\Transport\TransportParameters`
- `public static function defaults(?Renesans\Quic\ConnectionId $initialSourceConnectionId = null): Renesans\Quic\Transport\TransportParameters`
- `public function encode(): string`

## `Renesans\Quic\VarInt`

**final class** · namespace `Renesans\Quic`

QUIC variable-length integer (RFC 9000 Section 16).

**Cases / Constants**

- `public const int MAX = 4611686018427387903`

**Methods**

- `public static function decode(string $data, int &$offset = 0): int`
- `public static function decodeAt(string $data, int $offset): array`
- `public static function encode(int $value): string`
- `public static function encodedLength(int $value): int`
- `public static function read(string $data, int $offset): array`

## `Renesans\Quic\WebTransport\Http2\ByteTransport`

**interface** · namespace `Renesans\Quic\WebTransport\Http2`

Duplex byte channel used by the HTTP/2 wire connection. Implementations are non-blocking: read() returns an empty string when no bytes are currently available, write() returns the number of accepted bytes (possibly zero) so the connection can retain the rest of its output buffer.

**Methods**

- `public function close(): void`
- `public function isClosed(): bool`
- `public function isEof(): bool`
- `public function read(): string`
- `public function write(string $data): int`

## `Renesans\Quic\WebTransport\Http2\DatagramTransport`

**interface** · namespace `Renesans\Quic\WebTransport\Http2`

Optional datagram capability for a WebTransport-over-HTTP/2 transport.

**Methods**

- `public function sendDatagram(int $sessionId, string $payload): void`

## `Renesans\Quic\WebTransport\Http2\Http2Connection`

**final class** · namespace `Renesans\Quic\WebTransport\Http2`

Incremental HTTP/2 wire connection built on the shared renesans/http2 connection layer (SETTINGS state, stream registry, flow control, header block assembly and frame validation).

**Methods**

- `public function __construct(Renesans\Quic\WebTransport\Http2\ByteTransport $transport, bool $isServer, ?Renesans\Http2\Settings $localSettings = null, int $maxHeaderBytes = 262144, int $maxHeaderCount = 512, int $maxContinuationFrames = 64, array $extraSettings = [])`
- `public function ackedLocalExtraSettings(): array` — Latest local extension SETTINGS values that the peer has acknowledged.
- `public function ackedLocalSetting(int $id): int`
- `public function ackedLocalSettings(): Renesans\Http2\Settings`
- `public function close(Renesans\Http2\ErrorCode|int $errorCode = Renesans\Http2\ErrorCode::NO_ERROR, string $debugData = ''): void`
- `public function endStream(int $streamId): void`
- `public function failureCode(): ?Renesans\Http2\ErrorCode`
- `public function failureMessage(): string`
- `public function flowControl(): Renesans\Http2\Connection\FlowControl`
- `public function hasStream(int $streamId): bool`
- `public function isClosed(): bool`
- `public function isClosing(): bool`
- `public function isFailed(): bool`
- `public function isHandshakeComplete(): bool`
- `public function isServer(): bool`
- `public function localExtraSettings(): array`
- `public function localSetting(int $id): int`
- `public function localSettings(): Renesans\Http2\Settings`
- `public function onClose(callable $listener): Renesans\Quic\WebTransport\Http2\Http2Connection`
- `public function onData(callable $listener): Renesans\Quic\WebTransport\Http2\Http2Connection` — The listener may return false when it buffered the payload without consuming it; flow-control credit is then withheld until release.
- `public function onGoAway(callable $listener): Renesans\Quic\WebTransport\Http2\Http2Connection`
- `public function onHeaders(callable $listener): Renesans\Quic\WebTransport\Http2\Http2Connection`
- `public function onReset(callable $listener): Renesans\Quic\WebTransport\Http2\Http2Connection`
- `public function onStreamClosed(callable $listener): Renesans\Quic\WebTransport\Http2\Http2Connection` — Called when a stream leaves the active stream table (fully closed or reset). Buffered application data is not discarded by the connection.
- `public function openStream(): int`
- `public function peerExtraSettings(): array`
- `public function peerSetting(int $id): int`
- `public function peerSettings(): Renesans\Http2\Settings`
- `public function priorities(): array`
- `public function priorityUpdates(): array`
- `public function pump(): bool`
- `public function receivedGoAway(): ?array`
- `public function releaseStreamCredit(int $streamId, int $bytes): void` — Releases flow-control credit for data that was delivered to the application and buffered there before being consumed.
- `public function resetStream(int $streamId, int $errorCode): void`
- `public function sendData(int $streamId, string $data, bool $endStream = false): void`
- `public function sendHeaders(int $streamId, array $headers, bool $endStream = false): void`
- `public function sendPriority(int $streamId, int $streamDependency, int $weight = 16, bool $exclusive = false): void`
- `public function stats(): array`
- `public function streamReceiveWindow(int $streamId): ?int`
- `public function streamSendWindow(int $streamId): ?int`
- `public function updateLocalSettings(array $entries): void` — Sends a SETTINGS update containing only the supplied entries and keeps an ACK-ordered snapshot of extension settings for initial session limits.

## `Renesans\Quic\WebTransport\Http2\Http2TransportException`

**final class** · namespace `Renesans\Quic\WebTransport\Http2`

Error raised for HTTP/2 wire-level violations or unsupported operations.

- Наследует: `RuntimeException`
- Реализует: `Stringable`, `Throwable`

**Properties**

- `public readonly Renesans\Http2\ErrorCode $errorCode`

**Methods**

- `public function __construct(Renesans\Http2\ErrorCode $errorCode, string $message)`

## `Renesans\Quic\WebTransport\Http2\Http2WebTransportAdapter`

**final class** · namespace `Renesans\Quic\WebTransport\Http2`

WebTransport-over-HTTP/2 adapter following draft-ietf-webtrans-http2-16. Each WebTransport session maps to exactly one bidirectional extended CONNECT HTTP/2 stream. Logical WebTransport streams, datagrams, flow control, resets and session close/drain are all multiplexed as capsules in DATA frames on that single CONNECT stream. No child HTTP/2 streams are opened.

- Реализует: `Renesans\Quic\WebTransport\Http2\DatagramTransport`, `Renesans\Quic\WebTransport\Http2\SessionAwareTransport`, `Renesans\Quic\WebTransport\Http2\StreamTransport`

**Methods**

- `public function __construct(Renesans\Quic\WebTransport\Http2\Http2Connection $connection, int $maxSessions = 256)`
- `public function acceptSession(int $streamId, array $responseHeaders = [], int $status = 200, ?int $initialMaxData = null, ?int $initialMaxStreamsBidi = null, ?int $initialMaxStreamsUni = null): Renesans\Quic\WebTransport\Http2\Http2WebTransportSession`
- `public function bindSession(Renesans\Quic\WebTransport\Http2\Http2WebTransportSession $session): void`
- `public function connectRequestHeaders(int $streamId): ?array`
- `public function connection(): Renesans\Quic\WebTransport\Http2\Http2Connection`
- `public function isConnectStreamClosed(int $sessionId): bool`
- `public function onConnectRequest(callable $listener): Renesans\Quic\WebTransport\Http2\Http2WebTransportAdapter`
- `public function openConnectStream(): int`
- `public function openSession(string $authority, string $path, array $headers = [], ?int $initialMaxData = null, ?int $initialMaxStreamsBidi = null, ?int $initialMaxStreamsUni = null): Renesans\Quic\WebTransport\Http2\Http2WebTransportSession`
- `public function pump(): bool`
- `public function rejectSession(int $streamId, int $status = 403, array $headers = []): void` — Rejects an extended CONNECT request with a non-2xx response.
- `public function releaseStreamCredit(int $sessionId, int $bytes): void`
- `public function resetStream(int $sessionId, int $streamId, int $errorCode): void`
- `public function sendData(int $sessionId, int $streamId, string $data, bool $fin = false): void`
- `public function sendDatagram(int $sessionId, string $payload): void`
- `public function sendHeaders(int $streamId, array $headers, bool $endStream = false): void`
- `public function session(int $sessionId): ?Renesans\Quic\WebTransport\Http2\Http2WebTransportSession`
- `public function sessions(): array`

## `Renesans\Quic\WebTransport\Http2\Http2WebTransportServer`

**final class** · namespace `Renesans\Quic\WebTransport\Http2`

Coroutine/EventLoop server-side entry point for WebTransport over HTTP/2 built on Renesans\\Server\\Connection. Usage with TcpServer: $wt = new Http2WebTransportServer($settings); $wt-&gt;onConnectRequest(function (int $streamId, array $headers, Http2WebTransportAdapter $adapter): void { $session = $adapter-&gt;acceptSession($streamId); $session-&gt;onDatagram(static function (string $payload) use ($session): void { $session-&gt;sendDatagram('echo:' . $payload); }); }); $tcp = new TcpServer('127.0.0.1:0', null, $loop); $tcp-&gt;onConnection(static function (Connection $connection) use ($wt): void { $wt-&gt;serve($connection); }); serve() must run inside a coroutine (TcpServer invokes its onConnection handlers inside Coroutine::createOn()) and blocks cooperatively until the connection is closed or reaches EOF. It can also be attached directly to HttpServer HTTP/2 connections, where the HTTP/2 preface was already consumed by HttpServer and $initialData contains the bytes buffered after it: $http = new HttpServer('127.0.0.1:0'); $http-&gt;onWebTransport(static function (Connection $connection, string $initialData) use ($wt): void { $wt-&gt;serve($connection, $initialData); }); Passing $initialData (even empty) tells serve()/attach() that the client connection preface was already consumed and must be replayed to the HTTP/2 layer; calling serve($connection) without it keeps the raw preamble mode.

**Methods**

- `public function __construct(?Renesans\Http2\Settings $localSettings = null, int $maxSessions = 256, int $readChunkSize = 65536, int $maxHeaderBytes = 262144, int $maxHeaderCount = 512, int $maxContinuationFrames = 64, ?callable $connectionFactory = null, array $extraSettings = [])`
- `public function adapterFor(Renesans\Server\Connection $connection): ?Renesans\Quic\WebTransport\Http2\Http2WebTransportAdapter` — Returns the adapter attached to a Connection, if any.
- `public function attach(Renesans\Server\Connection $connection, string $initialData = ''): Renesans\Quic\WebTransport\Http2\Http2WebTransportAdapter` — Creates the transport, HTTP/2 connection and WebTransport adapter for a server Connection without entering the pump loop. Listeners registered on this server are bound to the new adapter; a pending CONNECT request that arrives later is dispatched normally.
- `public function close(): void` — Gracefully closes all attached connections and active sessions.
- `public function connectionCount(): int` — Number of currently attached connections.
- `public function onConnectRequest(callable $listener): Renesans\Quic\WebTransport\Http2\Http2WebTransportServer` — Registers a listener for incoming WebTransport extended CONNECT requests. The listener receives the HTTP/2 stream id, the request headers and the adapter that owns the request so it can call acceptSession()/rejectSession(). Two-argument listeners remain compatible at runtime (the third argument is simply ignored by PHP user-defined callables).
- `public function pump(Renesans\Server\Connection $connection): bool`
- `public function serve(Renesans\Server\Connection $connection, string $initialData = ''): void` — Attaches the connection and runs its pump loop cooperatively until the HTTP/2 connection or the underlying server connection is closed.

## `Renesans\Quic\WebTransport\Http2\Http2WebTransportSession`

**final class** · namespace `Renesans\Quic\WebTransport\Http2`

Transport-independent WebTransport-over-HTTP/2 session following draft-ietf-webtrans-http2-16. One HTTP/2 extended CONNECT stream carries all WebTransport capsules: logical streams (QUIC-style stream IDs), datagrams, flow control, resets and session close/drain. Logical WebTransport streams never map to separate HTTP/2 streams. This class is the public session facade; protocol state and mechanics are delegated to internal collaborators in the Internal namespace.

**Cases / Constants**

- `public const int MAX_PENDING_DATAGRAMS = 1024`
- `public const int MAX_PENDING_DATAGRAM_BYTES = 1048576`
- `public const int MAX_PENDING_INCOMING_STREAMS = 256`
- `public const int MAX_TRACKED_STREAMS = 1024`
- `public const string BLOCKED_DATA = 'data'`
- `public const string BLOCKED_STREAMS_BIDI = 'streams_bidi'`
- `public const string BLOCKED_STREAMS_UNI = 'streams_uni'`
- `public const string BLOCKED_STREAM_DATA = 'stream_data'`
- `public const string HEADER_INIT = 'webtransport-init'`
- `public const string PROTOCOL = 'webtransport'`

**Properties**

- `public readonly bool $isServer`
- `public readonly int $sessionId`

**Methods**

- `public function __construct(Renesans\Quic\WebTransport\Http2\StreamTransport $transport, int $sessionId, bool $isServer, int $initialMaxData = self::DEFAULT_INITIAL_LIMIT, int $initialMaxStreamsBidi = 100, int $initialMaxStreamsUni = 100, array $connectHeaders = [], ?int $initialRecvMaxData = null, ?int $initialRecvMaxStreamsBidi = null, ?int $initialRecvMaxStreamsUni = null, ?int $initialSendStreamDataUni = null, ?int $initialSendStreamDataLocalBidi = null, ?int $initialSendStreamDataRemoteBidi = null, ?int $initialRecvStreamDataUni = null, ?int $initialRecvStreamDataLocalBidi = null, ?int $initialRecvStreamDataRemoteBidi = null)`
- `public static function acceptServer(Renesans\Quic\WebTransport\Http2\StreamTransport $transport, int $sessionId, array $connectHeaders, array $responseHeaders = [], int $status = 200, ?int $initialMaxData = self::DEFAULT_INITIAL_LIMIT, ?int $initialMaxStreamsBidi = 100, ?int $initialMaxStreamsUni = 100, ?int $recvMaxData = null, ?int $recvMaxStreamsBidi = null, ?int $recvMaxStreamsUni = null, ?int $sendStreamDataUni = null, ?int $sendStreamDataLocalBidi = null, ?int $sendStreamDataRemoteBidi = null, ?int $recvStreamDataUni = null, ?int $recvStreamDataLocalBidi = null, ?int $recvStreamDataRemoteBidi = null): Renesans\Quic\WebTransport\Http2\Http2WebTransportSession`
- `public function applyReceiveLimits(int $maxData, int $maxStreamsBidi, int $maxStreamsUni, int $streamDataUni, int $streamDataLocalBidi, int $streamDataRemoteBidi): void` — Applies the final initial receive limits computed by the adapter from local SETTINGS acknowledged before the accepting response was sent and the local WebTransport-Init header.
- `public function assertApplicationErrorCode(int $errorCode): void`
- `public function assertCanSendStreamData(Renesans\Quic\WebTransport\Http2\Http2WebTransportStream $stream, int $length): void`
- `public function beforeSendData(int $length): void`
- `public function blockedDataLimit(): ?int`
- `public function blockedStreamDataLimit(int $streamId): ?int`
- `public function blockedStreamsBidiLimit(): ?int`
- `public function blockedStreamsLimit(bool $bidirectional): ?int`
- `public function blockedStreamsUniLimit(): ?int`
- `public function close(int $errorCode = 0, string $reason = ''): void`
- `public function closeErrorCode(): ?int`
- `public function closeReason(): string`
- `public static function connectHeaders(string $authority, string $path, array $headers = [], bool $schemeHttps = true): array`
- `public function deliverDatagram(string $payload): void`
- `public function drain(int $errorCode = 0, string $reason = ''): void`
- `public function drainErrorCode(): ?int`
- `public function drainReason(): string`
- `public function grantMaxData(int $maxData): void`
- `public function grantMaxStreamData(int $streamId, int $maxStreamData): void`
- `public function grantMaxStreams(bool $bidirectional, int $maxStreams): void`
- `public function handleCapsule(Renesans\Quic\Http3\Capsule $capsule): void`
- `public function handleResponseHeaders(array $headers): void`
- `public function hasIncompleteCapsule(): bool` — Decodes a chunk of coalesced/partial capsules carried in HTTP/2 DATA frames and returns how many bytes of this chunk were consumed synchronously (and can therefore get HTTP/2 flow-control credit now).
- `public function isClosed(): bool`
- `public function isClosedByPeer(): bool`
- `public function isDraining(): bool`
- `public function isEstablished(): bool`
- `public function isRejected(): bool`
- `public static function isWebTransportConnect(array $headers): bool`
- `public function lastConnectHeaders(): array`
- `public function markEstablished(): void`
- `public function markRejected(): void`
- `public function markRemoteClosed(?int $errorCode = null, string $reason = '', bool $sendEndStream = true): void`
- `public function markRemoteDraining(?int $errorCode = null, string $reason = ''): void`
- `public function onBlocked(callable $callback): Renesans\Quic\WebTransport\Http2\Http2WebTransportSession`
- `public function onClosed(callable $callback): Renesans\Quic\WebTransport\Http2\Http2WebTransportSession`
- `public function onDatagram(callable $callback): Renesans\Quic\WebTransport\Http2\Http2WebTransportSession`
- `public function onDraining(callable $callback): Renesans\Quic\WebTransport\Http2\Http2WebTransportSession`
- `public function onEstablished(callable $callback): Renesans\Quic\WebTransport\Http2\Http2WebTransportSession`
- `public function onStream(callable $callback): Renesans\Quic\WebTransport\Http2\Http2WebTransportSession`
- `public function openBidirectionalStream(): Renesans\Quic\WebTransport\Http2\Http2WebTransportStream`
- `public static function openClient(Renesans\Quic\WebTransport\Http2\StreamTransport $transport, string $authority, string $path, array $headers = [], ?int $initialMaxData = self::DEFAULT_INITIAL_LIMIT, ?int $initialMaxStreamsBidi = 100, ?int $initialMaxStreamsUni = 100, ?int $sessionId = null, ?int $recvMaxData = null, ?int $recvMaxStreamsBidi = null, ?int $recvMaxStreamsUni = null, ?int $sendStreamDataUni = null, ?int $sendStreamDataLocalBidi = null, ?int $sendStreamDataRemoteBidi = null, ?int $recvStreamDataUni = null, ?int $recvStreamDataLocalBidi = null, ?int $recvStreamDataRemoteBidi = null): Renesans\Quic\WebTransport\Http2\Http2WebTransportSession`
- `public function openUnidirectionalStream(): Renesans\Quic\WebTransport\Http2\Http2WebTransportStream`
- `public function protocolErrorCode(): ?int`
- `public function receiveCapsuleData(string $data): int`
- `public function receiveMaxData(): int`
- `public function receiveMaxStreams(bool $bidirectional): int`
- `public function receivedStream(int $streamId): ?Renesans\Quic\WebTransport\Http2\Http2WebTransportStream`
- `public function recordSentStreamData(int $length): void`
- `public function releaseTransportCredit(int $bytes): void`
- `public function removeStreamIfClosed(Renesans\Quic\WebTransport\Http2\Http2WebTransportStream $stream): void`
- `public function resetStream(int $streamId, int $errorCode = 0, int $reliableSize = 0): void`
- `public function sendDataBlocked(?int $limit = null): void`
- `public function sendDatagram(string $payload): void`
- `public function sendMaxData(): int`
- `public function sendMaxStreamData(bool $unidirectional, bool $localBidi): int`
- `public function sendMaxStreams(bool $bidirectional): int`
- `public function sendResetStreamCapsule(int $streamId, int $errorCode, int $reliableSize): void`
- `public function sendStopSendingCapsule(int $streamId, int $errorCode): void`
- `public function sendStreamData(int $streamId, string $data, bool $fin = false): void`
- `public function sendStreamDataBlocked(int $streamId, ?int $limit = null): void`
- `public function sendStreamDataCapsules(int $streamId, string $data, bool $fin = false): void`
- `public function sendStreamFinCapsule(int $streamId): void`
- `public function sendStreamsBlocked(bool $bidirectional, ?int $limit = null): void`
- `public static function validateConnectHeaders(array $headers): void`

## `Renesans\Quic\WebTransport\Http2\Http2WebTransportStream`

**final class** · namespace `Renesans\Quic\WebTransport\Http2`

Logical WebTransport stream multiplexed inside WT\_STREAM capsules on a single HTTP/2 CONNECT stream (draft-ietf-webtrans-http2-16).

**Cases / Constants**

- `public const int MAX_PENDING_BYTES = 1048576`
- `public const int MAX_PENDING_EVENTS = 1024`

**Properties**

- `public readonly bool $bidirectional`
- `public readonly bool $localInitiated`
- `public readonly int $sessionId`
- `public readonly int $streamId`

**Methods**

- `public function __construct(Renesans\Quic\WebTransport\Http2\Http2WebTransportSession $session, int $streamId, int $sessionId, bool $canRead, bool $canWrite, bool $localInitiated, bool $bidirectional, int $sendMaxStreamData, int $recvMaxStreamData)`
- `public function applyInitialReceiveLimit(int $limit): void`
- `public function blockedSendLimit(): ?int`
- `public function canRead(): bool`
- `public function canWrite(): bool`
- `public function finish(): void`
- `public function grantReceiveLimit(int $maximumStreamData): void`
- `public function hasReceivedStopSending(): bool`
- `public function hasSentStopSending(): bool`
- `public function id(): int`
- `public function increaseSendLimit(int $maximumStreamData): void`
- `public function isBidirectional(): bool`
- `public function isClosed(): bool`
- `public function isLocalInitiated(): bool`
- `public function isLocalReset(): bool`
- `public function isLocalSendClosed(): bool`
- `public function isRemoteFinished(): bool`
- `public function isRemoteReset(): bool`
- `public function isRemoteSendClosed(): bool`
- `public function isRemovedFromSession(): bool`
- `public function isReset(): bool`
- `public function markRemoteReset(int $errorCode, int $reliableSize): void`
- `public function markStopSendingReceived(int $errorCode): void`
- `public function notifySessionStreamClosed(): void`
- `public function onData(callable $callback): Renesans\Quic\WebTransport\Http2\Http2WebTransportStream`
- `public function onReset(callable $callback): Renesans\Quic\WebTransport\Http2\Http2WebTransportStream`
- `public function receive(string $data, bool $fin, int $creditBytes = 0): bool`
- `public function receiveMaxStreamData(): int`
- `public function receivedDataBytes(): int`
- `public function recordBlockedSendLimit(int $limit): void`
- `public function reset(int $errorCode = 0): void`
- `public function resetErrorCode(): ?int`
- `public function resetReliableSize(): ?int`
- `public function sendMaxStreamData(): int`
- `public function sentDataBytes(): int`
- `public function stopSending(int $errorCode = 0): void`
- `public function write(string $data, bool $fin = false): void`

## `Renesans\Quic\WebTransport\Http2\InMemoryStreamTransport`

**final class** · namespace `Renesans\Quic\WebTransport\Http2`

In-memory StreamTransport/DatagramTransport used to exercise the WebTransport-over-HTTP/2 layer without a concrete HTTP/2 stack.

- Реализует: `Renesans\Quic\WebTransport\Http2\DatagramTransport`, `Renesans\Quic\WebTransport\Http2\StreamTransport`

**Methods**

- `public function __construct(int $firstStreamId = 1)`
- `public function clearSent(): void`
- `public function isConnectStreamClosed(int $sessionId): bool`
- `public function onData(callable $listener): Renesans\Quic\WebTransport\Http2\InMemoryStreamTransport`
- `public function onDatagram(callable $listener): Renesans\Quic\WebTransport\Http2\InMemoryStreamTransport`
- `public function onHeaders(callable $listener): Renesans\Quic\WebTransport\Http2\InMemoryStreamTransport`
- `public function onReset(callable $listener): Renesans\Quic\WebTransport\Http2\InMemoryStreamTransport`
- `public function openConnectStream(): int`
- `public function releaseStreamCredit(int $sessionId, int $bytes): void`
- `public function releasedCredit(): array`
- `public function resetStream(int $sessionId, int $streamId, int $errorCode): void`
- `public function sendData(int $sessionId, int $streamId, string $data, bool $fin = false): void`
- `public function sendDatagram(int $sessionId, string $payload): void`
- `public function sendHeaders(int $streamId, array $headers, bool $endStream = false): void`
- `public function sent(): array`

## `Renesans\Quic\WebTransport\Http2\ServerConnectionByteTransport`

**final class** · namespace `Renesans\Quic\WebTransport\Http2`

Coroutine-aware ByteTransport backed by Renesans\\Server\\Connection. read() cooperatively suspends the current coroutine inside Connection::read() until data arrives, the peer reaches EOF or the connection is closed. No additional EventLoop watcher is registered on the underlying stream: Connection already owns the readable watcher, so this transport never busy-loops and never competes with the server loop. Must be pumped from inside a coroutine (for example a TcpServer onConnection handler), because Connection::read() requires a coroutine context to suspend.

- Реализует: `Renesans\Quic\WebTransport\Http2\ByteTransport`

**Methods**

- `public function __construct(Renesans\Server\Connection $connection, int $readChunkSize = 65536, string $initialData = '')`
- `public function close(): void`
- `public function isClosed(): bool`
- `public function isEof(): bool`
- `public function read(): string`
- `public function write(string $data): int`

## `Renesans\Quic\WebTransport\Http2\SessionAwareTransport`

**interface** · namespace `Renesans\Quic\WebTransport\Http2`

Optional StreamTransport hook invoked when a WebTransport session is bound to its transport, allowing connection adapters to route inbound frames.

**Methods**

- `public function bindSession(Renesans\Quic\WebTransport\Http2\Http2WebTransportSession $session): void`

## `Renesans\Quic\WebTransport\Http2\StreamByteTransport`

**final class** · namespace `Renesans\Quic\WebTransport\Http2`

Non-blocking ByteTransport over a PHP stream resource (TCP loopback, stream\_socket\_pair, TLS stream, or an accepted server socket).

- Реализует: `Renesans\Quic\WebTransport\Http2\ByteTransport`

**Methods**

- `public function __construct(mixed $stream, int $readChunkSize = 65536)`
- `public function close(): void`
- `public function isClosed(): bool`
- `public function isEof(): bool`
- `public function read(): string`
- `public function write(string $data): int`

## `Renesans\Quic\WebTransport\Http2\StreamTransport`

**interface** · namespace `Renesans\Quic\WebTransport\Http2`

Transport-independent HTTP/2 stream primitive for WebTransport sessions. A session owns exactly one HTTP/2 CONNECT stream; all WebTransport streams are multiplexed as capsules carried in DATA frames on that stream.

**Methods**

- `public function isConnectStreamClosed(int $sessionId): bool`
- `public function openConnectStream(): int`
- `public function releaseStreamCredit(int $sessionId, int $bytes): void`
- `public function resetStream(int $sessionId, int $streamId, int $errorCode): void`
- `public function sendData(int $sessionId, int $streamId, string $data, bool $fin = false): void`
- `public function sendHeaders(int $streamId, array $headers, bool $endStream = false): void`

## `Renesans\Quic\WebTransport\Http2\WebTransportHttp2Settings`

**final class** · namespace `Renesans\Quic\WebTransport\Http2`

HTTP/2 SETTINGS identifiers and error codes used by WebTransport over HTTP/2 (draft-ietf-webtrans-http2-16).

**Cases / Constants**

- `public const int ENABLE_CONNECT_PROTOCOL = 8`
- `public const int MAX_ERROR_CODE = 4294967295`
- `public const int MAX_STREAM_COUNT = 1152921504606846976`
- `public const int MAX_VARINT = 4611686018427387903`
- `public const int WT_ENABLED = 11111`
- `public const int WT_ERROR = 256` — Draft-16 leaves the WebTransport HTTP/2 error codes as 0xTBD. These explicit values are used for RST\_STREAM of a failing CONNECT stream.
- `public const int WT_FLOW_CONTROL_ERROR = 258`
- `public const int WT_INITIAL_MAX_DATA = 11105`
- `public const int WT_INITIAL_MAX_STREAMS_BIDI = 11109`
- `public const int WT_INITIAL_MAX_STREAMS_UNI = 11108`
- `public const int WT_INITIAL_MAX_STREAM_DATA_BIDI_LOCAL = 11107`
- `public const int WT_INITIAL_MAX_STREAM_DATA_BIDI_REMOTE = 11110`
- `public const int WT_INITIAL_MAX_STREAM_DATA_UNI = 11106`
- `public const int WT_STREAM_STATE_ERROR = 257`

**Methods**

- `public static function defaultInitialLimits(): array` — Initial WebTransport limits advertised by default through HTTP/2 SETTINGS. They match the Http2WebTransportSession defaults.
- `public static function incomingStreamDataLimits(array $settings, array $init): array` — Maps a WebTransport-Init header dictionary or SETTINGS array (as seen from the endpoint that advertised it) to that endpoint's incoming stream data limits.
- `public static function isStandardSetting(int $id): bool`
- `public static function standardSettingIds(): array`
- `public static function validateValue(int $id, int $value): void`
- `public static function webTransportClientExtras(array $overrides = []): array`
- `public static function webTransportServerExtras(array $overrides = []): array`

## `Renesans\Quic\WebTransport\Http2\WebTransportInit`

**final class** · namespace `Renesans\Quic\WebTransport\Http2`

Parser and encoder for the WebTransport-Init Structured Field Dictionary (RFC 9651) defined by draft-ietf-webtrans-http2-16 section 4.3.2.

**Methods**

- `public static function appendHeader(array $headers, array $limits): array`
- `public static function encode(array $limits): string`
- `public static function fromHeaders(array $headers): array`
- `public static function parse(string $value): array`

## `Renesans\Quic\WebTransport\WebTransportCapsule`

**final class** · namespace `Renesans\Quic\WebTransport`

**Cases / Constants**

- `public const int CLOSE_SESSION = 10307`
- `public const int DATAGRAM = 0`
- `public const int DATA_BLOCKED = 420171073`
- `public const int DRAIN_SESSION = 30894`
- `public const int MAX_APPLICATION_ERROR = 4294967295`
- `public const int MAX_DATA = 420171069`
- `public const int MAX_STREAMS_BIDI = 420171071`
- `public const int MAX_STREAMS_UNI = 420171072`
- `public const int MAX_STREAM_COUNT = 1152921504606846976`
- `public const int MAX_STREAM_DATA = 420171070`
- `public const int PADDING = 420171064`
- `public const int RESET_STREAM = 420171065`
- `public const int STOP_SENDING = 420171066`
- `public const int STREAM = 420171068`
- `public const int STREAMS_BLOCKED_BIDI = 420171075`
- `public const int STREAMS_BLOCKED_UNI = 420171076`
- `public const int STREAM_DATA_BLOCKED = 420171074`
- `public const int STREAM_FIN = 420171067`
- `public const int WT_ALPN_ERROR = 135771101`
- `public const int WT_APPLICATION_ERROR_FIRST = 91141958510811`
- `public const int WT_APPLICATION_ERROR_LAST = 91146396643682`
- `public const int WT_BUFFERED_STREAM_REJECTED = 966049156`
- `public const int WT_FLOW_CONTROL_ERROR = 73221255`
- `public const int WT_REQUIREMENTS_NOT_MET = 556535112`
- `public const int WT_SESSION_GONE = 386759528`

**Methods**

- `public static function applicationToHttpCode(int $errorCode): int`
- `public static function httpToApplicationCode(int $httpCode): ?int`

## `Renesans\Quic\WebTransport\WebTransportSession`

**final class** · namespace `Renesans\Quic\WebTransport`

**Cases / Constants**

- `public const string BLOCKED_DATA = 'data'`
- `public const string BLOCKED_STREAMS_BIDI = 'streams_bidi'`
- `public const string BLOCKED_STREAMS_UNI = 'streams_uni'`

**Properties**

- `public readonly bool $isServer`
- `public readonly int $sessionId`

**Methods**

- `public function __construct(Renesans\Quic\Http3\Http3Connection $http3, int $sessionId, bool $isServer)`
- `public function acceptRemoteStream(int $streamId, bool $bidirectional, string $data, bool $fin, ?int $headerLength = null): void`
- `public function beforeSendData(int $length): void`
- `public function blockedDataLimit(): ?int`
- `public function blockedStreamsBidiLimit(): ?int`
- `public function blockedStreamsLimit(bool $bidirectional): ?int`
- `public function blockedStreamsUniLimit(): ?int`
- `public function bufferedCapsuleBytes(): int`
- `public function close(int $errorCode = 0, string $reason = ''): void`
- `public function closeErrorCode(): ?int`
- `public function closeReason(): string`
- `public function deliverDatagram(string $payload): void`
- `public function drain(int $errorCode = 0, string $reason = ''): void`
- `public function drainErrorCode(): ?int`
- `public function drainReason(): string`
- `public function grantMaxData(int $maxData): void`
- `public function grantMaxStreams(bool $bidirectional, int $maxStreams): void`
- `public function handleCapsule(Renesans\Quic\Http3\Capsule $capsule): void`
- `public function handleStreamReset(int $streamId, int $errorCode, int $reliableSize = 0): void`
- `public function hasIncompleteCapsule(): bool`
- `public function isClosed(): bool`
- `public function isClosedByPeer(): bool`
- `public function isDraining(): bool`
- `public function isEstablished(): bool`
- `public function markEstablished(): void`
- `public function markRejected(): void`
- `public function markRemoteClosed(?int $errorCode = null, string $reason = '', bool $sendFinish = false): void`
- `public function markRemoteDraining(?int $errorCode = null, string $reason = ''): void`
- `public function onBlocked(callable $callback): Renesans\Quic\WebTransport\WebTransportSession`
- `public function onClosed(callable $callback): Renesans\Quic\WebTransport\WebTransportSession`
- `public function onDatagram(callable $callback): Renesans\Quic\WebTransport\WebTransportSession`
- `public function onDraining(callable $callback): Renesans\Quic\WebTransport\WebTransportSession`
- `public function onEstablished(callable $callback): Renesans\Quic\WebTransport\WebTransportSession`
- `public function onStream(callable $callback): Renesans\Quic\WebTransport\WebTransportSession`
- `public function openBidirectionalStream(): Renesans\Quic\WebTransport\WebTransportStream`
- `public function openUnidirectionalStream(): Renesans\Quic\WebTransport\WebTransportStream`
- `public function pollStreamResets(): void`
- `public function receiveCapsuleData(string $data): void` — Decodes a chunk of coalesced/partial session-stream capsules.
- `public function receiveMaxData(): int`
- `public function receiveMaxStreams(bool $bidirectional): int`
- `public function receiveStreamData(int $streamId, string $data, bool $fin): void`
- `public function resetStream(int $streamId, int $errorCode, int $reliableSize): void`
- `public function sendDataBlocked(?int $limit = null): void`
- `public function sendDatagram(string $payload): void`
- `public function sendMaxData(): int`
- `public function sendMaxStreams(bool $bidirectional): int`
- `public function sendStreamsBlocked(bool $bidirectional, ?int $limit = null): void`

## `Renesans\Quic\WebTransport\WebTransportStream`

**final class** · namespace `Renesans\Quic\WebTransport`

**Properties**

- `public readonly int $sessionId`
- `public readonly int $streamId`

**Methods**

- `public function __construct(Renesans\Quic\Http3\Http3Connection $http3, int $streamId, int $sessionId, bool $canRead, bool $canWrite, ?Renesans\Quic\WebTransport\WebTransportSession $session = null, int $headerLength = 0, ?string $pendingHeader = null)`
- `public function canRead(): bool`
- `public function canWrite(): bool`
- `public function finish(): void`
- `public function id(): int`
- `public function isRemoteFinished(): bool`
- `public function isReset(): bool`
- `public function markReset(?int $errorCode, int $reliableSize = 0): void`
- `public function onData(callable $callback): Renesans\Quic\WebTransport\WebTransportStream`
- `public function onReset(callable $callback): Renesans\Quic\WebTransport\WebTransportStream`
- `public function receive(string $data, bool $fin): void`
- `public function reliableSize(): int`
- `public function reset(int $errorCode = 0): void`
- `public function resetErrorCode(): ?int`
- `public function resetReliableSize(): ?int`
- `public function write(string $data, bool $fin = false): void`

