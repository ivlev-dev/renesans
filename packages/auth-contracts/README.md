# renesans/auth-contracts

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

Низкоуровневые контракты аутентификации Renesans: `UserInterface`, `AuthException` и `AuthorizationException`. Вынесены из `renesans/auth`, чтобы `renesans/auth` и `renesans/auth-rbac` делили общие типы без циклической зависимости.

## Установка

```bash
composer require renesans/auth-contracts
```

Требует только `php: ^8.6`.

## Классы

Namespace `Renesans\Auth\Contracts`:

- `UserInterface` — контракт пользователя (`getAuthIdentifier()`, `getAuthPassword()`, `getRoles()`, `getPermissions()`, `withPassword()`);
- `AuthException` — базовое исключение аутентификации/авторизации;
- `AuthorizationException` — исключение 403 с ability и пользователем.

## Обратная совместимость

Пакет регистрирует BC-алиасы старых FQCN `Renesans\Auth\UserInterface`, `Renesans\Auth\AuthException` и `Renesans\Auth\AuthorizationException` (файл `src/aliases.php`). Существующий код может продолжать использовать старые имена; `class_exists()`/`interface_exists()` и `instanceof` для них работают.

## Тесты

`tests/ContractsAliasesTest.php` — проверка BC-алиасов, наследования исключений и реализации старого `UserInterface` новым типом.
