# Пакет `renesans/quic`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\Quic`, `Renesans\Quic\Crypto`, `Renesans\Quic\Frame`, `Renesans\Quic\Packet`, `Renesans\Quic\Tls`. Публичных типов: 71.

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

## `Renesans\Quic\Tls\CertificateSigner`

**final class** · namespace `Renesans\Quic\Tls`

**Methods**

- `public static function sign(string $transcriptHash, OpenSSLAsymmetricKey|string $privateKey, int $signatureScheme, bool $server = true): Renesans\Quic\Tls\CertificateVerify`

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
- `public function supportedVersions(): array`
- `public function toMessage(): Renesans\Quic\Tls\HandshakeMessage`
- `public function x25519KeyShare(): ?string`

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

**Methods**

- `public function bufferedBytes(): int`
- `public function push(string $data): array`

## `Renesans\Quic\Tls\HandshakeCodec`

**final class** · namespace `Renesans\Quic\Tls`

**Methods**

- `public static function decodeAll(string $data): array`
- `public static function encode(Renesans\Quic\Tls\HandshakeMessage $message): string`

## `Renesans\Quic\Tls\HandshakeMessage`

**final readonly class** · namespace `Renesans\Quic\Tls`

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

## `Renesans\Quic\Tls\Tls13Client`

**final class** · namespace `Renesans\Quic\Tls`

Client-side TLS 1.3 1-RTT handshake state machine for QUIC CRYPTO streams.

**Methods**

- `public function __construct(?string $alpn = 'h3', string $quicTransportParameters = '')`
- `public function applicationSecrets(): ?Renesans\Quic\Tls\TrafficSecrets`
- `public function handshakeSecrets(): ?Renesans\Quic\Tls\TrafficSecrets`
- `public function isComplete(): bool`
- `public function masterSecret(): ?string`
- `public function receive(string $cryptoData): array`
- `public function serverCertificate(): ?Renesans\Quic\Tls\CertificateMessage`
- `public function start(): Renesans\Quic\Tls\HandshakeOutput`
- `public function transcriptHash(): string`

## `Renesans\Quic\Tls\Tls13Extensions`

**final class** · namespace `Renesans\Quic\Tls`

**Methods**

- `public static function alpn(array $protocols): Renesans\Quic\Tls\TlsExtension`
- `public static function keyShareClient(string $x25519PublicKey): Renesans\Quic\Tls\TlsExtension`
- `public static function keyShareServer(string $x25519PublicKey): Renesans\Quic\Tls\TlsExtension`
- `public static function parseAlpn(string $data): array`
- `public static function parseClientSupportedVersions(string $data): array`
- `public static function parseClientX25519KeyShare(string $data): ?string`
- `public static function parseServerSupportedVersion(string $data): int`
- `public static function parseServerX25519KeyShare(string $data): ?string`
- `public static function quicTransportParameters(string $parameters): Renesans\Quic\Tls\TlsExtension`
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

- `public static function clientApplicationTrafficSecret(string $masterSecret, string $transcriptHash): string`
- `public static function clientHandshakeTrafficSecret(string $handshakeSecret, string $transcriptHash): string`
- `public static function deriveSecret(string $secret, string $label, string $transcriptHash): string`
- `public static function earlySecret(?string $psk = null): string`
- `public static function emptyHash(): string`
- `public static function finishedKey(string $trafficSecret): string`
- `public static function finishedVerifyData(string $trafficSecret, string $transcriptHash): string`
- `public static function handshakeSecret(string $earlySecret, string $sharedSecret): string`
- `public static function masterSecret(string $handshakeSecret): string`
- `public static function nextTrafficSecret(string $trafficSecret): string`
- `public static function packetKeys(string $trafficSecret): Renesans\Quic\Crypto\PacketKeys`
- `public static function serverApplicationTrafficSecret(string $masterSecret, string $transcriptHash): string`
- `public static function serverHandshakeTrafficSecret(string $handshakeSecret, string $transcriptHash): string`
- `public static function transcriptHash(string ...$handshakeMessages): string`
- `public static function verifyFinished(string $trafficSecret, string $transcriptHash, string $verifyData): bool`

## `Renesans\Quic\Tls\Tls13Server`

**final class** · namespace `Renesans\Quic\Tls`

Server-side TLS 1.3 1-RTT handshake state machine for QUIC CRYPTO streams. Supports TLS\_AES\_128\_GCM\_SHA256 with X25519 and ECDSA/Ed25519 certificates.

**Methods**

- `public function __construct(OpenSSLAsymmetricKey|string $privateKey, string $certificate, int $signatureScheme = Renesans\Quic\Tls\CertificateVerify::ECDSA_SECP256R1_SHA256, ?string $alpn = 'h3', string $quicTransportParameters = '')`
- `public function applicationSecrets(): ?Renesans\Quic\Tls\TrafficSecrets`
- `public function handshakeSecrets(): ?Renesans\Quic\Tls\TrafficSecrets`
- `public function isComplete(): bool`
- `public function masterSecret(): ?string`
- `public function receive(string $cryptoData): array`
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

**Methods**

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

- `public function __construct(OpenSSLAsymmetricKey $privateKey, string $privateKeyBytes, string $publicKey)`
- `public function sharedSecret(string $peerPublicKey): string`

## `Renesans\Quic\Tls\X509`

**final class** · namespace `Renesans\Quic\Tls`

**Methods**

- `public static function derFromPem(string $pem): string`
- `public static function pemFromDer(string $der): string`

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

