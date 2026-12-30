# renesans/auth-storage-webauthn

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

SQL-хранилища WebAuthn поверх `renesans/database`, `renesans/auth-storage` и `renesans/webauthn`: challenges и credentials.

## Установка

```bash
composer require renesans/auth-storage-webauthn
```

Схему таблиц создаёт `Renesans\AuthStorage\AuthSchema` из `renesans/auth-storage`.

## Классы

Namespace `Renesans\AuthStorage\WebAuthn`:

- `DatabaseChallengeStore` — `Renesans\WebAuthn\ChallengeStoreInterface`
- `DatabaseCredentialStore` — `Renesans\WebAuthn\CredentialStoreInterface`

## Обратная совместимость

Регистрируются BC-алиасы старых FQCN `Renesans\AuthStorage\DatabaseChallengeStore` и `Renesans\AuthStorage\DatabaseCredentialStore` (при установленном пакете).

## Тесты

Тесты домена лежат в `packages/auth-storage/tests`.
