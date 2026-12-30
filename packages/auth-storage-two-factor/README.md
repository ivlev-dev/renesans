# renesans/auth-storage-two-factor

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

SQL-хранилища two-factor поверх `renesans/database`, `renesans/auth-storage` и `renesans/two-factor`: секреты, recovery-коды и резервации TOTP/HOTP шагов.

## Установка

```bash
composer require renesans/auth-storage-two-factor
```

Схему таблиц создаёт `Renesans\AuthStorage\AuthSchema` из `renesans/auth-storage`.

## Классы

Namespace `Renesans\AuthStorage\TwoFactor`:

- `DatabaseTwoFactorStore` — `Renesans\TwoFactor\TwoFactorStoreInterface`; активный и pending TOTP-секреты шифруются at rest callbacks `encrypt`/`decrypt` (AAD = `userId` + поле), без callbacks операции с секретами fail-closed (`TwoFactorException`), plaintext/base64 не пишутся
- `DatabaseRecoveryCodeStore` — `Renesans\TwoFactor\RecoveryCodeStoreInterface`
- `DatabaseTimeStepStore` — `Renesans\TwoFactor\TimeStepStoreInterface`

## Обратная совместимость

Регистрируются BC-алиасы старых FQCN `Renesans\AuthStorage\DatabaseTwoFactorStore`, `DatabaseRecoveryCodeStore`, `DatabaseTimeStepStore` (при установленном пакете).

## Тесты

Тесты домена лежат в `packages/auth-storage/tests`.
