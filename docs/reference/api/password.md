# Пакет `renesans/password`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\Password`. Публичных типов: 9.

## `Renesans\Password\InvalidPasswordHashException`

**final class** · namespace `Renesans\Password`

- Наследует: `Renesans\Password\PasswordException`
- Реализует: `Stringable`, `Throwable`

**Methods**

- `public function __construct(string $message = 'Password hash is invalid or uses an unsupported algorithm.')`

## `Renesans\Password\PasswordAlgorithm`

**final enum** · namespace `Renesans\Password`

- Реализует: `BackedEnum`, `UnitEnum`

**Properties**

- `public readonly string $name`
- `public readonly string $value`

**Methods**

- `public function assertAvailable(): void`
- `public static function cases(): array`
- `public static function default(): Renesans\Password\PasswordAlgorithm`
- `public static function from(string|int $value): static`
- `public function hashPrefix(): string`
- `public function isAvailable(): bool`
- `public function passwordAlgo(): string`
- `public static function tryFrom(string|int $value): ?static`

## `Renesans\Password\PasswordException`

**class** · namespace `Renesans\Password`

- Наследует: `RuntimeException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Password\PasswordHashInfo`

**final readonly class** · namespace `Renesans\Password`

**Properties**

- `public readonly Renesans\Password\PasswordAlgorithm $algorithm`
- `public readonly array $options`
- `public readonly string $prefix`

**Methods**

- `public function __construct(Renesans\Password\PasswordAlgorithm $algorithm, string $prefix, array $options = [])`
- `public function bcryptCost(): ?int`
- `public function memoryCost(): ?int`
- `public function threads(): ?int`
- `public function timeCost(): ?int`
- `public static function tryFromHash(string $hash): ?Renesans\Password\PasswordHashInfo`

## `Renesans\Password\PasswordHasher`

**final class** · namespace `Renesans\Password`

**Methods**

- `public function __construct(?Renesans\Password\PasswordHasherOptions $options = null)`
- `public function algo(string $hash): ?Renesans\Password\PasswordAlgorithm`
- `public function dummyHash(): string`
- `public function hash(string $password): string`
- `public function info(string $hash): ?Renesans\Password\PasswordHashInfo`
- `public function infoOrFail(string $hash): Renesans\Password\PasswordHashInfo`
- `public function needsRehash(string $hash): bool`
- `public function needsRehashWithInfo(string $hash, Renesans\Password\PasswordHashInfo $info): bool`
- `public function options(): Renesans\Password\PasswordHasherOptions`
- `public function precomputeDummyHash(): string`
- `public function verify(string $password, string $hash): bool`
- `public function verifyAndRehash(string $password, string $hash): ?string`
- `public function verifyDummy(string $password): bool`
- `public function verifyWithInfo(string $password, string $hash, Renesans\Password\PasswordHashInfo $info): bool`

## `Renesans\Password\PasswordHasherOptions`

**final readonly class** · namespace `Renesans\Password`

**Cases / Constants**

- `public const int MAX_BCRYPT_COST = 31`
- `public const int MAX_HASH_LENGTH = 1024`
- `public const int MIN_BCRYPT_COST = 4`
- `public const int MIN_HASH_LENGTH = 16`
- `public const int MIN_MEMORY_COST = 8`
- `public const int MIN_THREADS = 1`
- `public const int MIN_TIME_COST = 1`

**Properties**

- `public readonly ?int $hashLength`
- `public readonly Renesans\Password\PasswordAlgorithm $algorithm`
- `public readonly int $bcryptCost`
- `public readonly int $memoryCost`
- `public readonly int $threads`
- `public readonly int $timeCost`

**Methods**

- `public function __construct(Renesans\Password\PasswordAlgorithm $algorithm = Renesans\Password\PasswordAlgorithm::Argon2id, int $memoryCost = 65536, int $timeCost = 4, int $threads = 2, ?int $hashLength = null, int $bcryptCost = 12)`
- `public function toPhpOptions(): array`
- `public function withAlgorithm(Renesans\Password\PasswordAlgorithm $algorithm): Renesans\Password\PasswordHasherOptions`

## `Renesans\Password\PasswordPolicy`

**final readonly class** · namespace `Renesans\Password`

**Cases / Constants**

- `public const int BCRYPT_MAX_BYTES = 72`

**Properties**

- `public readonly ?int $maxBytes`
- `public readonly ?int $maxLength`
- `public readonly bool $forbidWhitespace`
- `public readonly bool $requireDigit`
- `public readonly bool $requireLowercase`
- `public readonly bool $requireSymbol`
- `public readonly bool $requireUppercase`
- `public readonly int $minLength`

**Methods**

- `public function __construct(int $minLength = 8, ?int $maxLength = 128, ?int $maxBytes = null, bool $requireUppercase = true, bool $requireLowercase = true, bool $requireDigit = true, bool $requireSymbol = false, bool $forbidWhitespace = false)`
- `public function assertValid(string $password): void`
- `public static function bcryptCompatible(): Renesans\Password\PasswordPolicy`
- `public static function defaults(): Renesans\Password\PasswordPolicy`
- `public static function forHasher(Renesans\Password\PasswordHasher $hasher): Renesans\Password\PasswordPolicy`
- `public static function fromHasherOptions(Renesans\Password\PasswordHasherOptions $options): Renesans\Password\PasswordPolicy`
- `public function validate(string $password): Renesans\Password\PasswordPolicyResult`

## `Renesans\Password\PasswordPolicyException`

**final class** · namespace `Renesans\Password`

- Наследует: `Renesans\Password\PasswordException`
- Реализует: `Stringable`, `Throwable`

**Methods**

- `public function __construct(Renesans\Password\PasswordPolicyResult $result, ?string $message = null, ?Throwable $previous = null)`
- `public function getErrors(): array`
- `public function getResult(): Renesans\Password\PasswordPolicyResult`

## `Renesans\Password\PasswordPolicyResult`

**final readonly class** · namespace `Renesans\Password`

**Methods**

- `public function __construct(array $errors = [])`
- `public function count(): int`
- `public function firstError(): ?string`
- `public function getErrors(): array`
- `public function isValid(): bool`

