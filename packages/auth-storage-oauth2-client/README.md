# renesans/auth-storage-oauth2-client

SQL-хранилища OAuth2 client поверх `renesans/database`, `renesans/auth-storage` и `renesans/oauth2-client`: authorization state и токены по ключу.

## Установка

```bash
composer require renesans/auth-storage-oauth2-client
```

Схему таблиц создаёт `Renesans\AuthStorage\AuthSchema` из `renesans/auth-storage`.

## Классы

Namespace `Renesans\AuthStorage\OAuth2\Client`:

- `DatabaseAuthorizationStateStore` — `Renesans\OAuth2\Client\AuthorizationStateStoreInterface`
- `DatabaseTokenStore` — `Renesans\OAuth2\Client\TokenStoreInterface`

## Обратная совместимость

Регистрируются BC-алиасы старых FQCN `Renesans\AuthStorage\DatabaseAuthorizationStateStore` и `Renesans\AuthStorage\DatabaseTokenStore` (при установленном пакете).

## Тесты

Тесты домена лежат в `packages/auth-storage/tests`.
