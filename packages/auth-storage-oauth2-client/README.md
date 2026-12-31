# renesans/auth-storage-oauth2-client

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

SQL-хранилища OAuth2 client поверх `renesans/database`, `renesans/auth-storage` и `renesans/oauth2-client`: authorization state и токены по ключу.

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/auth-storage-oauth2-client":"0.1.0"}}}'
composer require renesans/auth-storage-oauth2-client:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

Схему таблиц создаёт `Renesans\AuthStorage\AuthSchema` из `renesans/auth-storage`.

## Классы

Namespace `Renesans\AuthStorage\OAuth2\Client`:

- `DatabaseAuthorizationStateStore` — `Renesans\OAuth2\Client\AuthorizationStateStoreInterface`
- `DatabaseTokenStore` — `Renesans\OAuth2\Client\TokenStoreInterface`

## Шифрование токенов at rest

`DatabaseTokenStore` требует callbacks шифрования по образцу TOTP-секретов (`DatabaseTwoFactorStore`):
`__construct(ConnectionInterface $connection, string $tablePrefix = '', ?Closure $clock = null, ?callable $encrypt = null, ?callable $decrypt = null, bool $allowPlaintext = false)`,
где callbacks имеют сигнатуру `(string $plaintext, string $aad): string` и `(string $ciphertext, string $aad): string`.
Без callbacks конструктор бросает `InvalidArgumentException` (fail-closed) — plaintext допустим только при явном
`allowPlaintext: true` для legacy/тестов. Обычно это методы `Renesans\Encryption\Encrypter::encrypt/decrypt` с ключом вне БД, например:

```php
$encrypter = Encrypter::fromSecret($appKey, 'default');
$store = new DatabaseTokenStore(
    $connection,
    'app_',
    null,
    static fn (string $plaintext, string $aad): string => $encrypter->encrypt($plaintext, $aad),
    static fn (string $ciphertext, string $aad): string => $encrypter->decrypt($ciphertext, $aad),
);
```

При заданных callbacks весь JSON токена (включая `access_token`, `refresh_token` и `raw_response`) шифруется AEAD с AAD,
привязанным к ключу записи (`token_key`), и сохраняется в формате v2:
`{"version":2,"ciphertext":"v1:<kid>:<nonce>:<ciphertext>:<tag>"}`. Перестановка строки на другой `token_key`,
неверный ключ или отсутствие `decrypt` при чтении зашифрованной записи приводят к `OAuth2ClientException` (fail-closed).
Открытый JSON прежнего формата v1 пишется только при явном opt-in `allowPlaintext: true`; в production используйте
только callbacks. `get()` понимает оба формата: старые открытые записи читаются при настроенных callbacks и при
следующем `save()` перезаписываются в зашифрованном v2; для массовой миграции достаточно пересохранить токены через
`get()`/`save()` после включения callbacks. `cleanup()` проверяет оба формата и удаляет повреждённые записи.

## Обратная совместимость

Регистрируются BC-алиасы старых FQCN `Renesans\AuthStorage\DatabaseAuthorizationStateStore` и `Renesans\AuthStorage\DatabaseTokenStore` (при установленном пакете).

## Тесты

Базовые тесты домена лежат в `packages/auth-storage/tests`, тесты шифрования формата токенов — в `packages/auth-storage-oauth2-client/tests`:

```bash
docker compose exec -T php ./vendor/bin/phpunit packages/auth-storage-oauth2-client/tests
```
