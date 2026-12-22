# renesans/auth-storage-rate-limit

SQL-хранилище rate limit поверх `renesans/database`, `renesans/auth-storage` и `renesans/rate-limit`: fixed window, sliding window и token bucket с optimistic CAS.

## Установка

```bash
composer require renesans/auth-storage-rate-limit
```

Схему таблиц создаёт `Renesans\AuthStorage\AuthSchema` из `renesans/auth-storage`.

## Классы

Namespace `Renesans\AuthStorage\RateLimit`:

- `DatabaseRateLimitStore` — `Renesans\RateLimit\RateLimitStoreInterface`

`RateLimitServiceProvider` из `renesans/application-bindings` выбирает этот класс по умолчанию для SQL-хранилища, если пакет установлен.

## Обратная совместимость

Регистрируется BC-алиас старого FQCN `Renesans\AuthStorage\DatabaseRateLimitStore` (при установленном пакете).

## Тесты

Тесты домена лежат в `packages/auth-storage/tests`.
