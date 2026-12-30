# renesans/auth-storage-oidc

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

SQL-хранилища OIDC поверх `renesans/database`, `renesans/auth-storage`, `renesans/oidc` и `renesans/jwt`: authorization state, discovery cache и JWKS cache.

## Установка

```bash
composer require renesans/auth-storage-oidc
```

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
