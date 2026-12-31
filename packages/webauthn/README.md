# renesans/webauthn

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

Серверная реализация WebAuthn/FIDO2/passkeys (WebAuthn Level 2/3) на PHP 8.6 без внешних библиотек: CBOR, COSE, модели, хранилища, регистрация и аутентификация.

## Возможности

- CBOR decoder/encoder: definite и indefinite lengths, целые, byte/text strings, массивы, map с целыми и строковыми ключами, теги, simple values, half/single/double floats, лимиты глубины и размера, защита от дублей ключей и некорректного UTF-8.
- COSE_Key: ES256 (`-7`), ES384 (`-35`), ES512 (`-36`), EdDSA Ed25519 (`-8`), RS256 (`-257`), RS384 (`-258`), RS512 (`-259`).
- Регистрация: attestation `none` и `packed` (self-attestation и basic с `x5c`), проверка `clientDataJSON`, `authenticatorData`, challenge, origin, rpIdHash, UP/UV, excluded credentials.
- Аутентификация/passkey login: обнаруживаемые passkeys, allowCredentials, userHandle, проверка подписи, защита от клона по signCount.
- In-memory и Redis-реализации `ChallengeStoreInterface` и `CredentialStoreInterface`.
- Строгая типизация, `strict_types=1`, PHPStan level 8.

## Установка

Требования: PHP 8.6, `ext-openssl`, `ext-sodium`. Redis-хранилища используют опциональный `renesans/redis` (`suggest`).

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/webauthn":"0.1.0"}}}'
composer require renesans/webauthn:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

PSR-4:

- `Renesans\WebAuthn\` → `packages/webauthn/src/`
- `Renesans\WebAuthn\Tests\` → `packages/webauthn/tests/`

## Быстрый старт

### Сервер

```php
<?php

declare(strict_types=1);

use Renesans\WebAuthn\InMemoryChallengeStore;
use Renesans\WebAuthn\InMemoryCredentialStore;
use Renesans\WebAuthn\WebAuthnManager;
use Renesans\WebAuthn\WebAuthnOptions;

$options = new WebAuthnOptions(
    rpId: 'example.com',
    rpName: 'Example',
    allowedOrigins: ['https://example.com', 'http://localhost:5173'],
    timeout: 60000,
    attestation: 'none',
    userVerification: 'preferred',
    residentKey: 'preferred',
);

$manager = new WebAuthnManager(
    $options,
    new InMemoryCredentialStore(),
    new InMemoryChallengeStore(),
);
```

#### Начало регистрации

```php
$registration = $manager->beginRegistration('user-42', 'alice', 'Alice', [
    /* base64url ID уже зарегистрированных credential, которые нужно исключить */
]);

header('Content-Type: application/json');
echo $registration->toJson();
```

`RegistrationOptions::toArray()` возвращает:

```php
[
    'challenge' => '<base64url>',
    'publicKey' => [
        'rp' => ['id' => 'example.com', 'name' => 'Example'],
        'user' => ['id' => '<base64url user id>', 'name' => 'alice', 'displayName' => 'Alice'],
        'challenge' => '<base64url>',
        'pubKeyCredParams' => [
            ['type' => 'public-key', 'alg' => -7],
            ['type' => 'public-key', 'alg' => -35],
            ['type' => 'public-key', 'alg' => -36],
            ['type' => 'public-key', 'alg' => -8],
            ['type' => 'public-key', 'alg' => -257],
        ],
        'timeout' => 60000,
        'attestation' => 'none',
        'authenticatorSelection' => [
            'residentKey' => 'preferred',
            'requireResidentKey' => false,
            'userVerification' => 'preferred',
        ],
        'excludeCredentials' => [
            ['type' => 'public-key', 'id' => '<base64url>'],
        ],
    ],
]
```

Также можно передать `WebAuthnUser`:

```php
$registration = $manager->beginRegistration(new WebAuthnUser('user-42', 'alice', 'Alice'));
```

#### Завершение регистрации

```php
use Renesans\WebAuthn\RegistrationResponse;

$payload = json_decode(file_get_contents('php://input'), true, 32, JSON_THROW_ON_ERROR);
$credential = $manager->finishRegistrationFromJson($payload);

$credential->credentialId;   // base64url, без padding
$credential->publicKeyCose;  // base64url от канонического CBOR COSE_Key
$credential->signCount;
$credential->aaguid;         // 32 hex-символа в нижнем регистре
$credential->transports;     // list<string>
$credential->backupEligible;
$credential->backupState;
```

Эквивалентно через объект:

```php
$credential = $manager->finishRegistration(RegistrationResponse::fromJson($json));
```

Ожидаемая форма JSON от браузера:

```json
{
  "clientDataJSON": "<base64url>",
  "attestationObject": "<base64url>",
  "transports": ["internal", "hybrid"]
}
```

`transports` опциональны. `finishRegistration()` возвращает `RegisteredCredential` (наследник `Credential`) и сохраняет его в `CredentialStoreInterface`.

#### Начало аутентификации

```php
$authentication = $manager->beginAuthentication(); // discoverable passkey, allowCredentials = []
// или для известного пользователя:
$authentication = $manager->beginAuthentication('user-42');
// или с явным списком credential ID:
$authentication = $manager->beginAuthentication(null, [$credentialIdBase64Url]);

echo $authentication->toJson();
```

`AuthenticationOptions::toArray()`:

```php
[
    'challenge' => '<base64url>',
    'publicKey' => [
        'challenge' => '<base64url>',
        'rpId' => 'example.com',
        'timeout' => 60000,
        'userVerification' => 'preferred',
        'allowCredentials' => [
            ['type' => 'public-key', 'id' => '<base64url>'],
        ],
    ],
]
```

Если `userId` передан и `allowCredentialIds === null`, сервер сам подставляет credential этого пользователя из store. Если передан и `userId`, и список, берётся пересечение со списком пользователя. Для discoverable-сценария (`userId === null`, список не передан или пуст) `allowCredentials` пуст, а в challenge сохраняется `allowCredentials = null` (разрешён любой зарегистрированный credential).

#### Завершение аутентификации

```php
$result = $manager->finishAuthenticationFromJson($payload);

$result->credential;      // Credential с обновлённым signCount/updatedAt
$result->userId;
$result->newSignCount;
$result->userVerified;
$result->backupEligible;  // из текущего authenticatorData
$result->backupState;
```

Форма JSON от браузера:

```json
{
  "clientDataJSON": "<base64url>",
  "authenticatorData": "<base64url>",
  "signature": "<base64url>",
  "credentialId": "<base64url rawId>",
  "userHandle": "<base64url или null>"
}
```

`credentialId` также принимается под именем `rawId`. Для объекта используйте `AuthenticationResponse::fromJson()` / `fromArray()` и `finishAuthentication()`.

### Браузер

```js
function b64urlToBuffer(value) {
  const base64 = value.replace(/-/g, '+').replace(/_/g, '/');
  const pad = '='.repeat((4 - (base64.length % 4)) % 4);
  return Uint8Array.from(atob(base64 + pad), (c) => c.charCodeAt(0));
}

function bufferToB64url(buffer) {
  const bytes = new Uint8Array(buffer);
  let binary = '';
  for (const byte of bytes) {
    binary += String.fromCharCode(byte);
  }
  return btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
}
```

Регистрация:

```js
const options = await fetch('/webauthn/register/begin').then((r) => r.json());
const publicKey = {
  ...options.publicKey,
  challenge: b64urlToBuffer(options.publicKey.challenge),
  user: { ...options.publicKey.user, id: b64urlToBuffer(options.publicKey.user.id) },
  excludeCredentials: options.publicKey.excludeCredentials.map((c) => ({
    ...c,
    id: b64urlToBuffer(c.id),
  })),
};

const credential = await navigator.credentials.create({ publicKey });

await fetch('/webauthn/register/finish', {
  method: 'POST',
  headers: { 'Content-Type': 'application/json' },
  body: JSON.stringify({
    clientDataJSON: bufferToB64url(credential.response.clientDataJSON),
    attestationObject: bufferToB64url(credential.response.attestationObject),
    transports: credential.response.getTransports ? credential.response.getTransports() : [],
  }),
});
```

Аутентификация:

```js
const options = await fetch('/webauthn/login/begin').then((r) => r.json());
const publicKey = {
  ...options.publicKey,
  challenge: b64urlToBuffer(options.publicKey.challenge),
  allowCredentials: options.publicKey.allowCredentials.map((c) => ({
    ...c,
    id: b64urlToBuffer(c.id),
  })),
};

const credential = await navigator.credentials.get({ publicKey });

await fetch('/webauthn/login/finish', {
  method: 'POST',
  headers: { 'Content-Type': 'application/json' },
  body: JSON.stringify({
    clientDataJSON: bufferToB64url(credential.response.clientDataJSON),
    authenticatorData: bufferToB64url(credential.response.authenticatorData),
    signature: bufferToB64url(credential.response.signature),
    credentialId: bufferToB64url(credential.rawId),
    userHandle: credential.response.userHandle
      ? bufferToB64url(credential.response.userHandle)
      : null,
  }),
});
```

## CBOR и COSE

### CborEncoder / CborDecoder

```php
use Renesans\WebAuthn\CborByteString;
use Renesans\WebAuthn\CborDecoder;
use Renesans\WebAuthn\CborEncoder;
use Renesans\WebAuthn\CborMap;
use Renesans\WebAuthn\CborTaggedValue;

$encoder = new CborEncoder();
$cbor = $encoder->encode([
    'text' => 'value',
    'bytes' => new CborByteString("\x00\xff"),
    'int_map' => new CborMap([1 => 2, 3 => -7, -1 => 1, -2 => new CborByteString("\x01\x02")]),
]);

$decoder = new CborDecoder(
    maxDepth: 64,
    maxBytes: 1048576,
    preserveTags: false,
);
$value = $decoder->decode($cbor);
```

Особенности:

- PHP-строка в `CborEncoder` кодируется как CBOR text string (проверяется UTF-8). Для byte string используйте `CborByteString`.
- PHP-массив с последовательными ключами `0..n-1` кодируется как CBOR array, ассоциативный — как CBOR map. `CborMap` принудительно кодирует map (в том числе пустой).
- `CborTaggedValue` кодирует тег. Декодер по умолчанию игнорирует теги и возвращает вложенное значение; при `preserveTags: true` возвращает `CborTaggedValue($tag, $value)`.
- `CborDecoder::decode()` требует ровно одно значение без trailing bytes. `decodeAt($data, $offset)` читает одно значение и возвращает `['value' => ..., 'offset' => ...]`.
- Поддержаны definite/indefinite массивы, map, byte/text strings (indefinite strings — только definite-чанки одного типа).
- Map: ключи только integer/text; дубликаты и коллизии `int`/numeric string отклоняются. Неподдерживаемые simple values отклоняются; `undefined` (`0xf7`) декодируется как `null`.
- Half/single/double floats декодируются; NaN/Infinity отклоняются. Encoder кодирует PHP float как double.
- `maxDepth` и `maxBytes` ограничивают вложенность и размер входа.

Исключения: `CborException` (базовое), `InvalidCborException` (наследник, malformed/truncated/превышение лимитов). Оба наследуют `WebAuthnException`.

### CoseKey

```php
use Renesans\WebAuthn\CoseKey;

$key = CoseKey::fromArray([1 => 2, 3 => -7, -1 => 1, -2 => $x, -3 => $y]);
// или:
$key = CoseKey::fromCbor($coseCbor);
$key = CoseKey::fromBase64Url($credential->publicKeyCose);

$key->alg();            // -7
$key->kty();            // 2 = EC2, 1 = OKP, 3 = RSA
$key->crv();            // 1 = P-256, 2 = P-384, 3 = P-521, 6 = Ed25519; null для RSA
$key->toArray();        // нормализованная map с int-ключами
$key->toCbor();         // канонический CBOR для хранения
$key->toBase64Url();
$key->publicKeyPem();   // SPKI PEM
$key->verify($signature, $data); // bool
```

Поддерживаемые алгоритмы и ключи:

| alg | Алгоритм | kty | crv | Формат подписи |
|---:|---|---|---|---|
| -7 | ES256 | EC2 (2) | P-256 (1) | ASN.1 DER ECDSA, SHA-256 |
| -35 | ES384 | EC2 (2) | P-384 (2) | ASN.1 DER ECDSA, SHA-384 |
| -36 | ES512 | EC2 (2) | P-521 (3) | ASN.1 DER ECDSA, SHA-512 |
| -8 | EdDSA | OKP (1) | Ed25519 (6) | 64-byte Ed25519 |
| -257 | RS256 | RSA (3) | — | PKCS#1 v1.5, SHA-256 |
| -258 | RS384 | RSA (3) | — | PKCS#1 v1.5, SHA-384 |
| -259 | RS512 | RSA (3) | — | PKCS#1 v1.5, SHA-512 |

Проверки при разборе:

- `alg` должен поддерживаться; `alg = none` и неизвестные значения отклоняются.
- `kty` и `crv` должны соответствовать алгоритму.
- EC-координаты имеют точные длины (32/48/66 байт), точка собирается как `0x04 || X || Y`, проверяется OpenSSL и принадлежность ожидаемой кривой.
- Ed25519: `x` ровно 32 байта, ключ проверяется OpenSSL.
- RSA: `n` 2048–8192 бит, нечётный; `e` нечётный, ≥ 3, не более 4 байт. Минимальный размер ключа — 2048 бит.
- COSE map может содержать дополнительные метки — они игнорируются и не попадают в `toArray()`.
- Ошибки разбора и неподдерживаемые ключи: `CoseException` (наследник `WebAuthnException`).

## Модели данных и Stores

### Credential

`Credential` — `readonly`-класс со свойствами:

| Свойство | Тип | Описание |
|---|---|---|
| `credentialId` | `string` | base64url без padding, каноническая строка |
| `userId` | `string` | строковые байты идентификатора пользователя (user handle) |
| `publicKeyCose` | `string` | base64url от CBOR-encoded COSE_Key |
| `userName` | `string` | имя пользователя на момент регистрации |
| `displayName` | `string` | отображаемое имя |
| `signCount` | `int` | счётчик подписей |
| `aaguid` | `string` | 32 hex-символа в нижнем регистре или `''` |
| `transports` | `list<string>` | транспорты аутентификатора |
| `createdAt`, `updatedAt` | `int` | Unix timestamp, секунды |
| `backupEligible`, `backupState` | `bool` | флаги BE/BS из registration authenticatorData |

`RegisteredCredential extends Credential` — возвращается после регистрации. `Credential::withSignCount($signCount, $updatedAt)` и `Credential::updated($updatedAt)` возвращают новый экземпляр.

`userId` трактуется как непрозрачные байты: в options `user.id = base64url(userId)`, а `userHandle` из браузера после base64url-декодирования сравнивается с `credential->userId` побайтно. Пустой `userId` запрещён.

`AuthenticatedCredential` (результат аутентификации): `credential` (`Credential`), `userId`, `newSignCount`, `userVerified`, `backupEligible`, `backupState`.

### CredentialStoreInterface

```php
interface CredentialStoreInterface
{
    public function save(Credential $credential): void;
    public function findByCredentialId(string $credentialId): ?Credential;
    /** @return list<Credential> */
    public function findByUserId(string $userId): array;
    public function updateSignCount(string $credentialId, int $signCount): void;
    public function delete(string $credentialId): void;
}
```

`InMemoryCredentialStore(?Closure $clock = null)` хранит credentials в памяти процесса. `updateSignCount()` обновляет `signCount` и `updatedAt`; для отсутствующего credential выбрасывает `CredentialNotFoundException`, для отрицательного значения — `InvalidArgumentException`.

### ChallengeStoreInterface и ChallengeData

```php
interface ChallengeStoreInterface
{
    public function store(string $challenge, ChallengeData $data, int $ttl): void;
    public function consume(string $challenge, ?int $now = null): ?ChallengeData;
    public function cleanup(?int $now = null): int;
}
```

`store()` сохраняет challenge с TTL в секундах; `consume()` атомарно удаляет запись и возвращает `null`, если её нет или истёк срок; `cleanup()` удаляет истёкшие записи и возвращает их количество.

`ChallengeData` содержит: `type` (`registration` | `authentication`), `userId` (`?string`), `allowCredentials` (`list<string>|null`), `rpId`, `createdAt`, `expiresAt`, `metadata` (`array<string, mixed>`) и опциональное поле `challenge` (последний параметр конструктора). При сохранении в `InMemoryChallengeStore` поле `challenge` и временные метки заполняются по ключу `$challenge`, `$ttl` и часам store; `null` в `allowCredentials` означает discoverable-режим и сохраняется как `null`, пустой список — запрет всех credential.

`InMemoryChallengeStore(?Closure $clock = null)`:

- `store()` заново вычисляет `createdAt` и `expiresAt` по своим часам и `ttl`;
- `ttl` должен быть ≥ 1, иначе `ChallengeException`;
- `consume()` проверяет `now >= expiresAt`.

Важно: если задаёте собственную `clock` в `WebAuthnOptions`, передайте ту же clock в `InMemoryChallengeStore` и `InMemoryCredentialStore`, иначе TTL и `updatedAt` будут считаться по разным часам. `clock` — замыкание `fn (): int`, возвращающее Unix timestamp в секундах. В `WebAuthnManager` challenge-запись всегда расходуется до проверки origin, type и остальных полей, поэтому повторное использование challenge после неуспешной попытки невозможно.

### Redis-хранилища

Для многопроцессного продакшена доступны `RedisChallengeStore` и `RedisCredentialStore` поверх `Renesans\Redis\RedisClient`. Оба класса принимают клиент, необязательный prefix ключей и необязательные часы `Closure(): int`.

```php
<?php

declare(strict_types=1);

use Renesans\Redis\RedisClient;
use Renesans\Redis\RedisOptions;
use Renesans\WebAuthn\RedisChallengeStore;
use Renesans\WebAuthn\RedisCredentialStore;
use Renesans\WebAuthn\WebAuthnManager;
use Renesans\WebAuthn\WebAuthnOptions;

$redis = new RedisClient(new RedisOptions(
    host: 'redis',
    port: 6379,
    database: 0,
));

$options = new WebAuthnOptions(
    rpId: 'example.com',
    rpName: 'Example',
);

$challengeStore = new RedisChallengeStore(
    $redis,
    prefix: 'renesans:webauthn:challenge:',
    clock: $options->clock,
);

$credentialStore = new RedisCredentialStore(
    $redis,
    prefix: 'renesans:webauthn:credential:',
    clock: $options->clock,
);

$manager = new WebAuthnManager($options, $credentialStore, $challengeStore);
```

Вызовы `RedisClient` выполняются внутри корутин (`Renesans\Coroutine`), как и в других Redis-пакетах фреймворка.

`RedisChallengeStore`:

- хранит `ChallengeData` в JSON (строки и metadata сериализуются с base64/типизированно, включая бинарные `userId` и metadata) под ключом `prefix + sha256(challenge)`, поэтому сам challenge не попадает в имя ключа;
- `store()` выставляет Redis TTL, равный `ttl` (до `expiresAt`), и нормализует `createdAt`/`expiresAt` по часам store;
- `consume()` атомарно выполняет `GET` + `DEL` одним Lua-скриптом: challenge нельзя использовать дважды даже при параллельных запросах; истёкшие записи возвращают `null` и удаляются;
- `cleanup(?int $now = null)` сканирует ключи своего prefix, удаляет истёкшие/повреждённые записи и возвращает количество удалённых;
- при ошибках Redis или некорректных данных выбрасывает `ChallengeException`.

`RedisCredentialStore`:

- хранит `Credential` в JSON (все поля, включая `credentialId`, `publicKeyCose`, `userId`, `userName`/`displayName`, `signCount`, `aaguid`, `transports`, backup-флаги, timestamps) без TTL;
- ключ credential — `prefix + 'id:' + credentialId`, индекс пользователя — Redis set `prefix + 'user:' + sha256(userId)`; бинарный `userId` в имя ключа не попадает;
- `save()` атомарно записывает credential и обновляет set пользователя, при смене владельца удаляет credential из старого индекса;
- `updateSignCount()` атомарно обновляет `signCount` и `updatedAt` Lua-скриптом; для отсутствующего credential выбрасывает `CredentialNotFoundException`, для отрицательного значения — `InvalidArgumentException`;
- `delete()` атомарно удаляет credential и элемент индекса пользователя;
- `findByCredentialId()` и `findByUserId()` возвращают `null`/пустой список при отсутствии записей.

Prefix можно использовать для изоляции окружений, приложений и тестов: записи с разными prefix не пересекаются.

Тесты Redis-хранилищ находятся в `packages/webauthn/tests/RedisStoresTest.php` и требуют доступный сервис `redis` (переменные `REDIS_HOST`, `REDIS_PORT`, `REDIS_PASSWORD`, `REDIS_DB`, по умолчанию БД `15`). Каждый тест использует уникальный prefix и очищает свои ключи.

## WebAuthnOptions

```php
new WebAuthnOptions(
    rpId: 'example.com',                 // обязательно, без схемы/порта/пути, нормализуется в нижний регистр
    rpName: 'Example',                   // обязательно, 1..128 байт
    allowedOrigins: null,                // по умолчанию ['https://' . rpId]
    timeout: 60000,                      // миллисекунды, 1..600000; TTL challenge = ceil(timeout / 1000) секунд
    challengeBytes: 32,                  // 16..64
    attestation: 'none',                 // 'none' | 'packed'
    userVerification: 'preferred',       // 'discouraged' | 'preferred' | 'required'
    residentKey: 'preferred',            // 'discouraged' | 'preferred' | 'required'
    clock: null,                         // ?Closure(): int
)
```

Валидация:

- `rpId`: ASCII-домен в нижнем регистре, метки 1..63 символа, длина до 253, без IP-адресов, схемы, порта, пути, подчёркиваний и пробелов. IDN нужно передавать уже в punycode (`xn--...`).
- `allowedOrigins`: непустой список. Каждый origin нормализуется: scheme/host в нижний регистр, порт по умолчанию (`:443` для https, `:80` для http) удаляется. Допускаются только `https://...` и `http://localhost`, `http://127.0.0.1`, `http://[::1]` (loopback для разработки). Path, query, fragment, userinfo запрещены. Дубликаты после нормализации удаляются.
- `attestation`, `userVerification`, `residentKey` проверяются в конструкторе; недопустимые строки дают `InvalidArgumentException`.
- Нарушение любого условия — `InvalidArgumentException`.

Origin из `clientDataJSON` нормализуется так же и сравнивается с `allowedOrigins` строгим точным совпадением. `crossOrigin: true` отклоняется.

## Security и Attestation

### Регистрация

1. Декодируется `clientDataJSON` (лимит 64 KiB, JSON-объект), из него извлекается challenge; challenge ищется в store и расходуется до проверки origin/type.
2. Проверяются `type = webauthn.create`, origin ∈ `allowedOrigins`, `crossOrigin = false`.
3. `attestationObject` (CBOR map, лимит 1 MiB) декодируется, извлекаются `fmt`, `attStmt`, `authData`.
4. `authenticatorData`: длина ≥ 37, `rpIdHash = SHA-256(rpId)` (constant-time), UP обязателен, UV обязателен при `userVerification = required`, AT обязателен. Разбираются AAGUID (16), credentialId (1..1023), COSE public key, опциональные extensions при флаге ED.
5. Проверяется attestation:
   - `none`: `attStmt` должен быть пуст; иначе `UnsupportedAttestationException`.
   - `packed`: обязательны `alg` и `sig`; `ecdaaKeyId` и неподдерживаемые `alg` отклоняются.
     - Self-attestation (нет `x5c`): `alg` совпадает с `alg` credential-ключа, подпись проверяется credential-ключом над `authData || SHA-256(clientDataJSON)`.
     - Basic (`x5c`): непустой список DER-сертификатов; leaf-сертификат парсится как X.509, его публичным ключом проверяется подпись над `authData || SHA-256(clientDataJSON)`. Для EdDSA с `x5c` attestation не поддерживается.
   - Любой другой `fmt`: `UnsupportedAttestationException`.
6. Credential не должен быть в списке excluded и не должен уже существовать в store; сохраняется с начальным `signCount`.
7. Возвращается `RegisteredCredential`.

#### Валидация цепочки x5c

Пакет не содержит встроенного trust store и не проверяет цепочку сертификатов `x5c` по умолчанию. При создании менеджера можно передать callback:

```php
$manager = new WebAuthnManager(
    $options,
    $credentialStore,
    $challengeStore,
    static function (array $certificatesPem, array $attStmt): bool {
        // $certificatesPem — PEM-сертификаты в порядке x5c, начиная с leaf
        // $attStmt — декодированный attStmt (alg, sig, x5c как raw DER bytes)
        return validateAttestationChain($certificatesPem, $attStmt);
    },
);
```

- Callback вызывается после успешной проверки подписи leaf-сертификатом и до сохранения credential.
- `true` — цепочка принята, `false` — `UnsupportedAttestationException`.
- Исключение из callback пробрасывается вызывающему коду.
- Без callback `x5c` (basic attestation) отклоняется с `UnsupportedAttestationException` (fail-closed). Явный opt-in только для локальной отладки: `WebAuthnOptions(..., allowUnverifiedX5c: true)`; в production используйте callback проверки цепочки/доверия.
- `RedisChallengeStore::consume()` использует Lua `GET` + `DEL`, поэтому не требует Redis ≥ 6.2; `RedisCredentialStore::saveIfAbsent()` резервирует credential атомарно и предотвращает гонку дубликата регистрации.
- `userVerification: 'preferred'` по спецификации допускает UP-only вход; результат содержит `AuthenticatedCredential::$userVerified`. Для логина/чувствительных операций задавайте `userVerification: 'required'` и проверяйте флаг.

### Аутентификация

1. `clientDataJSON` парсится, challenge расходуется, затем проверяются `type = webauthn.get`, origin, `crossOrigin = false`.
2. `authenticatorData` обязан быть без AT; проверяются rpIdHash, UP, UV (если требуется), опциональные extensions.
3. Credential ищется по `credentialId` (rawId). Если в challenge был задан `allowCredentials`, ID должен входить в список.
4. `userHandle`, если передан, сравнивается с `credential->userId`; при challenge с `userId` credential обязан принадлежать этому пользователю. Сравнение через `hash_equals()`.
5. Подпись проверяется через `CoseKey::verify()` над `authenticatorData || SHA-256(clientDataJSON)`.
6. `signCount`:
   - `stored > 0` и `new <= stored` → `CredentialCloneDetectedException`, store не изменяется;
   - `stored == 0` и `new == 0` → допустимо для passkeys, обновление не требуется;
   - `new > stored` → `updateSignCount()`, возвращается credential с новым `signCount` и `updatedAt`.
7. Возвращается `AuthenticatedCredential`.

### Прочие меры

- Challenge генерируется через `random_bytes(challengeBytes)` и сравнивается побайтно через `hash_equals()`.
- Base64url строгий: алфавит `A-Za-z0-9_-`, без padding; credential/excluded/allow ID должны быть каноническими (повторное кодирование совпадает со входом).
- `attestationObject` ограничен 1 MiB на CBOR-уровне; `clientDataJSON` — 64 KiB; закодированные поля ответа ограничены до декодирования.
- В `clientDataJSON` `crossOrigin` должен быть boolean (если присутствует), `tokenBinding` (если присутствует) проверяется на структуру `{status: string}` и не используется.
- `CoseKey` не принимает `alg = none`, неподдерживаемые алгоритмы, несовпадающие кривые, точки вне кривой, слишком короткие/длинные координаты и RSA-ключи меньше 2048 бит.
- `InMemory*` хранилища не подходят для многопроцессного продакшена: реализуйте интерфейсы поверх БД/Redis с атомарным `consume()`.

## Исключения

Все исключения наследуют `Renesans\WebAuthn\WebAuthnException extends RuntimeException`.

```text
WebAuthnException
├── RegistrationException
│   └── UnsupportedAttestationException
├── AuthenticationException
│   ├── CredentialNotFoundException
│   └── SignCountException
│       └── CredentialCloneDetectedException
├── InvalidClientDataException
├── InvalidAuthenticatorDataException
├── ChallengeException
├── CborException
│   └── InvalidCborException
└── CoseException
```

Где выбрасываются:

- `InvalidClientDataException`: неверный base64/JSON, отсутствующие поля, `type`, `origin`, `crossOrigin`, недопустимый `challenge` в clientData.
- `ChallengeException`: неизвестный/истёкший/повторно использованный challenge, несовпадение типа или rpId, ошибка хранилища challenge.
- `InvalidAuthenticatorDataException`: короткие/битые данные, отсутствие AT (регистрация) или наличие AT (аутентификация), неверный rpIdHash, отсутствие UP/UV, ошибки CBOR внутри authData, невалидный credential public key.
- `UnsupportedAttestationException`: неподдерживаемый `fmt`/`alg`, непустой `attStmt` у `none`, неверная подпись attestation, отклонённая цепочка x5c, ECDAA.
- `RegistrationException`: битый CBOR attestationObject, отсутствующие поля, уже зарегистрированный или исключённый credential, ошибки входного JSON/размера.
- `AuthenticationException`: битый base64/JSON ответа, ошибки подписи, несовпадение userHandle/пользователя, невалидный сохранённый ключ.
- `CredentialNotFoundException`: credential не найден или не входит в `allowCredentials`.
- `CredentialCloneDetectedException`: `signCount` не увеличился при сохранённом значении > 0.
- `InvalidCborException`: malformed/truncated CBOR, дубликаты ключей, превышение `maxDepth`/`maxBytes`, неподдерживаемые значения.
- `CborException`: базовый класс CBOR-исключений и ошибки конфигурации/кодирования (например, невалидный UTF-8 или non-finite float).
- `CoseException`: ошибки разбора/валидации COSE_Key и base64url.

`InvalidArgumentException` (стандартное SPL-исключение) используется для ошибок конфигурации: невалидные `WebAuthnOptions`, `ChallengeData`, `Credential`, `RegistrationResponse`/`AuthenticationResponse` в конструкторах, `allowCredentialIds` в `beginRegistration`, отрицательный `signCount` в `InMemoryCredentialStore`.

## Тесты

```bash
docker compose exec -T php ./vendor/bin/phpunit packages/webauthn/tests
docker compose exec -T php ./vendor/bin/phpstan analyse --memory-limit=1G packages/webauthn
```

Покрытие: CBOR (integers, bytes/text, arrays, maps, tags, indefinite lengths, floats, simple values, malformed/truncated, дубликаты ключей, лимиты глубины/размера/байт), COSE (ES256/ES384/ES512/EdDSA/RS256/RS384/RS512, round-trip, verify, невалидные ключи и точки, alg=none/неизвестные alg), регистрация (`none`, `packed` self для всех алгоритмов, `packed` basic x5c с callback, wrong challenge/origin/rpIdHash/UP/UV, excluded/duplicate credential, неподдерживаемые форматы/алгоритмы, replay, malformed CBOR/clientData, одноразовость challenge), аутентификация (все алгоритмы, wrong signature/challenge/origin/rpIdHash/type, credential not found, allowCredentials, discoverable login, userHandle mismatch, clone signCount, signCount 0 для passkey, UV required, extensions, JSON-фабрики), stores (TTL, cleanup, consume, CRUD, immutable helpers), Redis stores (store/consume one-time, истёкшие и неизвестные challenge, cleanup, round-trip всех полей, несколько пользователей, перезапись и переиндексация, prefix-изоляция), валидация options.

## Ограничения

- Attestation: только `none` и `packed` (self и basic x5c). Форматы `tpm`, `android-key`, `android-safetynet`, `apple`, `fido-u2f`, `windows` не поддерживаются и дают `UnsupportedAttestationException`.
- Цепочка x5c без пользовательского callback отклоняется (fail-closed); встроенного доверенного хранилища нет. Явный opt-in — `allowUnverifiedX5c: true` (только dev/тесты).
- `rpId` не выполняет IDN-преобразование: используйте punycode.
- Аутентификатор может вернуть `signCount`, не увеличивающийся между входами; при `stored > 0` такой ответ трактуется как возможный клон и отклоняется. Нулевые счётчики (`stored == 0`, `new == 0`) разрешены для passkeys.
- `tokenBinding` проверяется только структурно; `extensions` в authenticatorData декодируются и проверяются как CBOR map, но не интерпретируются.
- `WebAuthnManager` не управляет сессиями/пользователями: привязка challenge к `userId` и выдача данных пользователя остаются ответственностью приложения.
