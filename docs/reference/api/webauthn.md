# Пакет `renesans/webauthn`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\WebAuthn`. Публичных типов: 38.

## `Renesans\WebAuthn\AtomicCredentialStoreInterface`

**interface** · namespace `Renesans\WebAuthn`

- Расширяет интерфейсы: `Renesans\WebAuthn\CredentialStoreInterface`

**Methods**

- `public function saveIfAbsent(Renesans\WebAuthn\Credential $credential): bool`

## `Renesans\WebAuthn\AuthenticatedCredential`

**final readonly class** · namespace `Renesans\WebAuthn`

**Properties**

- `public readonly Renesans\WebAuthn\Credential $credential`
- `public readonly bool $backupEligible`
- `public readonly bool $backupState`
- `public readonly bool $userVerified`
- `public readonly int $newSignCount`
- `public readonly string $userId`

**Methods**

- `public function __construct(Renesans\WebAuthn\Credential $credential, string $userId, int $newSignCount, bool $userVerified, bool $backupEligible, bool $backupState)`

## `Renesans\WebAuthn\AuthenticationException`

**class** · namespace `Renesans\WebAuthn`

- Наследует: `Renesans\WebAuthn\WebAuthnException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\WebAuthn\AuthenticationOptions`

**final readonly class** · namespace `Renesans\WebAuthn`

**Properties**

- `public readonly array $publicKey`
- `public readonly string $challenge`

**Methods**

- `public function __construct(string $challenge, array $publicKey)`
- `public function toArray(): array`
- `public function toJson(): string`

## `Renesans\WebAuthn\AuthenticationResponse`

**final readonly class** · namespace `Renesans\WebAuthn`

**Properties**

- `public readonly ?string $userHandle`
- `public readonly string $authenticatorData`
- `public readonly string $clientDataJSON`
- `public readonly string $credentialId`
- `public readonly string $signature`

**Methods**

- `public function __construct(string $clientDataJSON, string $authenticatorData, string $signature, string $credentialId, ?string $userHandle = null)`
- `public static function fromArray(array $data): Renesans\WebAuthn\AuthenticationResponse`
- `public static function fromJson(string $json): Renesans\WebAuthn\AuthenticationResponse`

## `Renesans\WebAuthn\CborByteString`

**final readonly class** · namespace `Renesans\WebAuthn`

**Properties**

- `public readonly string $value`

**Methods**

- `public function __construct(string $value)`

## `Renesans\WebAuthn\CborDecoder`

**final class** · namespace `Renesans\WebAuthn`

**Methods**

- `public function __construct(int $maxDepth = 64, int $maxBytes = 1048576, bool $preserveTags = false)`
- `public function decode(string $data): mixed`
- `public function decodeAt(string $data, int $offset = 0): array`

## `Renesans\WebAuthn\CborEncoder`

**final class** · namespace `Renesans\WebAuthn`

**Methods**

- `public function encode(mixed $value): string`

## `Renesans\WebAuthn\CborException`

**class** · namespace `Renesans\WebAuthn`

- Наследует: `Renesans\WebAuthn\WebAuthnException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\WebAuthn\CborMap`

**final readonly class** · namespace `Renesans\WebAuthn`

**Properties**

- `public readonly array $entries`

**Methods**

- `public function __construct(array $entries)`

## `Renesans\WebAuthn\CborTaggedValue`

**final readonly class** · namespace `Renesans\WebAuthn`

**Properties**

- `public readonly int $tag`
- `public readonly mixed $value`

**Methods**

- `public function __construct(int $tag, mixed $value)`

## `Renesans\WebAuthn\ChallengeData`

**final readonly class** · namespace `Renesans\WebAuthn`

**Properties**

- `public readonly ?array $allowCredentials`
- `public readonly ?string $userId`
- `public readonly array $metadata`
- `public readonly int $createdAt`
- `public readonly int $expiresAt`
- `public readonly string $challenge`
- `public readonly string $rpId`
- `public readonly string $type`

**Methods**

- `public function __construct(string $type, ?string $userId, ?array $allowCredentials, string $rpId, int $createdAt, int $expiresAt, array $metadata = [], string $challenge = '')`

## `Renesans\WebAuthn\ChallengeException`

**class** · namespace `Renesans\WebAuthn`

- Наследует: `Renesans\WebAuthn\WebAuthnException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\WebAuthn\ChallengeStoreInterface`

**interface** · namespace `Renesans\WebAuthn`

**Methods**

- `public function cleanup(?int $now = null): int`
- `public function consume(string $challenge, ?int $now = null): ?Renesans\WebAuthn\ChallengeData`
- `public function store(string $challenge, Renesans\WebAuthn\ChallengeData $data, int $ttl): void`

## `Renesans\WebAuthn\CoseException`

**class** · namespace `Renesans\WebAuthn`

- Наследует: `Renesans\WebAuthn\WebAuthnException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\WebAuthn\CoseKey`

**final class** · namespace `Renesans\WebAuthn`

**Methods**

- `public function alg(): int`
- `public function crv(): ?int`
- `public static function fromArray(array $map): Renesans\WebAuthn\CoseKey`
- `public static function fromBase64Url(string $encoded): Renesans\WebAuthn\CoseKey`
- `public static function fromCbor(string $cbor): Renesans\WebAuthn\CoseKey`
- `public static function isSupportedAlgorithm(int $alg): bool`
- `public function kty(): int`
- `public static function opensslAlgorithm(int $alg): ?int`
- `public function publicKeyPem(): string`
- `public function toArray(): array`
- `public function toBase64Url(): string`
- `public function toCbor(): string`
- `public function verify(string $signature, string $data): bool`

## `Renesans\WebAuthn\Credential`

**readonly class** · namespace `Renesans\WebAuthn`

**Properties**

- `public readonly array $transports`
- `public readonly bool $backupEligible`
- `public readonly bool $backupState`
- `public readonly int $createdAt`
- `public readonly int $signCount`
- `public readonly int $updatedAt`
- `public readonly string $aaguid`
- `public readonly string $credentialId`
- `public readonly string $displayName`
- `public readonly string $publicKeyCose`
- `public readonly string $userId`
- `public readonly string $userName`

**Methods**

- `public function __construct(string $credentialId, string $userId, string $publicKeyCose, string $userName = '', string $displayName = '', int $signCount = 0, string $aaguid = '', array $transports = [], int $createdAt = 0, int $updatedAt = 0, bool $backupEligible = false, bool $backupState = false)`
- `public function updated(int $updatedAt): Renesans\WebAuthn\Credential`
- `public function withSignCount(int $signCount, int $updatedAt): Renesans\WebAuthn\Credential`

## `Renesans\WebAuthn\CredentialCloneDetectedException`

**class** · namespace `Renesans\WebAuthn`

- Наследует: `Renesans\WebAuthn\SignCountException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\WebAuthn\CredentialNotFoundException`

**class** · namespace `Renesans\WebAuthn`

- Наследует: `Renesans\WebAuthn\AuthenticationException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\WebAuthn\CredentialStoreInterface`

**interface** · namespace `Renesans\WebAuthn`

**Methods**

- `public function delete(string $credentialId): void`
- `public function findByCredentialId(string $credentialId): ?Renesans\WebAuthn\Credential`
- `public function findByUserId(string $userId): array`
- `public function save(Renesans\WebAuthn\Credential $credential): void`
- `public function updateSignCount(string $credentialId, int $signCount): void`

## `Renesans\WebAuthn\InMemoryChallengeStore`

**final class** · namespace `Renesans\WebAuthn`

- Реализует: `Renesans\WebAuthn\ChallengeStoreInterface`

**Methods**

- `public function __construct(?Closure $clock = null)`
- `public function cleanup(?int $now = null): int`
- `public function consume(string $challenge, ?int $now = null): ?Renesans\WebAuthn\ChallengeData`
- `public function count(): int`
- `public function store(string $challenge, Renesans\WebAuthn\ChallengeData $data, int $ttl): void`

## `Renesans\WebAuthn\InMemoryCredentialStore`

**final class** · namespace `Renesans\WebAuthn`

- Реализует: `Renesans\WebAuthn\AtomicCredentialStoreInterface`, `Renesans\WebAuthn\CredentialStoreInterface`

**Methods**

- `public function __construct(?Closure $clock = null)`
- `public function delete(string $credentialId): void`
- `public function findByCredentialId(string $credentialId): ?Renesans\WebAuthn\Credential`
- `public function findByUserId(string $userId): array`
- `public function save(Renesans\WebAuthn\Credential $credential): void`
- `public function saveIfAbsent(Renesans\WebAuthn\Credential $credential): bool`
- `public function updateSignCount(string $credentialId, int $signCount): void`

## `Renesans\WebAuthn\InvalidAuthenticatorDataException`

**class** · namespace `Renesans\WebAuthn`

- Наследует: `Renesans\WebAuthn\WebAuthnException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\WebAuthn\InvalidCborException`

**class** · namespace `Renesans\WebAuthn`

- Наследует: `Renesans\WebAuthn\CborException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\WebAuthn\InvalidClientDataException`

**class** · namespace `Renesans\WebAuthn`

- Наследует: `Renesans\WebAuthn\WebAuthnException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\WebAuthn\PasskeyManager`

**final class** · namespace `Renesans\WebAuthn`

- Наследует: `Renesans\WebAuthn\WebAuthnManager`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\WebAuthn\RedisChallengeStore`

**final class** · namespace `Renesans\WebAuthn`

- Реализует: `Renesans\WebAuthn\ChallengeStoreInterface`

**Methods**

- `public function __construct(Renesans\Redis\RedisClient $redis, string $prefix = 'renesans:webauthn:challenge:', ?Closure $clock = null)`
- `public function cleanup(?int $now = null): int`
- `public function consume(string $challenge, ?int $now = null): ?Renesans\WebAuthn\ChallengeData`
- `public function keyPrefix(): string`
- `public function store(string $challenge, Renesans\WebAuthn\ChallengeData $data, int $ttl): void`

## `Renesans\WebAuthn\RedisCredentialStore`

**final class** · namespace `Renesans\WebAuthn`

- Реализует: `Renesans\WebAuthn\AtomicCredentialStoreInterface`, `Renesans\WebAuthn\CredentialStoreInterface`

**Methods**

- `public function __construct(Renesans\Redis\RedisClient $redis, string $prefix = 'renesans:webauthn:credential:', ?Closure $clock = null)`
- `public function delete(string $credentialId): void`
- `public function findByCredentialId(string $credentialId): ?Renesans\WebAuthn\Credential`
- `public function findByUserId(string $userId): array`
- `public function keyPrefix(): string`
- `public function save(Renesans\WebAuthn\Credential $credential): void`
- `public function saveIfAbsent(Renesans\WebAuthn\Credential $credential): bool`
- `public function updateSignCount(string $credentialId, int $signCount): void`

## `Renesans\WebAuthn\RegisteredCredential`

**final readonly class** · namespace `Renesans\WebAuthn`

- Наследует: `Renesans\WebAuthn\Credential`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\WebAuthn\RegistrationException`

**class** · namespace `Renesans\WebAuthn`

- Наследует: `Renesans\WebAuthn\WebAuthnException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\WebAuthn\RegistrationOptions`

**final readonly class** · namespace `Renesans\WebAuthn`

**Properties**

- `public readonly array $publicKey`
- `public readonly string $challenge`

**Methods**

- `public function __construct(string $challenge, array $publicKey)`
- `public function toArray(): array`
- `public function toJson(): string`

## `Renesans\WebAuthn\RegistrationResponse`

**final readonly class** · namespace `Renesans\WebAuthn`

**Properties**

- `public readonly array $transports`
- `public readonly string $attestationObject`
- `public readonly string $clientDataJSON`

**Methods**

- `public function __construct(string $clientDataJSON, string $attestationObject, array $transports = [])`
- `public static function fromArray(array $data): Renesans\WebAuthn\RegistrationResponse`
- `public static function fromJson(string $json): Renesans\WebAuthn\RegistrationResponse`

## `Renesans\WebAuthn\SignCountException`

**class** · namespace `Renesans\WebAuthn`

- Наследует: `Renesans\WebAuthn\AuthenticationException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\WebAuthn\UnsupportedAttestationException`

**class** · namespace `Renesans\WebAuthn`

- Наследует: `Renesans\WebAuthn\RegistrationException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\WebAuthn\WebAuthnException`

**class** · namespace `Renesans\WebAuthn`

- Наследует: `RuntimeException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\WebAuthn\WebAuthnManager`

**class** · namespace `Renesans\WebAuthn`

**Methods**

- `public function __construct(Renesans\WebAuthn\WebAuthnOptions $options, Renesans\WebAuthn\CredentialStoreInterface $credentialStore, Renesans\WebAuthn\ChallengeStoreInterface $challengeStore, ?Closure $x5cValidator = null)`
- `public function beginAuthentication(?string $userId = null, ?array $allowCredentialIds = null): Renesans\WebAuthn\AuthenticationOptions`
- `public function beginRegistration(Renesans\WebAuthn\WebAuthnUser|string $userId, string $userName = '', string $displayName = '', ?array $excludeCredentialIds = []): Renesans\WebAuthn\RegistrationOptions`
- `public function finishAuthentication(Renesans\WebAuthn\AuthenticationResponse $response): Renesans\WebAuthn\AuthenticatedCredential`
- `public function finishAuthenticationFromJson(array|string $json): Renesans\WebAuthn\AuthenticatedCredential`
- `public function finishRegistration(Renesans\WebAuthn\RegistrationResponse $response): Renesans\WebAuthn\RegisteredCredential`
- `public function finishRegistrationFromJson(array|string $json): Renesans\WebAuthn\RegisteredCredential`
- `public function options(): Renesans\WebAuthn\WebAuthnOptions`

## `Renesans\WebAuthn\WebAuthnOptions`

**final readonly class** · namespace `Renesans\WebAuthn`

**Properties**

- `public readonly ?Closure $clock`
- `public readonly array $allowedOrigins`
- `public readonly bool $allowUnverifiedX5c`
- `public readonly int $challengeBytes`
- `public readonly int $timeout`
- `public readonly string $attestation`
- `public readonly string $residentKey`
- `public readonly string $rpId`
- `public readonly string $rpName`
- `public readonly string $userVerification`

**Methods**

- `public function __construct(string $rpId, string $rpName, ?array $allowedOrigins = null, int $timeout = 60000, int $challengeBytes = 32, string $attestation = 'none', string $userVerification = 'preferred', string $residentKey = 'preferred', ?Closure $clock = null, bool $allowUnverifiedX5c = false)`

## `Renesans\WebAuthn\WebAuthnUser`

**final readonly class** · namespace `Renesans\WebAuthn`

**Properties**

- `public readonly string $displayName`
- `public readonly string $userId`
- `public readonly string $userName`

**Methods**

- `public function __construct(string $userId, string $userName, string $displayName)`

