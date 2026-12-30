# Пакет `renesans/jwt`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\Jwt`, `Renesans\Jwt\Exception`, `Renesans\Jwt\Key`. Публичных типов: 27.

## `Renesans\Jwt\Algorithm`

**final enum** · namespace `Renesans\Jwt`

- Реализует: `BackedEnum`, `UnitEnum`

**Properties**

- `public readonly string $name`
- `public readonly string $value`

**Methods**

- `public static function cases(): array`
- `public function curve(): ?string`
- `public function ecdsaPartLength(): ?int`
- `public function ecdsaSignatureLength(): ?int`
- `public static function from(string|int $value): static`
- `public function hashAlgorithm(): string`
- `public function isAsymmetric(): bool`
- `public function isEcdsa(): bool`
- `public function isEdDsa(): bool`
- `public function isHmac(): bool`
- `public function isRsa(): bool`
- `public function keyType(): string`
- `public function opensslAlgorithm(): ?int`
- `public function opensslCurve(): ?string`
- `public static function tryFrom(string|int $value): ?static`

## `Renesans\Jwt\Base64Url`

**final class** · namespace `Renesans\Jwt`

**Methods**

- `public static function decode(string $data): string`
- `public static function encode(string $data): string`

## `Renesans\Jwt\Exception\ExpiredTokenException`

**class** · namespace `Renesans\Jwt\Exception`

- Наследует: `Renesans\Jwt\Exception\JwtException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Jwt\Exception\InvalidClaimException`

**class** · namespace `Renesans\Jwt\Exception`

- Наследует: `Renesans\Jwt\Exception\JwtException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Jwt\Exception\InvalidTokenException`

**class** · namespace `Renesans\Jwt\Exception`

- Наследует: `Renesans\Jwt\Exception\JwtException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Jwt\Exception\JwtException`

**class** · namespace `Renesans\Jwt\Exception`

- Наследует: `RuntimeException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Jwt\Exception\KeyNotFoundException`

**class** · namespace `Renesans\Jwt\Exception`

- Наследует: `Renesans\Jwt\Exception\JwtException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Jwt\Exception\RevokedTokenException`

**class** · namespace `Renesans\Jwt\Exception`

- Наследует: `Renesans\Jwt\Exception\JwtException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Jwt\Exception\SignatureException`

**class** · namespace `Renesans\Jwt\Exception`

- Наследует: `Renesans\Jwt\Exception\JwtException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Jwt\Exception\UnsupportedAlgorithmException`

**class** · namespace `Renesans\Jwt\Exception`

- Наследует: `Renesans\Jwt\Exception\JwtException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Jwt\InMemoryJwtRevocation`

**final class** · namespace `Renesans\Jwt`

- Реализует: `Renesans\Jwt\JwtRevocationInterface`

**Methods**

- `public function __construct(?Closure $clock = null, int $defaultTtl = 3600)`
- `public function count(): int`
- `public function isRevoked(Renesans\Jwt\Jwt $jwt): bool`
- `public function purge(): void`
- `public function revoke(Renesans\Jwt\Jwt $jwt, ?int $ttl = null): void`

## `Renesans\Jwt\Jwt`

**final readonly class** · namespace `Renesans\Jwt`

**Methods**

- `public function __construct(array $header, array $claims, string $signature, ?string $raw = null)`
- `public function getAlgorithm(): ?Renesans\Jwt\Algorithm`
- `public function getAudience(): array`
- `public function getClaim(string $name, mixed $default = null): mixed`
- `public function getClaims(): array`
- `public function getExpiration(): ?int`
- `public function getHeader(): array`
- `public function getId(): ?string`
- `public function getIssuedAt(): ?int`
- `public function getIssuer(): ?string`
- `public function getKeyId(): ?string`
- `public function getNotBefore(): ?int`
- `public function getPayload(): array`
- `public function getSignature(): string`
- `public function getSubject(): ?string`
- `public function getToken(): ?string`
- `public function hasClaim(string $name): bool`
- `public function raw(): ?string`

## `Renesans\Jwt\JwtManager`

**final class** · namespace `Renesans\Jwt`

**Methods**

- `public function __construct(Renesans\Jwt\Key\KeyInterface|Renesans\Jwt\Key\KeyResolverInterface $keys, Renesans\Jwt\JwtOptions $options = new \Renesans\Jwt\JwtOptions(...), ?Renesans\Jwt\JwtRevocationInterface $revocation = null)`
- `public function decodeUnverified(string $token): Renesans\Jwt\Jwt` — Parses a token without verifying its signature or claims. _(deprecated)_
- `public function encode(array $claims, ?string $kid = null, ?string $algorithm = null, ?string $typ = null): string`
- `public function issue(array $claims, ?string $kid = null, ?string $algorithm = null, ?string $typ = null): string`
- `public function revoke(Renesans\Jwt\Jwt $jwt, ?int $ttl = null): void`
- `public function validate(string $token, ?Renesans\Jwt\JwtValidationOptions $options = null): Renesans\Jwt\Jwt`

## `Renesans\Jwt\JwtOptions`

**final readonly class** · namespace `Renesans\Jwt`

**Properties**

- `public readonly ?Renesans\Jwt\Algorithm $algorithm`
- `public readonly ?string $typ`
- `public readonly array $requiredClaims`
- `public readonly array|string|null $audience`
- `public readonly array|string|null $issuer`
- `public readonly bool $requireExpiration`
- `public readonly int $leeway`
- `public readonly int $maxTokenLength`

**Methods**

- `public function __construct(int $leeway = 0, array|string|null $issuer = null, array|string|null $audience = null, array $requiredClaims = [], ?Renesans\Jwt\Algorithm $algorithm = null, ?string $typ = 'JWT', ?Closure $clock = null, bool $requireExpiration = true, int $maxTokenLength = 262144)`
- `public function now(): int`
- `public static function withClock(callable $clock, int $leeway = 0, array|string|null $issuer = null, array|string|null $audience = null, bool $requireExpiration = true): Renesans\Jwt\JwtOptions`

## `Renesans\Jwt\JwtRevocationInterface`

**interface** · namespace `Renesans\Jwt`

**Methods**

- `public function isRevoked(Renesans\Jwt\Jwt $jwt): bool`
- `public function revoke(Renesans\Jwt\Jwt $jwt, ?int $ttl = null): void`

## `Renesans\Jwt\JwtValidationOptions`

**final readonly class** · namespace `Renesans\Jwt`

**Properties**

- `public readonly ?array $requiredClaims`
- `public readonly ?bool $requireExpiration`
- `public readonly ?bool $validateIat`
- `public readonly ?int $leeway`
- `public readonly array|string|null $audience`
- `public readonly array|string|null $issuer`

**Methods**

- `public function __construct(?int $leeway = null, array|string|null $issuer = null, array|string|null $audience = null, ?array $requiredClaims = null, ?bool $validateIat = null, ?bool $requireExpiration = null)`

## `Renesans\Jwt\Key\Asn1`

**final class** · namespace `Renesans\Jwt\Key`

**Methods**

- `public static function assertDecoded(string $der, string $label = 'JWK'): void`
- `public static function bitString(string $value): string`
- `public static function children(string $der): array`
- `public static function context(int $tag, string $content, bool $constructed = true): string`
- `public static function encode(int $tag, string $value): string`
- `public static function encodeLength(int $length): string`
- `public static function integer(string $unsignedBigEndian): string`
- `public static function integerValue(int $value): string`
- `public static function nullValue(): string`
- `public static function octetString(string $value): string`
- `public static function oid(string $oid): string`
- `public static function pem(string $label, string $der): string`
- `public static function pemToDer(string $pem): string`
- `public static function readTlv(string $der, int &$offset): array`
- `public static function sequence(string $content): string`

## `Renesans\Jwt\Key\DerSignature`

**final class** · namespace `Renesans\Jwt\Key`

**Methods**

- `public static function derToRaw(string $der, int $partLength): string`
- `public static function rawToDer(string $raw, int $partLength): string`

## `Renesans\Jwt\Key\EcKey`

**final class** · namespace `Renesans\Jwt\Key`

- Реализует: `Renesans\Jwt\Key\KeyInterface`

**Methods**

- `public function __construct(OpenSSLAsymmetricKey|string $key, ?string $kid = null, ?Renesans\Jwt\Algorithm $algorithm = null, ?string $curve = null)`
- `public function algorithm(): ?Renesans\Jwt\Algorithm`
- `public function curve(): string`
- `public static function fromPem(OpenSSLAsymmetricKey|string $key, ?string $kid = null, ?Renesans\Jwt\Algorithm $algorithm = null, ?string $curve = null): Renesans\Jwt\Key\EcKey`
- `public function keyType(): string`
- `public function kid(): ?string`
- `public function privateKey(): ?OpenSSLAsymmetricKey`
- `public function publicKey(): OpenSSLAsymmetricKey`
- `public function supportsAlgorithm(Renesans\Jwt\Algorithm $algorithm): bool`

## `Renesans\Jwt\Key\EdDsaKey`

**final class** · namespace `Renesans\Jwt\Key`

- Реализует: `Renesans\Jwt\Key\KeyInterface`

**Methods**

- `public function __construct(OpenSSLAsymmetricKey|string $key, ?string $kid = null, ?Renesans\Jwt\Algorithm $algorithm = null)`
- `public function algorithm(): ?Renesans\Jwt\Algorithm`
- `public static function fromKeyPair(string $secretKey, ?string $kid = null, ?Renesans\Jwt\Algorithm $algorithm = null): Renesans\Jwt\Key\EdDsaKey`
- `public static function fromPem(OpenSSLAsymmetricKey|string $key, ?string $kid = null, ?Renesans\Jwt\Algorithm $algorithm = null): Renesans\Jwt\Key\EdDsaKey`
- `public static function fromPublic(string $publicKey, ?string $kid = null, ?Renesans\Jwt\Algorithm $algorithm = null): Renesans\Jwt\Key\EdDsaKey`
- `public static function fromSeed(string $seed, ?string $kid = null, ?Renesans\Jwt\Algorithm $algorithm = null): Renesans\Jwt\Key\EdDsaKey`
- `public function keyType(): string`
- `public function kid(): ?string`
- `public function publicKey(): string`
- `public function secretKey(): ?string`
- `public function supportsAlgorithm(Renesans\Jwt\Algorithm $algorithm): bool`

## `Renesans\Jwt\Key\HmacKey`

**final class** · namespace `Renesans\Jwt\Key`

- Реализует: `Renesans\Jwt\Key\KeyInterface`

**Cases / Constants**

- `public const MIN_HS256_SECRET_BYTES = 32`
- `public const MIN_HS384_SECRET_BYTES = 48`
- `public const MIN_HS512_SECRET_BYTES = 64`

**Methods**

- `public function __construct(string $secret, ?string $kid = null, ?Renesans\Jwt\Algorithm $algorithm = null)`
- `public function algorithm(): ?Renesans\Jwt\Algorithm`
- `public function keyType(): string`
- `public function kid(): ?string`
- `public function secret(): string`
- `public function supportsAlgorithm(Renesans\Jwt\Algorithm $algorithm): bool`

## `Renesans\Jwt\Key\JwkSet`

**final class** · namespace `Renesans\Jwt\Key`

**Methods**

- `public function __construct(iterable $keys = [])`
- `public static function fromArray(array $jwks): Renesans\Jwt\Key\JwkSet`
- `public static function fromJson(string $json): Renesans\Jwt\Key\JwkSet`
- `public static function fromJwks(array|string $jwks): Renesans\Jwt\Key\JwkSet`
- `public function keys(): array`
- `public function toKeySet(): Renesans\Jwt\Key\KeySet`

## `Renesans\Jwt\Key\KeyInterface`

**interface** · namespace `Renesans\Jwt\Key`

**Methods**

- `public function algorithm(): ?Renesans\Jwt\Algorithm`
- `public function keyType(): string`
- `public function kid(): ?string`
- `public function supportsAlgorithm(Renesans\Jwt\Algorithm $algorithm): bool`

## `Renesans\Jwt\Key\KeyPem`

**final class** · namespace `Renesans\Jwt\Key`

**Methods**

- `public static function assertType(OpenSSLAsymmetricKey $key, int $type, string $label): void`
- `public static function details(OpenSSLAsymmetricKey $key): array`
- `public static function exportPrivate(OpenSSLAsymmetricKey $key): ?string`
- `public static function isPrivate(OpenSSLAsymmetricKey $key): bool`
- `public static function loadPrivate(OpenSSLAsymmetricKey|string $key): OpenSSLAsymmetricKey`
- `public static function loadPublic(OpenSSLAsymmetricKey|string $key): OpenSSLAsymmetricKey`
- `public static function publicFromPrivate(OpenSSLAsymmetricKey $private): OpenSSLAsymmetricKey`

## `Renesans\Jwt\Key\KeyResolverInterface`

**interface** · namespace `Renesans\Jwt\Key`

**Methods**

- `public function resolve(?string $kid, string $alg): Renesans\Jwt\Key\KeyInterface`

## `Renesans\Jwt\Key\KeySet`

**final class** · namespace `Renesans\Jwt\Key`

- Реализует: `Renesans\Jwt\Key\KeyResolverInterface`

**Methods**

- `public function __construct(iterable $keys = [])`
- `public function add(Renesans\Jwt\Key\KeyInterface $key): Renesans\Jwt\Key\KeySet`
- `public function count(): int`
- `public static function fromJwks(array|string $jwks): Renesans\Jwt\Key\KeySet`
- `public static function fromKeys(iterable $keys): Renesans\Jwt\Key\KeySet`
- `public function keys(): array`
- `public function resolve(?string $kid, string $alg): Renesans\Jwt\Key\KeyInterface`

## `Renesans\Jwt\Key\RsaKey`

**final class** · namespace `Renesans\Jwt\Key`

- Реализует: `Renesans\Jwt\Key\KeyInterface`

**Methods**

- `public function __construct(OpenSSLAsymmetricKey|string $key, ?string $kid = null, ?Renesans\Jwt\Algorithm $algorithm = null)`
- `public function algorithm(): ?Renesans\Jwt\Algorithm`
- `public static function fromPem(OpenSSLAsymmetricKey|string $key, ?string $kid = null, ?Renesans\Jwt\Algorithm $algorithm = null): Renesans\Jwt\Key\RsaKey`
- `public function keyType(): string`
- `public function kid(): ?string`
- `public function privateKey(): ?OpenSSLAsymmetricKey`
- `public function publicKey(): OpenSSLAsymmetricKey`
- `public function supportsAlgorithm(Renesans\Jwt\Algorithm $algorithm): bool`

