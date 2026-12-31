# renesans/auth-storage-rate-limit

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

SQL-хранилище rate limit поверх `renesans/database`, `renesans/auth-storage` и `renesans/rate-limit`: fixed window, sliding window и token bucket с optimistic CAS.

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/auth-storage-rate-limit":"0.1.0"}}}'
composer require renesans/auth-storage-rate-limit:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

Схему таблиц создаёт `Renesans\AuthStorage\AuthSchema` из `renesans/auth-storage`.

## Классы

Namespace `Renesans\AuthStorage\RateLimit`:

- `DatabaseRateLimitStore` — `Renesans\RateLimit\RateLimitStoreInterface`

`RateLimitServiceProvider` из `renesans/application-bindings` выбирает этот класс по умолчанию для SQL-хранилища, если пакет установлен.

## Обратная совместимость

Регистрируется BC-алиас старого FQCN `Renesans\AuthStorage\DatabaseRateLimitStore` (при установленном пакете).

## Тесты

Тесты домена лежат в `packages/auth-storage/tests`.
