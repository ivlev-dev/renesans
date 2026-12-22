# Пакет `renesans/auth-storage-oidc`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\AuthStorage\Oidc`. Публичных типов: 3.

## `Renesans\AuthStorage\Oidc\DatabaseDiscoveryCache`

**final class** · namespace `Renesans\AuthStorage\Oidc`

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

## `Renesans\AuthStorage\Oidc\DatabaseJwksCache`

**final class** · namespace `Renesans\AuthStorage\Oidc`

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

## `Renesans\AuthStorage\Oidc\DatabaseOidcAuthorizationStateStore`

**final class** · namespace `Renesans\AuthStorage\Oidc`

- Наследует: `Renesans\AuthStorage\AbstractDatabaseStore`
- Реализует: `Renesans\Oidc\Client\OidcAuthorizationStateStoreInterface`

**Methods**

- `public function __construct(Renesans\Database\ConnectionInterface $connection, string $tablePrefix = '', ?Closure $clock = null)`
- `public function cleanup(?int $now = null): int`
- `public function consume(string $state, ?int $now = null): ?Renesans\Oidc\Client\OidcAuthorizationState`
- `public function count(?int $now = null): int`
- `public function save(Renesans\Oidc\Client\OidcAuthorizationState $state): void`

