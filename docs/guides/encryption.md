# Шифрование AEAD, ротация ключей и секреты

Пакет: [`renesans/encryption`](https://github.com/ivlev-dev/renesans/blob/main/packages/encryption/README.md). Пространство имён
`Renesans\Encryption`.

## Быстрый старт

```php
<?php

declare(strict_types=1);

use Renesans\Encryption\Encrypter;
use Renesans\Encryption\Key;

$encrypter = Encrypter::fromSecret('app-secret', 'k1');

$payload = $encrypter->encrypt('secret data', 'tenant:42');
$plain = $encrypter->decrypt($payload, 'tenant:42');
```

Алгоритм — `XChaCha20-Poly1305` через `ext-sodium` (ключ 32 байта, nonce 24 байта, tag 16 байт).
Envelope: `v1:<kid>:<nonce_b64url>:<ciphertext_b64url>:<tag_b64url>`. Optional AAD (`$aad`)
участвует в аутентификации: любое изменение nonce/ciphertext/tag/AAD/ключа даёт
`DecryptionException`. `Key::derive($secret, $salt, KeyDerivation $derivation = KeyDerivation::V2)`,
`Key::fromBytes()`, `Key::fromBase64()`, `Key::fromHex()`. Есть `encryptPayload()`/`decryptPayload()` и
value object `EncryptedPayload` (`kid`, `nonce`, `ciphertext`, `tag`, `version`; `toString()`/`fromString()`,
`toArray()`/`fromArray()`).

## HKDF и миграция legacy-ключей

> **Breaking:** вывод ключей через HKDF изменён: `Key::derive($secret, $salt)` теперь передаёт
> `$salt` в параметр `salt` (`hash_hkdf('sha256', $secret, 32, 'renesans-encryption-v1', $salt)`).
> Для `Key::derive($secret)` и `Encrypter::fromSecret($secret, $kid)` с пустой солью вывод прежний,
> но для `Encrypter::fromSecret()`/`Key::derive()` с непустой солью и для **любого**
> `KeyRing::fromSecrets()` (фактическая соль `$salt . ':' . $kid`, включая `$salt = ''`) старые
> шифротексты по умолчанию не расшифровываются.

Для чтения и перешифровки старых данных:

```php
use Renesans\Encryption\Key;
use Renesans\Encryption\KeyDerivation;
use Renesans\Encryption\KeyRingMigrator;

$legacyKey = Key::deriveLegacy($secret, $salt); // V1: salt в info
$legacyEncrypter = \Renesans\Encryption\Encrypter::fromSecret($secret, $kid, $salt, KeyDerivation::V1Legacy);
$migrator = KeyRingMigrator::fromSecrets($secrets, $currentKid, $salt);
$plain = $migrator->decrypt($oldPayload, $aad);     // current V2, fallback на legacy V1
$newPayload = $migrator->reencrypt($oldPayload, $aad); // перешифровка текущим ключом
```

`KeyRing::fromLegacySecrets()`/`Key::deriveLegacy()`/`KeyDerivation::V1Legacy` — только для миграции;
новый код должен использовать значения по умолчанию (`V2`). После перешифровки всех записей
legacy-фолбэк можно убрать.

## Ротация ключей

```php
use Renesans\Encryption\Key;
use Renesans\Encryption\KeyRing;

$ring = new KeyRing([
    'k1' => Key::derive('old-secret'),
    'k2' => Key::derive('new-secret'),
], 'k1');

$oldPayload = $ring->encrypt('data', 'aad');

$ring->setCurrent('k2');
$newPayload = $ring->reencrypt($oldPayload, 'aad');
$plain = $ring->decrypt($oldPayload, 'aad');

$ring->rotate('k3', Key::derive('next-secret'));
$ring->remove('k1');
```

`KeyRing` методы: `encrypt()`, `decrypt()`, `encryptPayload()`, `decryptPayload()`,
`reencrypt()`, `reencryptPayload()`, `encryptWithKeyId()`, `setCurrent()`, `rotate()`, `add()`,
`remove()`, `has()`, `key()`, `kids()`, `currentKid()`, `KeyRing::fromSecrets(array $secrets,
string $currentKid, string $salt = '', KeyDerivation $derivation = KeyDerivation::V2)` (HKDF;
`fromLegacySecrets()` — прежний вывод для миграции). Текущий ключ удалить нельзя; payload с
неизвестным `kid` даёт `KeyNotFoundException`.

## Секреты

`SecretsInterface`: `get(string $name, ?string $default = null): ?string`, `has(string $name): bool`.

- `ArraySecrets(array $values)` — в памяти.
- `EnvSecrets(string $prefix = '')` — `getenv()` с fallback на `$_ENV`; значения не логируются.
- `CompositeSecrets(SecretsInterface ...$providers)` — первый вернувший не-`null`.
- `CachedSecrets(SecretsInterface $inner)` — кеш в памяти до `clear()`.
- `JsonFileSecrets(string $path, ?Encrypter $encrypter = null, string $encryptedPrefix = 'enc:')` —
  JSON-объект `name => string`; значения с `enc:` расшифровываются `Encrypter`; `reload()` сбрасывает
  кеш. Все ошибки чтения/JSON/типов/расшифровки (включая `DecryptionException`/`KeyNotFoundException`)
  оборачиваются в `SecretsException` с `previous`; symlink-файл отклоняется.

```php
use Renesans\Encryption\CompositeSecrets;
use Renesans\Encryption\EnvSecrets;
use Renesans\Encryption\JsonFileSecrets;

$secrets = new CompositeSecrets(
    new EnvSecrets('APP_'),
    new JsonFileSecrets('/etc/app/secrets.json', $encrypter),
);
$dbPassword = $secrets->get('DB_PASSWORD');
```

## Применение в production

- Храните ключи вне репозитория (`EnvSecrets`, `JsonFileSecrets` с `enc:` или внешний KMS/секрет-стор).
- Ротируйте ключи через `KeyRing::rotate()` + `reencrypt()`; удаляйте старый ключ только после
  перешифровки данных, которые им зашифрованы.
- Используйте AAD для привязки шифртекста к контексту (tenant, пользователь, поле).
- `LogTransport` и логгер не должны печатать секреты; `Logger` маскирует ключи `password`, `token`,
  `secret`, `authorization` и др.

## Ограничения

- Пакет не является KMS: не управляет ключами/HSM, не выполняет ротацию автоматически и не хранит
  историю ключей между процессами.
- Потеря ключа/секрета означает невозможность расшифровки; резервное копирование ключей — задача
  приложения/инфраструктуры.
- `JsonFileSecrets` читает файл целиком в память и не следит за его изменениями автоматически
  (вызывайте `reload()`).
- `EncryptedPayload::fromString()` проверяет версию/длины/base64url, но не аутентифицирует данные до
  `decrypt()`.
- Нет шифрования потоков/больших файлов и асимметричного шифрования — для файлов используйте
  отдельные механизмы/S3 SSE.

## Исключения

`EncryptionException` (базовое), `DecryptionException`, `InvalidKeyException`,
`KeyNotFoundException`, `SecretsException`.

## Тесты

```bash
docker compose exec -T php ./vendor/bin/phpunit packages/encryption/tests
docker compose exec -T php ./vendor/bin/phpstan analyse --memory-limit=1G packages/encryption
```
