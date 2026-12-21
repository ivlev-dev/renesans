# Пакет `renesans/auth-storage`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\AuthStorage`. Публичных типов: 23.

## `Renesans\AuthStorage\AbstractDatabaseStore`

**abstract class** · namespace `Renesans\AuthStorage`

**Methods**

- `public function __construct(Renesans\Database\ConnectionInterface $connection, string $tablePrefix = '', ?Closure $clock = null)`

## `Renesans\AuthStorage\AuthSchema`

**final class** · namespace `Renesans\AuthStorage`

**Methods**

- `public function __construct(string $tablePrefix = '')`
- `public function create(Renesans\Database\ConnectionInterface $connection): void`
- `public function drop(Renesans\Database\ConnectionInterface $connection): void`
- `public function dropSql(string $driver): array`
- `public static function primaryKey(string $logicalName): array`
- `public function statements(string $driver): array`
- `public function table(string $logicalName): string`
- `public function tablePrefix(): string`
- `public function tables(): array`
- `public function toSql(string $driver): array`

## `Renesans\AuthStorage\DatabaseAccessTokenStore`

**final class** · namespace `Renesans\AuthStorage`

- Наследует: `Renesans\AuthStorage\AbstractDatabaseStore`
- Реализует: `Renesans\OAuth2\Server\Store\AccessTokenStoreInterface`

**Methods**

- `public function __construct(Renesans\Database\ConnectionInterface $connection, string $tablePrefix = '', ?Closure $clock = null)`
- `public function count(): int`
- `public function deleteByHash(string $tokenHash): void`
- `public function findByHash(string $tokenHash): ?Renesans\OAuth2\Server\Model\AccessToken`
- `public function findByToken(string $token): ?Renesans\OAuth2\Server\Model\AccessToken`
- `public function purge(): void`
- `public function revokeByHash(string $tokenHash): void`
- `public function revokeByToken(string $token): void`
- `public function revokeFamily(string $familyId): void`
- `public function save(Renesans\OAuth2\Server\Model\AccessToken $token): void`

## `Renesans\AuthStorage\DatabaseApiTokenStore`

**final class** · namespace `Renesans\AuthStorage`

- Наследует: `Renesans\AuthStorage\AbstractDatabaseStore`
- Реализует: `Renesans\Auth\ApiTokenStoreInterface`

**Methods**

- `public function __construct(Renesans\Database\ConnectionInterface $connection, string $tablePrefix = '', ?Closure $clock = null)`
- `public function count(): int`
- `public function findById(string $id): ?Renesans\Auth\ApiToken`
- `public function findBySelector(string $selector): ?Renesans\Auth\ApiToken`
- `public function gc(int $now): int`
- `public function listForUser(string $userId): array`
- `public function revoke(string $id, int $revokedAt): ?Renesans\Auth\ApiToken`
- `public function revokeAllForUser(string $userId, int $revokedAt): int`
- `public function save(Renesans\Auth\ApiToken $token): void`
- `public function touchLastUsed(string $id, int $lastUsedAt): void`

## `Renesans\AuthStorage\DatabaseAuthorizationCodeStore`

**final class** · namespace `Renesans\AuthStorage`

- Наследует: `Renesans\AuthStorage\AbstractDatabaseStore`
- Реализует: `Renesans\OAuth2\Server\Store\AuthorizationCodeStoreInterface`

**Methods**

- `public function __construct(Renesans\Database\ConnectionInterface $connection, string $tablePrefix = '', ?Closure $clock = null)`
- `public function consume(string $codeHash): ?Renesans\OAuth2\Server\Model\AuthorizationCode`
- `public function count(): int`
- `public function delete(string $codeHash): void`
- `public function find(string $codeHash): ?Renesans\OAuth2\Server\Model\AuthorizationCode`
- `public function purge(): void`
- `public function save(Renesans\OAuth2\Server\Model\AuthorizationCode $code): void`

## `Renesans\AuthStorage\DatabaseAuthorizationStateStore`

**final class** · namespace `Renesans\AuthStorage`

- Наследует: `Renesans\AuthStorage\AbstractDatabaseStore`
- Реализует: `Renesans\OAuth2\Client\AuthorizationStateStoreInterface`

**Methods**

- `public function __construct(Renesans\Database\ConnectionInterface $connection, string $tablePrefix = '', ?Closure $clock = null, int $ttl = 600)`
- `public function cleanup(?int $now = null): int`
- `public function consume(string $state, ?int $now = null): ?Renesans\OAuth2\Client\AuthorizationState`
- `public function count(?int $now = null): int`
- `public function save(Renesans\OAuth2\Client\AuthorizationState $state): void`

## `Renesans\AuthStorage\DatabaseChallengeStore`

**final class** · namespace `Renesans\AuthStorage`

- Наследует: `Renesans\AuthStorage\AbstractDatabaseStore`
- Реализует: `Renesans\WebAuthn\ChallengeStoreInterface`

**Methods**

- `public function __construct(Renesans\Database\ConnectionInterface $connection, string $tablePrefix = '', ?Closure $clock = null)`
- `public function cleanup(?int $now = null): int`
- `public function consume(string $challenge, ?int $now = null): ?Renesans\WebAuthn\ChallengeData`
- `public function count(): int`
- `public function store(string $challenge, Renesans\WebAuthn\ChallengeData $data, int $ttl): void`

## `Renesans\AuthStorage\DatabaseClientStore`

**final class** · namespace `Renesans\AuthStorage`

- Наследует: `Renesans\AuthStorage\AbstractDatabaseStore`
- Реализует: `Renesans\OAuth2\Server\Store\ClientStoreInterface`

**Methods**

- `public function addClient(Renesans\OAuth2\Server\Model\Client $client): void`
- `public function count(): int`
- `public function find(string $clientId): ?Renesans\OAuth2\Server\Model\Client`
- `public function remove(string $clientId): void`
- `public function save(Renesans\OAuth2\Server\Model\Client $client): void`

## `Renesans\AuthStorage\DatabaseCredentialStore`

**final class** · namespace `Renesans\AuthStorage`

- Наследует: `Renesans\AuthStorage\AbstractDatabaseStore`
- Реализует: `Renesans\WebAuthn\CredentialStoreInterface`

**Methods**

- `public function __construct(Renesans\Database\ConnectionInterface $connection, string $tablePrefix = '', ?Closure $clock = null)`
- `public function count(): int`
- `public function delete(string $credentialId): void`
- `public function findByCredentialId(string $credentialId): ?Renesans\WebAuthn\Credential`
- `public function findByUserId(string $userId): array`
- `public function save(Renesans\WebAuthn\Credential $credential): void`
- `public function updateSignCount(string $credentialId, int $signCount): void`

## `Renesans\AuthStorage\DatabaseDiscoveryCache`

**final class** · namespace `Renesans\AuthStorage`

- Наследует: `Renesans\AuthStorage\AbstractDatabaseStore`
- Реализует: `Renesans\Oidc\Client\DiscoveryCacheInterface`

**Methods**

- `public function __construct(Renesans\Database\ConnectionInterface $connection, string $tablePrefix = '', ?Closure $clock = null, int $ttlSeconds = 3600)`
- `public function cleanup(?int $now = null): int`
- `public function clear(): void`
- `public function count(?int $now = null): int`
- `public function delete(string $issuer): void`
- `public function get(string $issuer, ?int $now = null): ?Renesans\Oidc\Client\ProviderMetadata`
- `public function set(string $issuer, Renesans\Oidc\Client\ProviderMetadata $metadata, ?int $expiresAt = null): void`

## `Renesans\AuthStorage\DatabaseEmailVerificationStore`

**final class** · namespace `Renesans\AuthStorage`

- Наследует: `Renesans\AuthStorage\AbstractDatabaseStore`
- Реализует: `Renesans\Auth\EmailVerificationStoreInterface`

**Methods**

- `public function __construct(Renesans\Database\ConnectionInterface $connection, string $tablePrefix = '', ?Closure $clock = null)`
- `public function consume(string $tokenHash, int $now): ?Renesans\Auth\EmailVerificationToken`
- `public function count(): int`
- `public function deleteByTokenHash(string $tokenHash): bool`
- `public function deleteForUser(string $userId): void`
- `public function findByTokenHash(string $tokenHash): ?Renesans\Auth\EmailVerificationToken`
- `public function gc(int $now): int`
- `public function save(Renesans\Auth\EmailVerificationToken $token): void`

## `Renesans\AuthStorage\DatabaseJwksCache`

**final class** · namespace `Renesans\AuthStorage`

- Наследует: `Renesans\AuthStorage\AbstractDatabaseStore`
- Реализует: `Renesans\Oidc\Client\JwksCacheInterface`

**Methods**

- `public function __construct(Renesans\Database\ConnectionInterface $connection, string $tablePrefix = '', ?Closure $clock = null, int $ttlSeconds = 3600)`
- `public function cleanup(?int $now = null): int`
- `public function clear(): void`
- `public function count(?int $now = null): int`
- `public function delete(string $jwksUri): void`
- `public function get(string $jwksUri, ?int $now = null): ?Renesans\Jwt\Key\KeySet`
- `public function set(string $jwksUri, Renesans\Jwt\Key\KeySet $keys, ?int $expiresAt = null): void`

## `Renesans\AuthStorage\DatabaseOidcAuthorizationStateStore`

**final class** · namespace `Renesans\AuthStorage`

- Наследует: `Renesans\AuthStorage\AbstractDatabaseStore`
- Реализует: `Renesans\Oidc\Client\OidcAuthorizationStateStoreInterface`

**Methods**

- `public function __construct(Renesans\Database\ConnectionInterface $connection, string $tablePrefix = '', ?Closure $clock = null)`
- `public function cleanup(?int $now = null): int`
- `public function consume(string $state, ?int $now = null): ?Renesans\Oidc\Client\OidcAuthorizationState`
- `public function count(?int $now = null): int`
- `public function save(Renesans\Oidc\Client\OidcAuthorizationState $state): void`

## `Renesans\AuthStorage\DatabasePasswordResetStore`

**final class** · namespace `Renesans\AuthStorage`

- Наследует: `Renesans\AuthStorage\AbstractDatabaseStore`
- Реализует: `Renesans\Auth\PasswordResetStoreInterface`

**Methods**

- `public function __construct(Renesans\Database\ConnectionInterface $connection, string $tablePrefix = '', ?Closure $clock = null)`
- `public function consume(string $tokenHash, int $now): ?Renesans\Auth\PasswordResetToken`
- `public function count(): int`
- `public function deleteByTokenHash(string $tokenHash): bool`
- `public function deleteForUser(string $userId): void`
- `public function findByTokenHash(string $tokenHash): ?Renesans\Auth\PasswordResetToken`
- `public function gc(int $now): int`
- `public function save(Renesans\Auth\PasswordResetToken $token): void`

## `Renesans\AuthStorage\DatabaseRateLimitStore`

**final class** · namespace `Renesans\AuthStorage`

- Наследует: `Renesans\AuthStorage\AbstractDatabaseStore`
- Реализует: `Renesans\RateLimit\RateLimitStoreInterface`

**Methods**

- `public function __construct(Renesans\Database\ConnectionInterface $connection, string $tablePrefix = '', ?Closure $clock = null)`
- `public function attempt(Renesans\RateLimit\RateLimitRule $rule, string $key, ?int $now = null): Renesans\RateLimit\RateLimitResult`
- `public function cleanup(?int $now = null): int`
- `public function clear(string $key): void`
- `public function count(?int $now = null): int`
- `public function peek(Renesans\RateLimit\RateLimitRule $rule, string $key, ?int $now = null): Renesans\RateLimit\RateLimitResult`

## `Renesans\AuthStorage\DatabaseRecoveryCodeStore`

**final class** · namespace `Renesans\AuthStorage`

- Наследует: `Renesans\AuthStorage\AbstractDatabaseStore`
- Реализует: `Renesans\TwoFactor\RecoveryCodeStoreInterface`

**Methods**

- `public function __construct(Renesans\Database\ConnectionInterface $connection, Renesans\TwoFactor\RecoveryCodeManager $manager, string $tablePrefix = '', ?Closure $clock = null)`
- `public function clear(string $userId): void`
- `public function consume(string $userId, string $code): bool`
- `public function count(string $userId): int`
- `public function get(string $userId): array`
- `public function has(string $userId): bool`
- `public function regenerate(string $userId, ?int $count = null): Renesans\TwoFactor\RecoveryCodesResult`
- `public function store(string $userId, array $hashedCodes): void`

## `Renesans\AuthStorage\DatabaseRefreshTokenStore`

**final class** · namespace `Renesans\AuthStorage`

- Наследует: `Renesans\AuthStorage\AbstractDatabaseStore`
- Реализует: `Renesans\OAuth2\Server\Store\RefreshTokenStoreInterface`

**Methods**

- `public function __construct(Renesans\Database\ConnectionInterface $connection, string $tablePrefix = '', ?Closure $clock = null)`
- `public function count(): int`
- `public function deleteByHash(string $tokenHash): void`
- `public function findByHash(string $tokenHash): ?Renesans\OAuth2\Server\Model\RefreshToken`
- `public function findByToken(string $token): ?Renesans\OAuth2\Server\Model\RefreshToken`
- `public function purge(): void`
- `public function revokeByHash(string $tokenHash): void`
- `public function revokeByToken(string $token): void`
- `public function revokeFamily(string $familyId): void`
- `public function save(Renesans\OAuth2\Server\Model\RefreshToken $token): void`

## `Renesans\AuthStorage\DatabaseRememberTokenStore`

**final class** · namespace `Renesans\AuthStorage`

- Наследует: `Renesans\AuthStorage\AbstractDatabaseStore`
- Реализует: `Renesans\Auth\RememberTokenStoreInterface`

**Methods**

- `public function __construct(Renesans\Database\ConnectionInterface $connection, string $tablePrefix = '', ?Closure $clock = null)`
- `public function count(): int`
- `public function delete(string $selector): void`
- `public function deleteForUser(string $userId): void`
- `public function find(string $selector): ?Renesans\Auth\RememberToken`
- `public function gc(int $now): int`
- `public function save(Renesans\Auth\RememberToken $token): void`

## `Renesans\AuthStorage\DatabaseTimeStepStore`

**final class** · namespace `Renesans\AuthStorage`

- Наследует: `Renesans\AuthStorage\AbstractDatabaseStore`
- Реализует: `Renesans\TwoFactor\TimeStepStoreInterface`

**Methods**

- `public function __construct(Renesans\Database\ConnectionInterface $connection, string $tablePrefix = '', ?Closure $clock = null)`
- `public function cleanup(int $now): int`
- `public function clear(): void`
- `public function lastUsed(string $key): ?int`
- `public function reserve(string $key, int $step, int $expiresAt): bool`

## `Renesans\AuthStorage\DatabaseTokenStore`

**final class** · namespace `Renesans\AuthStorage`

- Наследует: `Renesans\AuthStorage\AbstractDatabaseStore`
- Реализует: `Renesans\OAuth2\Client\TokenStoreInterface`

**Methods**

- `public function __construct(Renesans\Database\ConnectionInterface $connection, string $tablePrefix = '', ?Closure $clock = null)`
- `public function cleanup(?int $now = null): int`
- `public function clear(string $key = 'default'): void`
- `public function count(): int`
- `public function get(string $key = 'default'): ?Renesans\OAuth2\Client\OAuth2Token`
- `public function has(string $key = 'default'): bool`
- `public function save(Renesans\OAuth2\Client\OAuth2Token $token, string $key = 'default'): void`

## `Renesans\AuthStorage\DatabaseTwoFactorStore`

**final class** · namespace `Renesans\AuthStorage`

- Наследует: `Renesans\AuthStorage\AbstractDatabaseStore`
- Реализует: `Renesans\TwoFactor\TwoFactorStoreInterface`

**Methods**

- `public function __construct(Renesans\Database\ConnectionInterface $connection, string $tablePrefix = '', ?Closure $clock = null)`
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

## `Renesans\AuthStorage\Dialect`

**final class** · namespace `Renesans\AuthStorage`

**Methods**

- `public static function normalizeDriver(string $driver): string`
- `public static function quoteIdentifier(string $identifier, string $driver): string`

## `Renesans\AuthStorage\TableNames`

**final class** · namespace `Renesans\AuthStorage`

**Cases / Constants**

- `public const array ALL = [0 => 'oauth2_clients', 1 => 'oauth2_authorization_codes', 2 => 'oauth2_access_tokens', 3 => 'oauth2_refresh_tokens', 4 => 'webauthn_credentials', 5 => 'webauthn_challenges', 6 => 'two_factor_users', 7 => 'two_factor_recovery_codes', 8 => 'two_factor_time_steps', 9 => 'two_factor_time_step_state', 10 => 'auth_remember_tokens', 11 => 'auth_api_tokens', 12 => 'auth_password_reset_tokens', 13 => 'auth_email_verification_tokens', 14 => 'oauth2_client_states', 15 => 'oauth2_client_tokens', 16 => 'oidc_client_states', 17 => 'oidc_discovery_cache', 18 => 'oidc_jwks_cache', 19 => 'rate_limit_buckets']`
- `public const string ACCESS_TOKENS = 'oauth2_access_tokens'`
- `public const string API_TOKENS = 'auth_api_tokens'`
- `public const string AUTHORIZATION_CODES = 'oauth2_authorization_codes'`
- `public const string CLIENTS = 'oauth2_clients'`
- `public const string EMAIL_VERIFICATION_TOKENS = 'auth_email_verification_tokens'`
- `public const string OAUTH2_CLIENT_STATES = 'oauth2_client_states'`
- `public const string OAUTH2_CLIENT_TOKENS = 'oauth2_client_tokens'`
- `public const string OIDC_CLIENT_STATES = 'oidc_client_states'`
- `public const string OIDC_DISCOVERY_CACHE = 'oidc_discovery_cache'`
- `public const string OIDC_JWKS_CACHE = 'oidc_jwks_cache'`
- `public const string PASSWORD_RESET_TOKENS = 'auth_password_reset_tokens'`
- `public const string RATE_LIMIT_BUCKETS = 'rate_limit_buckets'`
- `public const string REFRESH_TOKENS = 'oauth2_refresh_tokens'`
- `public const string REMEMBER_TOKENS = 'auth_remember_tokens'`
- `public const string TWO_FACTOR_RECOVERY_CODES = 'two_factor_recovery_codes'`
- `public const string TWO_FACTOR_TIME_STEPS = 'two_factor_time_steps'`
- `public const string TWO_FACTOR_TIME_STEP_STATE = 'two_factor_time_step_state'`
- `public const string TWO_FACTOR_USERS = 'two_factor_users'`
- `public const string WEBAUTHN_CHALLENGES = 'webauthn_challenges'`
- `public const string WEBAUTHN_CREDENTIALS = 'webauthn_credentials'`

**Methods**

- `public static function all(string $prefix): array`
- `public static function table(string $base, string $prefix): string`
- `public static function validatePrefix(string $prefix): void`

