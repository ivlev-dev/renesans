# Пакет `renesans/auth-storage-two-factor`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\AuthStorage\TwoFactor`. Публичных типов: 3.

## `Renesans\AuthStorage\TwoFactor\DatabaseRecoveryCodeStore`

**final class** · namespace `Renesans\AuthStorage\TwoFactor`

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

## `Renesans\AuthStorage\TwoFactor\DatabaseTimeStepStore`

**final class** · namespace `Renesans\AuthStorage\TwoFactor`

- Наследует: `Renesans\AuthStorage\AbstractDatabaseStore`
- Реализует: `Renesans\TwoFactor\TimeStepStoreInterface`

**Methods**

- `public function __construct(Renesans\Database\ConnectionInterface $connection, string $tablePrefix = '', ?Closure $clock = null)`
- `public function cleanup(int $now): int`
- `public function clear(): void`
- `public function lastUsed(string $key): ?int`
- `public function reserve(string $key, int $step, int $expiresAt): bool`

## `Renesans\AuthStorage\TwoFactor\DatabaseTwoFactorStore`

**final class** · namespace `Renesans\AuthStorage\TwoFactor`

- Наследует: `Renesans\AuthStorage\AbstractDatabaseStore`
- Реализует: `Renesans\TwoFactor\TwoFactorStoreInterface`

**Methods**

- `public function __construct(Renesans\Database\ConnectionInterface $connection, string $tablePrefix = '', ?Closure $clock = null, ?callable $encrypt = null, ?callable $decrypt = null)`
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

