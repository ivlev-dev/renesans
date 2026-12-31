# renesans/auth-audit

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

Аудит аутентификации Renesans: события `AuditEvent`, действия/исходы `AuditAction`/`AuditOutcome`, `AuditTrail`, журналы `InMemoryAuditLog`/`CallableAuditLog`/`NullAuditLog`/`PsrAuditLogger`, запросы `AuditQuery` и `SensitiveDataMasker`. Вынесен из `renesans/auth`, чтобы аудит можно было переиспользовать без зависимости от остального auth-пакета.

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/auth-audit":"0.1.0"}}}'
composer require renesans/auth-audit:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

Требует `psr/log` и `psr/http-message`. `renesans/auth` подключает пакет транзитивно.

## Классы

Namespace `Renesans\Auth\Audit` (сохранён для полной обратной совместимости, миграция не требуется).

## Тесты

Пакет не содержит отдельного каталога `tests`: сценарии аудита входят в наборы `packages/auth/tests`, `packages/auth-rbac/tests`, `packages/auth-passkeys/tests` и `packages/two-factor/tests`; зависимости объявлены через `require-dev`/`autoload-dev`.
