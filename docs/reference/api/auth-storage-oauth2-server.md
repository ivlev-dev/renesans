# Пакет `renesans/auth-storage-oauth2-server`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\AuthStorage\OAuth2\Server`. Публичных типов: 4.

## `Renesans\AuthStorage\OAuth2\Server\DatabaseAccessTokenStore`

**final class** · namespace `Renesans\AuthStorage\OAuth2\Server`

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

## `Renesans\AuthStorage\OAuth2\Server\DatabaseAuthorizationCodeStore`

**final class** · namespace `Renesans\AuthStorage\OAuth2\Server`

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

## `Renesans\AuthStorage\OAuth2\Server\DatabaseClientStore`

**final class** · namespace `Renesans\AuthStorage\OAuth2\Server`

- Наследует: `Renesans\AuthStorage\AbstractDatabaseStore`
- Реализует: `Renesans\OAuth2\Server\Store\ClientStoreInterface`

**Methods**

- `public function addClient(Renesans\OAuth2\Server\Model\Client $client): void`
- `public function count(): int`
- `public function find(string $clientId): ?Renesans\OAuth2\Server\Model\Client`
- `public function remove(string $clientId): void`
- `public function save(Renesans\OAuth2\Server\Model\Client $client): void`

## `Renesans\AuthStorage\OAuth2\Server\DatabaseRefreshTokenStore`

**final class** · namespace `Renesans\AuthStorage\OAuth2\Server`

- Наследует: `Renesans\AuthStorage\AbstractDatabaseStore`
- Реализует: `Renesans\OAuth2\Server\Store\RefreshTokenStoreInterface`

**Methods**

- `public function __construct(Renesans\Database\ConnectionInterface $connection, string $tablePrefix = '', ?Closure $clock = null)`
- `public function consumeByHash(string $tokenHash): ?Renesans\OAuth2\Server\Model\RefreshToken`
- `public function count(): int`
- `public function deleteByHash(string $tokenHash): void`
- `public function findByHash(string $tokenHash): ?Renesans\OAuth2\Server\Model\RefreshToken`
- `public function findByToken(string $token): ?Renesans\OAuth2\Server\Model\RefreshToken`
- `public function purge(): void`
- `public function revokeByHash(string $tokenHash): void`
- `public function revokeByToken(string $token): void`
- `public function revokeFamily(string $familyId): void`
- `public function save(Renesans\OAuth2\Server\Model\RefreshToken $token): void`

