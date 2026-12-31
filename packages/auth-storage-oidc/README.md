# renesans/auth-storage-oidc

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

SQL-хранилища OIDC поверх `renesans/database`, `renesans/auth-storage`, `renesans/oidc` и `renesans/jwt`: authorization state, discovery cache и JWKS cache.

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/auth-storage-oidc":"0.1.0"}}}'
composer require renesans/auth-storage-oidc:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

Схему таблиц создаёт `Renesans\AuthStorage\AuthSchema` из `renesans/auth-storage`.

## Классы

Namespace `Renesans\AuthStorage\Oidc`:

- `DatabaseOidcAuthorizationStateStore` — `Renesans\Oidc\Client\OidcAuthorizationStateStoreInterface`
- `DatabaseDiscoveryCache` — `Renesans\Oidc\Client\DiscoveryCacheInterface`
- `DatabaseJwksCache` — `Renesans\Oidc\Client\JwksCacheInterface`

## Обратная совместимость

Регистрируются BC-алиасы старых FQCN `Renesans\AuthStorage\DatabaseOidcAuthorizationStateStore`, `DatabaseDiscoveryCache`, `DatabaseJwksCache` (при установленном пакете).

## Тесты

Тесты домена лежат в `packages/auth-storage/tests`.
