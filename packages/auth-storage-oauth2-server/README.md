# renesans/auth-storage-oauth2-server

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

SQL-хранилища OAuth2 server поверх `renesans/database`, `renesans/auth-storage` и `renesans/oauth2-server`: клиенты, коды авторизации, access и refresh токены (включая семейства для reuse detection).

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/auth-storage-oauth2-server":"0.1.0"}}}'
composer require renesans/auth-storage-oauth2-server:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

Схему таблиц создаёт `Renesans\AuthStorage\AuthSchema` из `renesans/auth-storage`.

## Классы

Namespace `Renesans\AuthStorage\OAuth2\Server`:

- `DatabaseClientStore` — `Renesans\OAuth2\Server\Store\ClientStoreInterface`
- `DatabaseAuthorizationCodeStore` — `Renesans\OAuth2\Server\Store\AuthorizationCodeStoreInterface`
- `DatabaseAccessTokenStore` — `Renesans\OAuth2\Server\Store\AccessTokenStoreInterface` (tombstone семейства хранится служебной строкой `access-family-guard:<sha256(familyId)>` в таблице access-токенов и проверяется транзакционно с блокировкой при `save`/`revokeFamily`; служебные строки исключаются из `count`)
- `DatabaseRefreshTokenStore` — `Renesans\OAuth2\Server\Store\RefreshTokenStoreInterface` (включая атомарный `consumeByHash` через compare-and-swap и fail-closed tombstone семейства: служебная строка `refresh-family-guard:<sha256(familyId)>` в таблице refresh-токенов, транзакционная проверка при `save`/`revokeFamily`, `save` потомка отозванного семейства бросает `FamilyRevokedException`, служебные строки исключаются из `count`)

## Обратная совместимость

Регистрируются BC-алиасы старых FQCN `Renesans\AuthStorage\DatabaseClientStore`, `DatabaseAuthorizationCodeStore`, `DatabaseAccessTokenStore`, `DatabaseRefreshTokenStore` (при установленном пакете).

## Тесты

Тесты домена лежат в `packages/auth-storage/tests`.
