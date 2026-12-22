# Пакет `renesans/auth-storage-rate-limit`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\AuthStorage\RateLimit`. Публичных типов: 1.

## `Renesans\AuthStorage\RateLimit\DatabaseRateLimitStore`

**final class** · namespace `Renesans\AuthStorage\RateLimit`

- Наследует: `Renesans\AuthStorage\AbstractDatabaseStore`
- Реализует: `Renesans\RateLimit\RateLimitStoreInterface`

**Methods**

- `public function __construct(Renesans\Database\ConnectionInterface $connection, string $tablePrefix = '', ?Closure $clock = null)`
- `public function attempt(Renesans\RateLimit\RateLimitRule $rule, string $key, ?int $now = null): Renesans\RateLimit\RateLimitResult`
- `public function cleanup(?int $now = null): int`
- `public function clear(string $key): void`
- `public function count(?int $now = null): int`
- `public function peek(Renesans\RateLimit\RateLimitRule $rule, string $key, ?int $now = null): Renesans\RateLimit\RateLimitResult`

