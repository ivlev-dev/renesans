# Renesans Encryption

Шифрование AEAD (`XChaCha20-Poly1305` через ext-sodium), ротация ключей по `kid`, управление секретами.

## Алгоритм и формат payload

- Алгоритм: `Algorithm::XChaCha20Poly1305` (`sodium_crypto_aead_xchacha20poly1305_ietf_*`).
- Ключ: 32 байта, nonce: 24 байта (`random_bytes`), tag: 16 байт.
- Envelope: `v1:<kid>:<nonce_b64url>:<ciphertext_b64url>:<tag_b64url>`.
- AAD (`$aad`) необязателен; при расшифровке должен совпадать. Любое изменение nonce, ciphertext, tag, AAD или ключа приводит к `DecryptionException`.

```php
use Renesans\Encryption\Encrypter;
use Renesans\Encryption\Key;

$encrypter = Encrypter::fromSecret('app-secret', 'k1');

$payload = $encrypter->encrypt('secret data', 'tenant:42');
$plain = $encrypter->decrypt($payload, 'tenant:42');

$key = Key::derive('app-secret', 'salt');
$key = Key::fromBytes(random_bytes(32));
$key = Key::fromBase64(base64_encode(random_bytes(32)));
$key = Key::fromHex(bin2hex(random_bytes(32)));
```

`Encrypter` также предоставляет `encryptPayload()` / `decryptPayload()` для работы с `EncryptedPayload`.

## EncryptedPayload

`EncryptedPayload` — value object (`kid`, `nonce`, `ciphertext`, `tag`, `version`).

- `toString()` / `fromString(string)` — envelope-строка.
- `toArray()` / `fromArray(array)` — массивы с base64url-полями.
- Конструктор и `fromString()` проверяют версию, `kid`, длину nonce/tag и base64url-кодирование.

## KeyRing и ротация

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
$ring->decrypt($oldPayload, 'aad');

$ring->rotate('k3', Key::derive('next-secret'));
$ring->remove('k1');
```

Методы:

- `encrypt()`, `decrypt()`, `encryptPayload()`, `decryptPayload()`, `reencrypt()`, `reencryptPayload()`.
- `encryptWithKeyId(string $kid, string $plaintext, string $aad = '')`.
- `setCurrent()`, `rotate()`, `add()`, `remove()`, `has()`, `key()`, `kids()`, `currentKid()`.
- `KeyRing::fromSecrets(array<string, string> $secrets, string $currentKid, string $salt = '')` — вывод ключей через HKDF.
- Удалить текущий ключ нельзя; расшифровка payload с отсутствующим `kid` бросает `KeyNotFoundException`.

## Секреты

Интерфейс `SecretsInterface`: `get(string $name, ?string $default = null): ?string`, `has(string $name): bool`.

- `ArraySecrets(array $values)` — значения в памяти.
- `EnvSecrets(string $prefix = '')` — `getenv()` с fallback на `$_ENV`, значения не логируются.
- `CompositeSecrets(SecretsInterface ...$providers)` — первый провайдер, вернувший не-null (включая пустую строку).
- `CachedSecrets(SecretsInterface $inner)` — кеш в памяти до `clear()`.
- `JsonFileSecrets(string $path, ?Encrypter $encrypter = null, string $encryptedPrefix = 'enc:')` — JSON-объект `name => string`; значения с префиксом `enc:` расшифровываются `Encrypter`. Метод `reload()` сбрасывает кеш. Ошибки чтения/JSON/типов/расшифровки — `SecretsException`.

```php
$secrets = new CompositeSecrets(
    new EnvSecrets('APP_'),
    new JsonFileSecrets('/etc/app/secrets.json', $encrypter),
);
$dbPassword = $secrets->get('DB_PASSWORD');
```

## Исключения

`EncryptionException` (базовое), `DecryptionException`, `InvalidKeyException`, `KeyNotFoundException`, `SecretsException`.
