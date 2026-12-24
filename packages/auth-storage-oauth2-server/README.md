# renesans/auth-storage-oauth2-server

SQL-хранилища OAuth2 server поверх `renesans/database`, `renesans/auth-storage` и `renesans/oauth2-server`: клиенты, коды авторизации, access и refresh токены (включая семейства для reuse detection).

## Установка

```bash
composer require renesans/auth-storage-oauth2-server
```

Схему таблиц создаёт `Renesans\AuthStorage\AuthSchema` из `renesans/auth-storage`.

## Классы

Namespace `Renesans\AuthStorage\OAuth2\Server`:

- `DatabaseClientStore` — `Renesans\OAuth2\Server\Store\ClientStoreInterface`
- `DatabaseAuthorizationCodeStore` — `Renesans\OAuth2\Server\Store\AuthorizationCodeStoreInterface`
- `DatabaseAccessTokenStore` — `Renesans\OAuth2\Server\Store\AccessTokenStoreInterface`
- `DatabaseRefreshTokenStore` — `Renesans\OAuth2\Server\Store\RefreshTokenStoreInterface` (включая атомарный `consumeByHash` через compare-and-swap)

## Обратная совместимость

Регистрируются BC-алиасы старых FQCN `Renesans\AuthStorage\DatabaseClientStore`, `DatabaseAuthorizationCodeStore`, `DatabaseAccessTokenStore`, `DatabaseRefreshTokenStore` (при установленном пакете).

## Тесты

Тесты домена лежат в `packages/auth-storage/tests`.
