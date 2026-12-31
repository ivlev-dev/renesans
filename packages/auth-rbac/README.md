# renesans/auth-rbac

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

Авторизация и RBAC Renesans: `Gate` с abilities/политиками, роли и права с иерархией и wildcard-матчингом, in-memory и SQL-реестры, схема таблиц. Вынесен из `renesans/auth`, чтобы домен авторизации можно было устанавливать и использовать отдельно.

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/auth-rbac":"0.1.0"}}}'
composer require renesans/auth-rbac:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

Требует `renesans/auth-contracts` (общие `UserInterface`, `AuthException`, `AuthorizationException`) и `renesans/auth-audit` (аудит мутаций). `renesans/auth` подключает пакет транзитивно.

## Классы

Namespace `Renesans\Auth\Rbac` (сохранён для полной BC существующих импортов):

- `Gate` — abilities, политики, `allows()`, `allowsWithPermissions()`, `allowsRole()`, `allowsPermission()`, `authorize()`, интеграция с `AccessControl`;
- `AccessControl` — эффективные роли/права с кэшем и инвалидацией;
- `AccessControlRegistryInterface`, `MutableAccessControlRegistryInterface`, `RevisionAwareAccessControlRegistryInterface`;
- `InMemoryAccessControlRegistry` — in-memory реестр с конфигом, иерархией, wildcard и аудитом;
- `DatabaseAccessControlRegistry` — SQL-реестр (SQLite/PostgreSQL/MySQL) с транзакционными мутациями и аудитом;
- `RbacSqlExecutorInterface`, `ConnectionAccessControlExecutor` — адаптер duck-typed соединения к SQL-исполнителю;
- `PermissionMatcher` — wildcard-матчинг прав (`*`, `posts.*`, ...);
- `RbacSchema` — DDL-схема RBAC-таблиц с префиксом.

## Обратная совместимость

- Namespace `Renesans\Auth\Rbac\*` сохранён: старые FQCN работают без изменений при установленном пакете.
- `Gate` переехал в `Renesans\Auth\Rbac\Gate`; старый FQCN `Renesans\Auth\Gate` зарегистрирован BC-алиасом в `src/aliases.php`.
- `Renesans\Auth\UserInterface`, `Renesans\Auth\AuthException`, `Renesans\Auth\AuthorizationException` предоставляются BC-алиасами `renesans/auth-contracts`.
- `renesans/auth` требует `renesans/auth-rbac` и `renesans/auth-contracts`, поэтому существующие приложения получают все старые имена транзитивно.

## Тесты

- `tests/RbacTest.php` — Gate, `AccessControl`, реестры, кэш, wildcard, циклы, аудит;
- `tests/RbacSchemaTest.php` — DDL для SQLite/PostgreSQL/MySQL, префиксы и валидация;
- `tests/RbacDatabaseRegistryTest.php` — CRUD, иерархия, импликации, назначения ролей и SQLite-интеграция;
- `tests/BcAliasesTest.php` — BC-алиасы `Renesans\Auth\Gate`, `UserInterface`, исключений и старых RBAC FQCN.
