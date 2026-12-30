# Пакет `renesans/two-factor`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\TwoFactor`. Публичных типов: 40.

## `Renesans\TwoFactor\Base32`

**final class** · namespace `Renesans\TwoFactor`

**Methods**

- `public static function decode(string $encoded): string`
- `public static function encode(string $bytes): string`

## `Renesans\TwoFactor\ChallengeExpiredException`

**final class** · namespace `Renesans\TwoFactor`

- Наследует: `Renesans\TwoFactor\TwoFactorException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\TwoFactor\EnrollmentResult`

**final readonly class** · namespace `Renesans\TwoFactor`

**Properties**

- `public readonly array $hashedRecoveryCodes`
- `public readonly array $recoveryCodes`
- `public readonly string $secret`
- `public readonly string $uri`

**Methods**

- `public function __construct(string $secret, string $uri, array $recoveryCodes, array $hashedRecoveryCodes)`
- `public function secretBase32(): string`

## `Renesans\TwoFactor\Hotp`

**final class** · namespace `Renesans\TwoFactor`

**Methods**

- `public function __construct(Renesans\TwoFactor\TotpAlgorithm $algorithm = Renesans\TwoFactor\TotpAlgorithm::Sha1, int $digits = 6)`
- `public function algorithm(): Renesans\TwoFactor\TotpAlgorithm`
- `public function code(string $secretBytes, int $counter, ?int $digits = null): string`
- `public function digits(): int`
- `public function resync(string $secretBytes, string $code, int $lastCounter, int $lookahead = 10, ?int &$matchedCounter = null): ?int`
- `public function verify(string $secretBytes, string $code, int $counter, int $window = 0, ?int &$matchedCounter = null): bool`

## `Renesans\TwoFactor\InMemoryRecoveryCodeStore`

**final class** · namespace `Renesans\TwoFactor`

- Реализует: `Renesans\TwoFactor\RecoveryCodeStoreInterface`

**Methods**

- `public function __construct(Renesans\TwoFactor\RecoveryCodeManager $manager)`
- `public function clear(string $userId): void`
- `public function consume(string $userId, string $code): bool`
- `public function count(string $userId): int`
- `public function get(string $userId): array`
- `public function has(string $userId): bool`
- `public function regenerate(string $userId, ?int $count = null): Renesans\TwoFactor\RecoveryCodesResult`
- `public function store(string $userId, array $hashedCodes): void`

## `Renesans\TwoFactor\InMemoryThrottleStore`

**final class** · namespace `Renesans\TwoFactor`

- Реализует: `Renesans\TwoFactor\ThrottleStoreInterface`

**Methods**

- `public function clear(string $key): void`
- `public function hit(string $key, int $decaySeconds, int $now): int`

## `Renesans\TwoFactor\InMemoryTimeStepStore`

**final class** · namespace `Renesans\TwoFactor`

- Реализует: `Renesans\TwoFactor\TimeStepStoreInterface`

**Methods**

- `public function __construct(?Closure $clock = null)`
- `public function cleanup(int $now): int`
- `public function clear(): void`
- `public function lastUsed(string $key): ?int`
- `public function reserve(string $key, int $step, int $expiresAt): bool`

## `Renesans\TwoFactor\InMemoryTwoFactorStore`

**final class** · namespace `Renesans\TwoFactor`

- Реализует: `Renesans\TwoFactor\Internal\VerificationStoreInterface`, `Renesans\TwoFactor\TwoFactorStoreInterface`

**Methods**

- `public function clearPendingRecoveryCodes(string $userId): void`
- `public function clearPendingSecret(string $userId): void`
- `public function delete(string $userId): void`
- `public function disable(string $userId): void`
- `public function enable(string $userId): void`
- `public function getEnabledSecret(string $userId): ?string`
- `public function getPendingRecoveryCodes(string $userId): array`
- `public function getPendingSecret(string $userId): ?string`
- `public function getSecret(string $userId): ?string`
- `public function isEnabled(string $userId): bool`
- `public function storePendingRecoveryCodes(string $userId, array $hashedCodes): void`
- `public function storePendingSecret(string $userId, string $secretBytes): void`
- `public function storeSecret(string $userId, string $secretBytes): void`

## `Renesans\TwoFactor\InsecureTimeStepStoreException`

**final class** · namespace `Renesans\TwoFactor`

- Наследует: `Renesans\TwoFactor\TwoFactorException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\TwoFactor\InvalidCodeException`

**final class** · namespace `Renesans\TwoFactor`

- Наследует: `Renesans\TwoFactor\TwoFactorException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\TwoFactor\RecoveryCodeException`

**final class** · namespace `Renesans\TwoFactor`

- Наследует: `Renesans\TwoFactor\TwoFactorException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\TwoFactor\RecoveryCodeManager`

**final class** · namespace `Renesans\TwoFactor`

**Methods**

- `public function __construct(Renesans\Password\PasswordHasher $hasher, Renesans\TwoFactor\RecoveryCodeOptions $options = new \Renesans\TwoFactor\RecoveryCodeOptions(...), ?string $pepper = null)`
- `public function generate(?int $count = null): Renesans\TwoFactor\RecoveryCodesResult`
- `public function normalize(string $code): string`
- `public function options(): Renesans\TwoFactor\RecoveryCodeOptions`
- `public function verify(string $code, array $hashedCodes): ?int`
- `public function verifyAndConsume(string $code, array $hashedCodes, ?int &$index = null): ?array`

## `Renesans\TwoFactor\RecoveryCodeOptions`

**final readonly class** · namespace `Renesans\TwoFactor`

**Cases / Constants**

- `public const string ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'`

**Properties**

- `public readonly ?string $pepper`
- `public readonly int $count`
- `public readonly int $length`
- `public readonly int $segments`

**Methods**

- `public function __construct(int $count = 10, int $length = 10, int $segments = 2, ?string $pepper = null)`
- `public function withCount(int $count): Renesans\TwoFactor\RecoveryCodeOptions`
- `public function withLength(int $length): Renesans\TwoFactor\RecoveryCodeOptions`

## `Renesans\TwoFactor\RecoveryCodeStoreInterface`

**interface** · namespace `Renesans\TwoFactor`

**Methods**

- `public function clear(string $userId): void`
- `public function consume(string $userId, string $code): bool`
- `public function count(string $userId): int`
- `public function get(string $userId): array`
- `public function regenerate(string $userId, ?int $count = null): Renesans\TwoFactor\RecoveryCodesResult`
- `public function store(string $userId, array $hashedCodes): void`

## `Renesans\TwoFactor\RecoveryCodesResult`

**final readonly class** · namespace `Renesans\TwoFactor`

**Properties**

- `public readonly array $hashedCodes`
- `public readonly array $plainCodes`

**Methods**

- `public function __construct(array $plainCodes, array $hashedCodes)`
- `public function count(): int`
- `public function isEmpty(): bool`

## `Renesans\TwoFactor\RedisRecoveryCodeStore`

**final class** · namespace `Renesans\TwoFactor`

- Реализует: `Renesans\TwoFactor\RecoveryCodeStoreInterface`

**Methods**

- `public function __construct(Renesans\Redis\RedisClient $redis, Renesans\TwoFactor\RecoveryCodeManager $manager, string $prefix = 'renesans:recovery_codes:')`
- `public function clear(string $userId): void`
- `public function consume(string $userId, string $code): bool`
- `public function count(string $userId): int`
- `public function get(string $userId): array`
- `public function has(string $userId): bool`
- `public function regenerate(string $userId, ?int $count = null): Renesans\TwoFactor\RecoveryCodesResult`
- `public function store(string $userId, array $hashedCodes): void`

## `Renesans\TwoFactor\RedisThrottleStore`

**final class** · namespace `Renesans\TwoFactor`

- Реализует: `Renesans\TwoFactor\ThrottleStoreInterface`

**Methods**

- `public function __construct(Renesans\Redis\RedisClient $redis, string $prefix = 'renesans:two_factor:throttle:')`
- `public function clear(string $key): void`
- `public function hit(string $key, int $decaySeconds, int $now): int`

## `Renesans\TwoFactor\RedisTimeStepStore`

**final class** · namespace `Renesans\TwoFactor`

- Реализует: `Renesans\TwoFactor\TimeStepStoreInterface`

**Methods**

- `public function __construct(Renesans\Redis\RedisClient $redis, string $prefix = 'renesans:time_step:', ?Closure $clock = null)`
- `public function cleanup(int $now): int`
- `public function clear(): void`
- `public function lastUsed(string $key): ?int`
- `public function reserve(string $key, int $step, int $expiresAt): bool`

## `Renesans\TwoFactor\RedisTwoFactorStore`

**final class** · namespace `Renesans\TwoFactor`

- Реализует: `Renesans\TwoFactor\Internal\VerificationStoreInterface`, `Renesans\TwoFactor\TwoFactorStoreInterface`

**Methods**

- `public function __construct(Renesans\Redis\RedisClient|Renesans\TwoFactor\Internal\RedisTwoFactorBackendInterface $redis, string $prefix = 'renesans:two_factor:', ?Closure $clock = null, ?callable $encrypt = null, ?callable $decrypt = null)`
- `public function clearPendingRecoveryCodes(string $userId): void`
- `public function clearPendingSecret(string $userId): void`
- `public function delete(string $userId): void`
- `public function disable(string $userId): void`
- `public function enable(string $userId): void`
- `public function getEnabledSecret(string $userId): ?string`
- `public function getPendingRecoveryCodes(string $userId): array`
- `public function getPendingSecret(string $userId): ?string`
- `public function getSecret(string $userId): ?string`
- `public function isEnabled(string $userId): bool`
- `public function storePendingRecoveryCodes(string $userId, array $hashedCodes): void`
- `public function storePendingSecret(string $userId, string $secretBytes): void`
- `public function storeSecret(string $userId, string $secretBytes): void`

## `Renesans\TwoFactor\RequireTwoFactorChallengeMiddleware`

**class** · namespace `Renesans\TwoFactor`

- Наследует: `Renesans\TwoFactor\TwoFactorChallengeMiddleware`
- Реализует: `Psr\Http\Server\MiddlewareInterface`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\TwoFactor\SessionTwoFactorChallengeStore`

**final class** · namespace `Renesans\TwoFactor`

- Реализует: `Renesans\TwoFactor\TwoFactorChallengeStoreInterface`

**Methods**

- `public function __construct(string $sessionKey = 'auth.two_factor_challenge')`
- `public function get(Psr\Http\Message\ServerRequestInterface $request): ?Renesans\TwoFactor\TwoFactorChallenge`
- `public function put(Psr\Http\Message\ServerRequestInterface $request, Renesans\TwoFactor\TwoFactorChallenge $challenge): void`
- `public function remove(Psr\Http\Message\ServerRequestInterface $request): void`
- `public function sessionKey(): string`

## `Renesans\TwoFactor\ThrottleStoreInterface`

**interface** · namespace `Renesans\TwoFactor`

**Methods**

- `public function clear(string $key): void`
- `public function hit(string $key, int $decaySeconds, int $now): int`

## `Renesans\TwoFactor\TimeStepStoreInterface`

**interface** · namespace `Renesans\TwoFactor`

**Methods**

- `public function cleanup(int $now): int`
- `public function reserve(string $key, int $step, int $expiresAt): bool`

## `Renesans\TwoFactor\TooManyAttemptsException`

**final class** · namespace `Renesans\TwoFactor`

- Наследует: `Renesans\TwoFactor\TwoFactorException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\TwoFactor\Totp`

**class** · namespace `Renesans\TwoFactor`

**Methods**

- `public function __construct(Renesans\TwoFactor\TotpAlgorithm $algorithm = Renesans\TwoFactor\TotpAlgorithm::Sha1, int $digits = 6, int $period = 30, ?Closure $clock = null)`
- `public function algorithm(): Renesans\TwoFactor\TotpAlgorithm`
- `public function code(string $secretBytes, int $timeStep): string`
- `public function codeAt(string $secretBytes, ?int $timestamp = null): string`
- `public function digits(): int`
- `public function generateSecret(int $bytes = 20): string`
- `public function period(): int`
- `public function timeStep(int $timestamp): int`
- `public function verify(string $secretBytes, string $code, ?int $timestamp = null, int $window = 1, ?int &$matchedStep = null): bool`

## `Renesans\TwoFactor\TotpAlgorithm`

**final enum** · namespace `Renesans\TwoFactor`

- Реализует: `BackedEnum`, `UnitEnum`

**Properties**

- `public readonly string $name`
- `public readonly string $value`

**Methods**

- `public static function cases(): array`
- `public static function from(string|int $value): static`
- `public function hmacAlgorithm(): string`
- `public static function tryFrom(string|int $value): ?static`
- `public function uriName(): string`

## `Renesans\TwoFactor\TotpGenerator`

**class** · namespace `Renesans\TwoFactor`

- Наследует: `Renesans\TwoFactor\Totp`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\TwoFactor\TotpManager`

**class** · namespace `Renesans\TwoFactor`

**Methods**

- `public function __construct(Renesans\TwoFactor\Totp $totp, Renesans\TwoFactor\TimeStepStoreInterface $timeStepStore, ?Closure $clock = null, int $window = 1)`
- `public function code(string $secretBytes, ?int $timestamp = null): string`
- `public function generateSecret(int $bytes = 20): string`
- `public function now(): int`
- `public function provisioningUri(string $issuer, string $accountName, string $secretBytes, ?int $digits = null, ?int $period = null, ?Renesans\TwoFactor\TotpAlgorithm $algorithm = null): string`
- `public function timeStepStore(): Renesans\TwoFactor\TimeStepStoreInterface`
- `public function totp(): Renesans\TwoFactor\Totp`
- `public function verifyCode(string $secretBytes, string $code, ?int $timestamp = null, ?int $window = null, ?int &$matchedStep = null): bool`
- `public function verifyWithReplayProtection(string $identifier, string $secretBytes, string $code, ?int $timestamp = null, ?int $window = null, ?int &$matchedStep = null): bool`
- `public function window(): int`

## `Renesans\TwoFactor\TotpService`

**class** · namespace `Renesans\TwoFactor`

- Наследует: `Renesans\TwoFactor\TotpManager`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\TwoFactor\TwoFactorAttemptResult`

**final readonly class** · namespace `Renesans\TwoFactor`

**Cases / Constants**

- `public const string STATUS_AUTHENTICATED = 'authenticated'`
- `public const string STATUS_CHALLENGE_REQUIRED = 'challenge_required'`
- `public const string STATUS_FAILED = 'failed'`

**Properties**

- `public readonly ?Renesans\Auth\UserInterface $user`
- `public readonly ?Renesans\TwoFactor\TwoFactorChallenge $challenge`
- `public readonly string $status`

**Methods**

- `public static function authenticated(Renesans\Auth\UserInterface $user): Renesans\TwoFactor\TwoFactorAttemptResult`
- `public static function challengeRequired(Renesans\TwoFactor\TwoFactorChallenge $challenge): Renesans\TwoFactor\TwoFactorAttemptResult`
- `public static function failed(): Renesans\TwoFactor\TwoFactorAttemptResult`
- `public function isAuthenticated(): bool`
- `public function isChallengeRequired(): bool`
- `public function isFailed(): bool`

## `Renesans\TwoFactor\TwoFactorChallenge`

**final readonly class** · namespace `Renesans\TwoFactor`

**Properties**

- `public readonly bool $remember`
- `public readonly int $attempts`
- `public readonly int $expiresAt`
- `public readonly string $userId`

**Methods**

- `public function __construct(string $userId, bool $remember, int $expiresAt, int $attempts = 0)`
- `public static function fromArray(array $data): ?Renesans\TwoFactor\TwoFactorChallenge`
- `public function isExhausted(int $maxAttempts): bool`
- `public function isExpired(int $now): bool`
- `public function toArray(): array`
- `public function withAttempt(): Renesans\TwoFactor\TwoFactorChallenge`

## `Renesans\TwoFactor\TwoFactorChallengeManager`

**final class** · namespace `Renesans\TwoFactor`

**Methods**

- `public function __construct(Renesans\TwoFactor\TwoFactorOptions $options, Renesans\TwoFactor\TwoFactorChallengeStoreInterface $store = new \Renesans\TwoFactor\SessionTwoFactorChallengeStore(...))`
- `public function begin(Psr\Http\Message\ServerRequestInterface $request, string $userId, bool $remember = false): Renesans\TwoFactor\TwoFactorChallenge`
- `public function clear(Psr\Http\Message\ServerRequestInterface $request): void`
- `public function complete(Psr\Http\Message\ServerRequestInterface $request): void`
- `public function current(Psr\Http\Message\ServerRequestInterface $request): ?Renesans\TwoFactor\TwoFactorChallenge`
- `public function isPending(Psr\Http\Message\ServerRequestInterface $request): bool`
- `public function options(): Renesans\TwoFactor\TwoFactorOptions`
- `public function pendingUserId(Psr\Http\Message\ServerRequestInterface $request): ?string`
- `public function recordFailure(Psr\Http\Message\ServerRequestInterface $request): ?Renesans\TwoFactor\TwoFactorChallenge`
- `public function store(): Renesans\TwoFactor\TwoFactorChallengeStoreInterface`

## `Renesans\TwoFactor\TwoFactorChallengeMiddleware`

**class** · namespace `Renesans\TwoFactor`

- Реализует: `Psr\Http\Server\MiddlewareInterface`

**Methods**

- `public function __construct(Renesans\TwoFactor\TwoFactorChallengeManager $challenges, Psr\Http\Message\ResponseInterface|callable|null $onChallengeRequired = null)`
- `public function challengeRequired(Psr\Http\Message\ServerRequestInterface $request): Psr\Http\Message\ResponseInterface`
- `public function process(Psr\Http\Message\ServerRequestInterface $request, Psr\Http\Server\RequestHandlerInterface $handler): Psr\Http\Message\ResponseInterface`

## `Renesans\TwoFactor\TwoFactorChallengeStoreInterface`

**interface** · namespace `Renesans\TwoFactor`

**Methods**

- `public function get(Psr\Http\Message\ServerRequestInterface $request): ?Renesans\TwoFactor\TwoFactorChallenge`
- `public function put(Psr\Http\Message\ServerRequestInterface $request, Renesans\TwoFactor\TwoFactorChallenge $challenge): void`
- `public function remove(Psr\Http\Message\ServerRequestInterface $request): void`

## `Renesans\TwoFactor\TwoFactorException`

**class** · namespace `Renesans\TwoFactor`

- Наследует: `RuntimeException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\TwoFactor\TwoFactorLoginService`

**final class** · namespace `Renesans\TwoFactor`

**Methods**

- `public function __construct(Renesans\TwoFactor\TwoFactorManager $twoFactor, Renesans\TwoFactor\TwoFactorChallengeManager $challenges, ?Renesans\Auth\PasswordAuthenticator $authenticator = null, ?Renesans\Auth\AuthManager $auth = null)`
- `public function attempt(Psr\Http\Message\ServerRequestInterface $request, array $credentials, bool $remember = false): Renesans\TwoFactor\TwoFactorAttemptResult`
- `public function cancel(Psr\Http\Message\ServerRequestInterface $request): void`
- `public function pendingUserId(Psr\Http\Message\ServerRequestInterface $request): ?string`
- `public function start(Psr\Http\Message\ServerRequestInterface $request, Renesans\Auth\UserInterface $user, bool $remember = false): Renesans\TwoFactor\TwoFactorChallenge`
- `public function verifyCode(Psr\Http\Message\ServerRequestInterface $request, string $code, Renesans\Auth\AuthManager $auth, Renesans\Auth\UserProviderInterface $provider): ?Renesans\Auth\UserInterface`

## `Renesans\TwoFactor\TwoFactorManager`

**final class** · namespace `Renesans\TwoFactor`

**Methods**

- `public function __construct(Renesans\TwoFactor\TwoFactorOptions $options, Renesans\TwoFactor\TwoFactorStoreInterface $store, Renesans\TwoFactor\RecoveryCodeStoreInterface $recoveryStore, Renesans\TwoFactor\TotpManager $totp, Renesans\TwoFactor\RecoveryCodeManager $recoveryCodes, Renesans\Auth\Audit\AuditLogInterface|Renesans\Auth\Audit\AuditTrail|null $audit = null, ?Renesans\TwoFactor\ThrottleStoreInterface $throttle = null)`
- `public function beginEnrollment(string $userId, string $accountName, ?string $issuer = null): Renesans\TwoFactor\EnrollmentResult`
- `public function cancelEnrollment(string $userId): void`
- `public function confirmEnrollment(string $userId, string $code, ?string $identifier = null): bool`
- `public static function create(Renesans\TwoFactor\TwoFactorOptions $options, Renesans\TwoFactor\TwoFactorStoreInterface $store, Renesans\TwoFactor\RecoveryCodeStoreInterface $recoveryStore, Renesans\Password\PasswordHasher $hasher, ?Renesans\TwoFactor\TimeStepStoreInterface $timeStepStore = null, Renesans\Auth\Audit\AuditLogInterface|Renesans\Auth\Audit\AuditTrail|null $audit = null, ?Renesans\TwoFactor\ThrottleStoreInterface $throttle = null): Renesans\TwoFactor\TwoFactorManager`
- `public function disable(string $userId, string $code): bool`
- `public function hasPendingEnrollment(string $userId): bool`
- `public function options(): Renesans\TwoFactor\TwoFactorOptions`
- `public function recoveryCodes(): Renesans\TwoFactor\RecoveryCodeManager`
- `public function recoveryStore(): Renesans\TwoFactor\RecoveryCodeStoreInterface`
- `public function regenerateRecoveryCodes(string $userId): ?Renesans\TwoFactor\RecoveryCodesResult`
- `public function remainingRecoveryCodes(string $userId): int`
- `public function status(string $userId): bool`
- `public function store(): Renesans\TwoFactor\TwoFactorStoreInterface`
- `public function totp(): Renesans\TwoFactor\TotpManager`
- `public function verify(string $userId, string $code): bool`
- `public function verifyRecoveryCode(string $userId, string $code): bool`
- `public function verifyTotp(string $userId, string $code, ?int &$matchedStep = null): bool`

## `Renesans\TwoFactor\TwoFactorNotEnabledException`

**final class** · namespace `Renesans\TwoFactor`

- Наследует: `Renesans\TwoFactor\TwoFactorException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\TwoFactor\TwoFactorOptions`

**final readonly class** · namespace `Renesans\TwoFactor`

**Properties**

- `public readonly ?Closure $clock`
- `public readonly ?string $recoveryPepper`
- `public readonly Renesans\TwoFactor\TotpAlgorithm $algorithm`
- `public readonly bool $allowInMemoryReplayProtection`
- `public readonly int $challengeTtl`
- `public readonly int $digits`
- `public readonly int $enrollmentDecaySeconds`
- `public readonly int $maxAttempts`
- `public readonly int $maxEnrollmentAttempts`
- `public readonly int $maxVerificationAttempts`
- `public readonly int $period`
- `public readonly int $recoveryCount`
- `public readonly int $recoveryLength`
- `public readonly int $recoverySegments`
- `public readonly int $secretBytes`
- `public readonly int $verificationDecaySeconds`
- `public readonly int $window`
- `public readonly string $issuer`

**Methods**

- `public function __construct(string $issuer = 'Renesans', int $digits = 6, int $period = 30, Renesans\TwoFactor\TotpAlgorithm $algorithm = Renesans\TwoFactor\TotpAlgorithm::Sha1, int $window = 1, int $recoveryCount = 10, int $recoveryLength = 10, int $recoverySegments = 2, int $challengeTtl = 300, int $maxAttempts = 5, int $secretBytes = 20, ?Closure $clock = null, bool $allowInMemoryReplayProtection = false, int $maxVerificationAttempts = 10, int $verificationDecaySeconds = 60, int $maxEnrollmentAttempts = 10, int $enrollmentDecaySeconds = 60, ?string $recoveryPepper = null)`
- `public function now(): int`
- `public function recoveryOptions(): Renesans\TwoFactor\RecoveryCodeOptions`

## `Renesans\TwoFactor\TwoFactorStoreInterface`

**interface** · namespace `Renesans\TwoFactor`

**Methods**

- `public function clearPendingRecoveryCodes(string $userId): void`
- `public function clearPendingSecret(string $userId): void`
- `public function delete(string $userId): void`
- `public function disable(string $userId): void`
- `public function enable(string $userId): void`
- `public function getPendingRecoveryCodes(string $userId): array`
- `public function getPendingSecret(string $userId): ?string`
- `public function getSecret(string $userId): ?string`
- `public function isEnabled(string $userId): bool`
- `public function storePendingRecoveryCodes(string $userId, array $hashedCodes): void`
- `public function storePendingSecret(string $userId, string $secretBytes): void`
- `public function storeSecret(string $userId, string $secretBytes): void`

