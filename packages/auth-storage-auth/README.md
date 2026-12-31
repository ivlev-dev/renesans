# renesans/auth-storage-auth

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

SQL-хранилища auth-сущностей поверх `renesans/database` и `renesans/auth-storage`: API-токены, remember-me токены с tombstone reuse detection, password reset и email verification. Выделен из `renesans/auth-storage`, чтобы базовый пакет схемы не требовал `renesans/auth`.

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/auth-storage-auth":"0.1.0"}}}'
composer require renesans/auth-storage-auth:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

Схему таблиц создаёт `Renesans\AuthStorage\AuthSchema` из `renesans/auth-storage` (все таблицы создаются идемпотентно, включая этот домен). Для существующей БД выполните `AuthSchema::upgrade($connection)`: он создаст отсутствующую `auth_remember_token_consumed`, добавит `email`/`validator_hash` и уникальные индексы `user_id`; дубли `user_id` по умолчанию не удаляются (индекс не создаётся + предупреждение), для явной дедупликации передайте `deduplicateUniqueIndexes: true` (см. README `renesans/auth-storage`).

## Классы

Namespace `Renesans\AuthStorage\Auth`:

- `DatabaseApiTokenStore` — `Renesans\Auth\ApiTokenStoreInterface`
- `DatabaseRememberTokenStore` — `Renesans\Auth\RememberTokenStoreInterface`
- `DatabasePasswordResetStore` — `Renesans\Auth\PasswordResetStoreInterface`
- `DatabaseEmailVerificationStore` — `Renesans\Auth\EmailVerificationStoreInterface`

Конструкторы и семантика соответствуют прежним классам: `(ConnectionInterface $connection, string $tablePrefix = '', ?Closure $clock = null)`.

## Обратная совместимость

Пакет регистрирует BC-алиасы старых FQCN `Renesans\AuthStorage\DatabaseApiTokenStore`, `DatabaseRememberTokenStore`, `DatabasePasswordResetStore`, `DatabaseEmailVerificationStore` (файл `src/aliases.php`). Алиасы работают только при установленном пакете `renesans/auth-storage-auth`.

## Тесты

Тесты домена лежат в `packages/auth-storage/tests` (SQLite; PostgreSQL/MySQL пропускаются без сервера).
