# Пакет `renesans/quic`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\Quic`, `Renesans\Quic\Crypto`, `Renesans\Quic\Frame`, `Renesans\Quic\Packet`. Публичных типов: 43.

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
- `public static function open(string $protectedPacket, Renesans\Quic\Crypto\PacketKeys $keys, int $shortDestinationIdLength = 0): Renesans\Quic\Packet\Packet`
- `public static function protect(Renesans\Quic\Packet\Packet $packet, Renesans\Quic\Crypto\PacketKeys $keys): string`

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

## `Renesans\Quic\FrameCodec`

**final class** · namespace `Renesans\Quic`

QUIC v1 frame codec (RFC 9000 Section 19).

**Methods**

- `public static function decode(string $payload, int &$offset = 0): Renesans\Quic\Frame\Frame`
- `public static function decodeAll(string $payload): array`
- `public static function encode(Renesans\Quic\Frame\Frame $frame): string`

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

## `Renesans\Quic\QuicException`

**final class** · namespace `Renesans\Quic`

- Наследует: `RuntimeException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Quic\VarInt`

**final class** · namespace `Renesans\Quic`

QUIC variable-length integer (RFC 9000 Section 16).

**Cases / Constants**

- `public const int MAX = 4611686018427387903`

**Methods**

- `public static function decode(string $data, int &$offset = 0): int`
- `public static function decodeAt(string $data, int $offset): array`
- `public static function encode(int $value): string`
- `public static function read(string $data, int $offset): array`

