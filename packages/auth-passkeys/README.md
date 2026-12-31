# renesans/auth-passkeys

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

Passkey/WebAuthn-аутентификация для `renesans/auth`: `PasskeyLoginService` (регистрация и вход по passkey, remember-me, аудит) и наследник `PasskeyAuthenticator`. Вынесен из `renesans/auth`, чтобы базовый auth-пакет не требовал `renesans/webauthn`.

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/auth-passkeys":"0.1.0"}}}'
composer require renesans/auth-passkeys:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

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
