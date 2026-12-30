# Пакет `renesans/auth-storage-auth`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\AuthStorage\Auth`. Публичных типов: 4.

## `Renesans\AuthStorage\Auth\DatabaseApiTokenStore`

**final class** · namespace `Renesans\AuthStorage\Auth`

- Наследует: `Renesans\AuthStorage\AbstractDatabaseStore`
- Реализует: `Renesans\Auth\ApiTokenStoreInterface`

**Methods**

- `public function __construct(Renesans\Database\ConnectionInterface $connection, string $tablePrefix = '', ?Closure $clock = null, int $touchIntervalSeconds = 60)`
- `public function count(): int`
- `public function findById(string $id): ?Renesans\Auth\ApiToken`
- `public function findBySelector(string $selector): ?Renesans\Auth\ApiToken`
- `public function gc(int $now): int`
- `public function listForUser(string $userId): array`
- `public function revoke(string $id, int $revokedAt): ?Renesans\Auth\ApiToken`
- `public function revokeAllForUser(string $userId, int $revokedAt): int`
- `public function save(Renesans\Auth\ApiToken $token): void`
- `public function touchLastUsed(string $id, int $lastUsedAt): void`

## `Renesans\AuthStorage\Auth\DatabaseEmailVerificationStore`

**final class** · namespace `Renesans\AuthStorage\Auth`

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

## `Renesans\AuthStorage\Auth\DatabasePasswordResetStore`

**final class** · namespace `Renesans\AuthStorage\Auth`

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

## `Renesans\AuthStorage\Auth\DatabaseRememberTokenStore`

**final class** · namespace `Renesans\AuthStorage\Auth`

- Наследует: `Renesans\AuthStorage\AbstractDatabaseStore`
- Реализует: `Renesans\Auth\RememberTokenStoreInterface`

**Methods**

- `public function __construct(Renesans\Database\ConnectionInterface $connection, string $tablePrefix = '', ?Closure $clock = null)`
- `public function consume(string $selector, string $validatorHash, int $now): Renesans\Auth\RememberTokenConsumeResult`
- `public function count(): int`
- `public function delete(string $selector): void`
- `public function deleteForUser(string $userId): void`
- `public function find(string $selector): ?Renesans\Auth\RememberToken`
- `public function gc(int $now): int`
- `public function save(Renesans\Auth\RememberToken $token): void`

