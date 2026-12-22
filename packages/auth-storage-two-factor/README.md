# renesans/auth-storage-two-factor

SQL-хранилища two-factor поверх `renesans/database`, `renesans/auth-storage` и `renesans/two-factor`: секреты, recovery-коды и резервации TOTP/HOTP шагов.

## Установка

```bash
composer require renesans/auth-storage-two-factor
```

Схему таблиц создаёт `Renesans\AuthStorage\AuthSchema` из `renesans/auth-storage`.

## Классы

Namespace `Renesans\AuthStorage\TwoFactor`:

- `DatabaseTwoFactorStore` — `Renesans\TwoFactor\TwoFactorStoreInterface`
- `DatabaseRecoveryCodeStore` — `Renesans\TwoFactor\RecoveryCodeStoreInterface`
- `DatabaseTimeStepStore` — `Renesans\TwoFactor\TimeStepStoreInterface`

## Обратная совместимость

Регистрируются BC-алиасы старых FQCN `Renesans\AuthStorage\DatabaseTwoFactorStore`, `DatabaseRecoveryCodeStore`, `DatabaseTimeStepStore` (при установленном пакете).

## Тесты

Тесты домена лежат в `packages/auth-storage/tests`.
