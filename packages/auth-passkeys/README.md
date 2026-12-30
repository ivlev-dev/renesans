# renesans/auth-passkeys

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

Passkey/WebAuthn-аутентификация для `renesans/auth`: `PasskeyLoginService` (регистрация и вход по passkey, remember-me, аудит) и наследник `PasskeyAuthenticator`. Вынесен из `renesans/auth`, чтобы базовый auth-пакет не требовал `renesans/webauthn`.

## Установка

```bash
composer require renesans/auth-passkeys
```

Требует `renesans/auth`, `renesans/auth-audit`, `renesans/webauthn` и `psr/http-message`.

## Классы

Namespace `Renesans\Auth\Passkeys`:

- `PasskeyLoginService`
- `PasskeyAuthenticator`
- `PasskeyAuthenticationResult`
- `PasskeyException`

## Обратная совместимость

Пакет регистрирует BC-алиасы старых FQCN `Renesans\Auth\PasskeyLoginService`, `Renesans\Auth\PasskeyAuthenticator`, `Renesans\Auth\PasskeyAuthenticationResult`, `Renesans\Auth\PasskeyException` (файл `src/aliases.php`, при установленном пакете). Skeleton использует старые имена и требует `renesans/auth-passkeys`.

## Тесты

`packages/auth-passkeys/tests/PasskeyWebAuthnTest.php` — сценарии регистрации, аутентификации, removePasskey и аудита.
