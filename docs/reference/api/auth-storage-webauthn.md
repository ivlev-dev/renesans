# Пакет `renesans/auth-storage-webauthn`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\AuthStorage\WebAuthn`. Публичных типов: 2.

## `Renesans\AuthStorage\WebAuthn\DatabaseChallengeStore`

**final class** · namespace `Renesans\AuthStorage\WebAuthn`

- Наследует: `Renesans\AuthStorage\AbstractDatabaseStore`
- Реализует: `Renesans\WebAuthn\ChallengeStoreInterface`

**Methods**

- `public function __construct(Renesans\Database\ConnectionInterface $connection, string $tablePrefix = '', ?Closure $clock = null)`
- `public function cleanup(?int $now = null): int`
- `public function consume(string $challenge, ?int $now = null): ?Renesans\WebAuthn\ChallengeData`
- `public function count(): int`
- `public function store(string $challenge, Renesans\WebAuthn\ChallengeData $data, int $ttl): void`

## `Renesans\AuthStorage\WebAuthn\DatabaseCredentialStore`

**final class** · namespace `Renesans\AuthStorage\WebAuthn`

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

