# Пакет `renesans/encryption`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\Encryption`. Публичных типов: 18.

## `Renesans\Encryption\Algorithm`

**final enum** · namespace `Renesans\Encryption`

- Реализует: `BackedEnum`, `UnitEnum`

**Properties**

- `public readonly string $name`
- `public readonly string $value`

**Methods**

- `public static function cases(): array`
- `public static function from(string|int $value): static`
- `public function keyLength(): int`
- `public function nonceLength(): int`
- `public function tagLength(): int`
- `public static function tryFrom(string|int $value): ?static`

## `Renesans\Encryption\ArraySecrets`

**final readonly class** · namespace `Renesans\Encryption`

- Реализует: `Renesans\Encryption\SecretsInterface`

**Methods**

- `public function __construct(array $values = [])`
- `public function get(string $name, ?string $default = null): ?string`
- `public function has(string $name): bool`

## `Renesans\Encryption\CachedSecrets`

**final class** · namespace `Renesans\Encryption`

- Реализует: `Renesans\Encryption\SecretsInterface`

**Methods**

- `public function __construct(Renesans\Encryption\SecretsInterface $inner)`
- `public function clear(): void`
- `public function get(string $name, ?string $default = null): ?string`
- `public function has(string $name): bool`

## `Renesans\Encryption\CompositeSecrets`

**final readonly class** · namespace `Renesans\Encryption`

- Реализует: `Renesans\Encryption\SecretsInterface`

**Methods**

- `public function __construct(Renesans\Encryption\SecretsInterface ...$providers)`
- `public function get(string $name, ?string $default = null): ?string`
- `public function has(string $name): bool`

## `Renesans\Encryption\DecryptionException`

**class** · namespace `Renesans\Encryption`

- Наследует: `Renesans\Encryption\EncryptionException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Encryption\EncryptedPayload`

**final readonly class** · namespace `Renesans\Encryption`

- Реализует: `Stringable`

**Cases / Constants**

- `public const VERSION = '1'`
- `public const int MAX_ENCODED_LENGTH = 22369626`

**Properties**

- `public readonly string $ciphertext`
- `public readonly string $kid`
- `public readonly string $nonce`
- `public readonly string $tag`
- `public readonly string $version`

**Methods**

- `public function __construct(string $kid, string $nonce, string $ciphertext, string $tag, string $version = self::VERSION)`
- `public function __toString(): string`
- `public static function fromArray(array $data): Renesans\Encryption\EncryptedPayload`
- `public static function fromString(string $payload): Renesans\Encryption\EncryptedPayload`
- `public function toArray(): array`
- `public function toString(): string`

## `Renesans\Encryption\Encrypter`

**final class** · namespace `Renesans\Encryption`

**Methods**

- `public function __construct(Renesans\Encryption\Key $key, string $kid = 'default')`
- `public function decrypt(string $payload, string $aad = ''): string`
- `public function decryptPayload(Renesans\Encryption\EncryptedPayload $payload, string $aad = ''): string`
- `public function encrypt(string $plaintext, string $aad = ''): string`
- `public function encryptPayload(string $plaintext, string $aad = ''): Renesans\Encryption\EncryptedPayload`
- `public static function fromSecret(string $secret, string $kid = 'default', string $salt = '', Renesans\Encryption\KeyDerivation $derivation = Renesans\Encryption\KeyDerivation::V2): Renesans\Encryption\Encrypter`
- `public function kid(): string`

## `Renesans\Encryption\EncryptionException`

**class** · namespace `Renesans\Encryption`

- Наследует: `RuntimeException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Encryption\EnvSecrets`

**final readonly class** · namespace `Renesans\Encryption`

- Реализует: `Renesans\Encryption\SecretsInterface`

**Methods**

- `public function __construct(string $prefix = '')`
- `public function get(string $name, ?string $default = null): ?string`
- `public function has(string $name): bool`

## `Renesans\Encryption\InvalidKeyException`

**class** · namespace `Renesans\Encryption`

- Наследует: `Renesans\Encryption\EncryptionException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Encryption\JsonFileSecrets`

**final class** · namespace `Renesans\Encryption`

- Реализует: `Renesans\Encryption\SecretsInterface`

**Cases / Constants**

- `public const ENCRYPTED_PREFIX = 'enc:'`

**Methods**

- `public function __construct(string $path, ?Renesans\Encryption\Encrypter $encrypter = null, string $encryptedPrefix = self::ENCRYPTED_PREFIX)`
- `public function get(string $name, ?string $default = null): ?string`
- `public function has(string $name): bool`
- `public function reload(): void`

## `Renesans\Encryption\Key`

**final readonly class** · namespace `Renesans\Encryption`

**Methods**

- `public function __construct(string $bytes)`
- `public function bytes(): string`
- `public static function derive(string $secret, string $salt = '', Renesans\Encryption\KeyDerivation $derivation = Renesans\Encryption\KeyDerivation::V2): Renesans\Encryption\Key`
- `public static function deriveLegacy(string $secret, string $salt = ''): Renesans\Encryption\Key`
- `public static function fromBase64(string $encoded): Renesans\Encryption\Key`
- `public static function fromBytes(string $bytes): Renesans\Encryption\Key`
- `public static function fromHex(string $hex): Renesans\Encryption\Key`

## `Renesans\Encryption\KeyDerivation`

**final enum** · namespace `Renesans\Encryption`

- Реализует: `BackedEnum`, `UnitEnum`

**Properties**

- `public readonly string $name`
- `public readonly string $value`

**Methods**

- `public static function cases(): array`
- `public static function from(string|int $value): static`
- `public static function tryFrom(string|int $value): ?static`

## `Renesans\Encryption\KeyNotFoundException`

**class** · namespace `Renesans\Encryption`

- Наследует: `Renesans\Encryption\EncryptionException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Encryption\KeyRing`

**final class** · namespace `Renesans\Encryption`

**Methods**

- `public function __construct(array $keys, string $currentKid)`
- `public function add(string $kid, Renesans\Encryption\Key $key): void`
- `public function currentKid(): string`
- `public function decrypt(string $payload, string $aad = ''): string`
- `public function decryptPayload(Renesans\Encryption\EncryptedPayload $payload, string $aad = ''): string`
- `public function encrypt(string $plaintext, string $aad = ''): string`
- `public function encryptPayload(string $plaintext, string $aad = ''): Renesans\Encryption\EncryptedPayload`
- `public function encryptWithKeyId(string $kid, string $plaintext, string $aad = ''): string`
- `public static function fromLegacySecrets(array $secrets, string $currentKid, string $salt = ''): Renesans\Encryption\KeyRing`
- `public static function fromSecrets(array $secrets, string $currentKid, string $salt = '', Renesans\Encryption\KeyDerivation $derivation = Renesans\Encryption\KeyDerivation::V2): Renesans\Encryption\KeyRing`
- `public function has(string $kid): bool`
- `public function key(string $kid): Renesans\Encryption\Key`
- `public function kids(): array`
- `public function reencrypt(string $payload, string $aad = ''): string`
- `public function reencryptPayload(Renesans\Encryption\EncryptedPayload $payload, string $aad = ''): Renesans\Encryption\EncryptedPayload`
- `public function remove(string $kid): void`
- `public function rotate(string $newKid, Renesans\Encryption\Key $newKey): void`
- `public function setCurrent(string $kid): void`

## `Renesans\Encryption\KeyRingMigrator`

**final class** · namespace `Renesans\Encryption`

**Methods**

- `public function __construct(Renesans\Encryption\KeyRing $current, Renesans\Encryption\KeyRing $legacy)`
- `public function current(): Renesans\Encryption\KeyRing`
- `public function decrypt(string $payload, string $aad = ''): string`
- `public function decryptPayload(Renesans\Encryption\EncryptedPayload $payload, string $aad = ''): string`
- `public static function fromSecrets(array $secrets, string $currentKid, string $salt = ''): Renesans\Encryption\KeyRingMigrator`
- `public function legacy(): Renesans\Encryption\KeyRing`
- `public function reencrypt(string $payload, string $aad = ''): string`
- `public function reencryptPayload(Renesans\Encryption\EncryptedPayload $payload, string $aad = ''): Renesans\Encryption\EncryptedPayload`

## `Renesans\Encryption\SecretsException`

**class** · namespace `Renesans\Encryption`

- Наследует: `Renesans\Encryption\EncryptionException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Encryption\SecretsInterface`

**interface** · namespace `Renesans\Encryption`

**Methods**

- `public function get(string $name, ?string $default = null): ?string`
- `public function has(string $name): bool`

