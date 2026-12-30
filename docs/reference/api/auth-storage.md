# Пакет `renesans/auth-storage`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\AuthStorage`. Публичных типов: 4.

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
- `public function upgrade(Renesans\Database\ConnectionInterface $connection, bool $deduplicateUniqueIndexes = false, ?Closure $onWarning = null): void`

## `Renesans\AuthStorage\Dialect`

**final class** · namespace `Renesans\AuthStorage`

**Methods**

- `public static function normalizeDriver(string $driver): string`
- `public static function quoteIdentifier(string $identifier, string $driver): string`

## `Renesans\AuthStorage\TableNames`

**final class** · namespace `Renesans\AuthStorage`

**Cases / Constants**

- `public const array ALL = [0 => 'oauth2_clients', 1 => 'oauth2_authorization_codes', 2 => 'oauth2_access_tokens', 3 => 'oauth2_refresh_tokens', 4 => 'webauthn_credentials', 5 => 'webauthn_challenges', 6 => 'two_factor_users', 7 => 'two_factor_recovery_codes', 8 => 'two_factor_time_steps', 9 => 'two_factor_time_step_state', 10 => 'auth_remember_tokens', 11 => 'auth_remember_token_consumed', 12 => 'auth_api_tokens', 13 => 'auth_password_reset_tokens', 14 => 'auth_email_verification_tokens', 15 => 'oauth2_client_states', 16 => 'oauth2_client_tokens', 17 => 'oidc_client_states', 18 => 'oidc_discovery_cache', 19 => 'oidc_jwks_cache', 20 => 'rate_limit_buckets']`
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
- `public const string REMEMBER_TOKEN_CONSUMED = 'auth_remember_token_consumed'`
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

