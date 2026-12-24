# Пакет `renesans/auth-storage-oauth2-client`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\AuthStorage\OAuth2\Client`. Публичных типов: 2.

## `Renesans\AuthStorage\OAuth2\Client\DatabaseAuthorizationStateStore`

**final class** · namespace `Renesans\AuthStorage\OAuth2\Client`

- Наследует: `Renesans\AuthStorage\AbstractDatabaseStore`
- Реализует: `Renesans\OAuth2\Client\AuthorizationStateStoreInterface`

**Methods**

- `public function __construct(Renesans\Database\ConnectionInterface $connection, string $tablePrefix = '', ?Closure $clock = null, int $ttl = 600)`
- `public function cleanup(?int $now = null): int`
- `public function consume(string $state, ?int $now = null): ?Renesans\OAuth2\Client\AuthorizationState`
- `public function count(?int $now = null): int`
- `public function save(Renesans\OAuth2\Client\AuthorizationState $state): void`

## `Renesans\AuthStorage\OAuth2\Client\DatabaseTokenStore`

**final class** · namespace `Renesans\AuthStorage\OAuth2\Client`

- Наследует: `Renesans\AuthStorage\AbstractDatabaseStore`
- Реализует: `Renesans\OAuth2\Client\TokenStoreInterface`

**Methods**

- `public function __construct(Renesans\Database\ConnectionInterface $connection, string $tablePrefix = '', ?Closure $clock = null, ?callable $encrypt = null, ?callable $decrypt = null, bool $allowPlaintext = false)`
- `public function cleanup(?int $now = null): int`
- `public function clear(string $key = 'default'): void`
- `public function count(): int`
- `public function get(string $key = 'default'): ?Renesans\OAuth2\Client\OAuth2Token`
- `public function has(string $key = 'default'): bool`
- `public function save(Renesans\OAuth2\Client\OAuth2Token $token, string $key = 'default'): void`

