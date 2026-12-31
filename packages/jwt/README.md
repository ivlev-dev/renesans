# renesans/jwt

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

JWT/JWS (RFC 7515/7519): выпуск и строгая проверка подписанных токенов, наборы ключей, импорт JWKS, валидация claims и отзыв токенов.

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/jwt":"0.1.0"}}}'
composer require renesans/jwt:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

Требования: PHP 8.6, `ext-openssl`, `ext-sodium`.

## Быстрый старт

```php
<?php

declare(strict_types=1);

use Renesans\Jwt\JwtManager;
use Renesans\Jwt\JwtOptions;
use Renesans\Jwt\Key\HmacKey;

$manager = new JwtManager(
    new HmacKey('0123456789abcdef0123456789abcdef', 'main'),
    new JwtOptions(
        leeway: 30,
        issuer: 'https://auth.example.com',
        audience: 'https://api.example.com',
        requiredClaims: ['sub', 'jti'],
        clock: static fn(): int => time(),
    ),
);

$token = $manager->issue([
    'sub' => 'user-1',
    'jti' => 'token-1',
    'exp' => time() + 3600,
], algorithm: 'HS512');

$jwt = $manager->validate($token);

echo $jwt->getSubject();          // user-1
echo $jwt->getId();               // token-1
echo $jwt->getClaim('sub');       // user-1
echo $jwt->getClaim('missing', 0); // 0
```

`issue()` (`encode()` — алиас) автоматически добавляет `iat`, если он не передан явно, не перезаписывает `exp`/`nbf`/`iat` и пишет в заголовок `alg`, `typ` (по умолчанию `JWT`, можно отключить через `typ: null`) и `kid`. JSON кодируется с `JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE`, base64url — без padding.

`validate()` возвращает `Jwt` (`getHeader()`, `getClaims()`/`getPayload()`, `getClaim()`, `hasClaim()`, `getSubject()`, `getIssuer()`, `getAudience()`, `getExpiration()`, `getNotBefore()`, `getIssuedAt()`, `getId()`, `getAlgorithm()`, `getKeyId()`, `getSignature()`, `raw()`/`getToken()`).

`decodeUnverified(string $token)` помечен `@deprecated` и разбирает токен **без проверки подписи и claims** — использовать только для диагностики и никогда для авторизации; в новом коде применяйте `validate()`.

## Алгоритмы и ключи

`Renesans\Jwt\Algorithm` — enum: `HS256`, `HS384`, `HS512`, `RS256`, `RS384`, `RS512`, `ES256`, `ES384`, `ES512`, `EdDSA`. Методы: `isHmac()`, `isRsa()`, `isEcdsa()`, `isEdDsa()`, `isAsymmetric()`, `opensslAlgorithm()`, `hashAlgorithm()`, `keyType()` (`oct`/`RSA`/`EC`/`OKP`), `ecdsaSignatureLength()` (64/96/132), `ecdsaPartLength()`, `curve()`, `opensslCurve()`.

Ключи (`Renesans\Jwt\Key`):

- `HmacKey(string $secret, ?string $kid = null, ?Algorithm $algorithm = null)` — только `HS*`; пустой секрет и PEM-ключ отклоняются. Минимальная длина секрета: 32 байта для HS256 (и ключа без закреплённого алгоритма), 48 байт для HS384, 64 байта для HS512; более короткие ключи отклоняются при создании (`JwtException`), а ключ без закреплённого алгоритма не может использоваться с алгоритмом, для которого его длины недостаточно.
- `RsaKey(OpenSSLAsymmetricKey|string $key, ?string $kid = null, ?Algorithm $algorithm = null)` — приватный или публичный PEM/ключ OpenSSL, только `RS*`.
- `EcKey(OpenSSLAsymmetricKey|string $key, ?string $kid = null, ?Algorithm $algorithm = null, ?string $curve = null)` — только `ES*` и строго соответствующая кривая (`P-256`/`P-384`/`P-521`).
- `EdDsaKey(OpenSSLAsymmetricKey|string $key, ?string $kid = null, ?Algorithm $algorithm = null)` — сырые ключи sodium (64 байта secret, 32 байта public), PEM/OpenSSL Ed25519, а также `fromSeed()`, `fromKeyPair()`, `fromPublic()`, `fromPem()`.
- `KeySet` реализует `KeyResolverInterface::resolve(?string $kid, string $alg): KeyInterface`: ищет ключ по `kid`, проверяет совместимость типа/кривой/закреплённого `alg` с требуемым алгоритмом; без `kid` допустим только единственный подходящий ключ. Отсутствие, неоднозначность или несовместимый тип — `KeyNotFoundException` (защита от algorithm confusion).
- `JwkSet::fromJson(string)`, `JwkSet::fromArray(array)`, `JwkSet::fromJwks(string|array)`, `KeySet::fromJwks(string|array)` — импорт JWKS для `kty=RSA` (`n`, `e`, опционально приватные `d`, `p`, `q`, `dp`, `dq`, `qi`), `kty=EC` (`crv` P-256/P-384/P-521, `x`, `y`, опционально `d`), `kty=OKP` (`crv=Ed25519`, `x`, опционально `d` — 32-байтовый seed). Проверяются `kid`, `use` (`sig`), `alg` (должен быть известен и совместим с `kty`), длина координат и соответствие `x` seed'у. Приватный RSA JWK требует CRT-параметры.

```php
use Renesans\Jwt\JwtManager;
use Renesans\Jwt\Key\KeySet;
use Renesans\Jwt\Key\RsaKey;

$issuer = new JwtManager(new RsaKey($privatePem, 'rsa-1'));
$token = $issuer->issue(['sub' => 'user-1', 'exp' => time() + 300], algorithm: 'RS256');

$verifier = new JwtManager(KeySet::fromJwks($jwksJson));
$jwt = $verifier->validate($token);
```

Подписи: HMAC — `hash_hmac` + `hash_equals`; RSA — PKCS#1 v1.5 через `openssl_sign`/`openssl_verify`; ECDSA — DER конвертируется в JOSE raw `R||S` фиксированной длины (64/96/132) и обратно со строгим разбором DER; EdDSA — `sodium_crypto_sign_detached`/`verify_detached`.

## Валидация claims

`JwtOptions` (readonly): `leeway` (секунды, по умолчанию 0), `issuer`, `audience`, `requiredClaims`, `algorithm` (алгоритм по умолчанию для `issue`; если задан, `validate()` отклоняет токены с другим `alg`), `typ` (по умолчанию `JWT`; если не `null`, `validate()` требует совпадения заголовка `typ` без учёта регистра), `clock` (`?Closure`, `callable(): int`; для удобства есть `JwtOptions::withClock()`), `requireExpiration` (по умолчанию `true`).

`JwtValidationOptions` (readonly) переопределяет параметры на один вызов `validate()`: `leeway`, `issuer`, `audience`, `requiredClaims`, `validateIat`, `requireExpiration`. По умолчанию `exp` обязателен: подписанный токен без `exp` отклоняется `InvalidClaimException` (ослабление возможно только явным `requireExpiration: false` в `JwtOptions` или `JwtValidationOptions`). Если заданы `issuer`/`audience`, соответствующие claims обязательны и проверяются.

Проверяется:

- структура токена: ровно 3 непустых base64url-сегмента без padding, JSON-объекты в header и payload;
- `alg` в заголовке: только известный из `Algorithm`; `none`, неизвестные значения и несовпадение с `JwtOptions->algorithm` отклоняются (`UnsupportedAlgorithmException`);
- `typ` в заголовке: при настроенном `JwtOptions->typ` обязателен и должен совпадать без учёта регистра (иначе `InvalidTokenException`); `typ: null` отключает проверку;
- подпись ключом, выбранным по `kid` и совместимым с алгоритмом;
- типы `sub`, `jti`, `iss` (строки), `aud` (строка или список строк), `exp`/`nbf`/`iat` (целые числа);
- `exp`: обязателен по умолчанию (`requireExpiration: true`), иначе `InvalidClaimException`; истёк, если `exp <= now - leeway` (`ExpiredTokenException`);
- `nbf`: ещё не валиден, если `nbf > now + leeway` (`InvalidClaimException`);
- `iat`: в будущем, если `iat > now + leeway`, если не передан `validateIat: false`;
- `iss`: ожидаемая строка или список строк, точное вхождение;
- `aud`: пересечение аудиторий токена и ожидаемого списка непустое;
- `requiredClaims`: наличие всех перечисленных claims;
- отзыв, если настроен `JwtRevocationInterface`.

## Отзыв

```php
use Renesans\Jwt\InMemoryJwtRevocation;
use Renesans\Jwt\JwtManager;
use Renesans\Jwt\JwtOptions;
use Renesans\Jwt\Key\HmacKey;

$now = time();
$clock = static function () use (&$now): int {
    return $now;
};

$revocation = new InMemoryJwtRevocation($clock, defaultTtl: 3600);
$manager = new JwtManager(new HmacKey('0123456789abcdef0123456789abcdef'), new JwtOptions(clock: $clock), $revocation);

$jwt = $manager->validate($token);
$manager->revoke($jwt, ttl: 300);
$revocation->purge();
$revocation->count();
```

`JwtRevocationInterface`: `isRevoked(Jwt $jwt): bool`, `revoke(Jwt $jwt, ?int $ttl = null): void`. `InMemoryJwtRevocation` хранит отзывы по `jti` (или по хешу raw-токена, если `jti` отсутствует), автоматически удаляет истёкшие записи, использует `ttl`, затем `exp` токена, затем `defaultTtl`. Отозванный токен при `validate()` вызывает `RevokedTokenException`.

## Исключения

Все наследуют `Renesans\Jwt\Exception\JwtException` (`RuntimeException`):

- `InvalidTokenException` — неверная структура, base64url, JSON, типы заголовка, невалидный JWK;
- `ExpiredTokenException` — истёк `exp`;
- `SignatureException` — неверная/некорректная подпись или отсутствие приватной части ключа;
- `UnsupportedAlgorithmException` — неизвестный алгоритм, `none`, неподдерживаемая кривая/тип;
- `InvalidClaimException` — невалидные claims (`nbf`, `iat`, `iss`, `aud`, `sub`, `jti`, обязательные, типы);
- `KeyNotFoundException` — ключ не найден, неоднозначен или несовместим с алгоритмом;
- `RevokedTokenException` — токен отозван.

## Тесты

```bash
docker compose exec -T php ./vendor/bin/phpunit packages/jwt/tests
docker compose exec -T php ./vendor/bin/phpstan analyse --memory-limit=1G packages/jwt
```

## Security hardening

- `JwtManager` rejects non-empty `crit` header extensions, duplicate JSON member names in header/payload, tokens larger than `JwtOptions::$maxTokenLength` (default 262144) and tokens with unsupported/incompatible critical parameters.
- `JwkSet` skips non-signature (`use != sig`) and unsupported key types/algorithms when importing external JWKS, validates RSA modulus length (>= 2048 bits) and verifies the Ed25519 OID in EdDSA PEM keys.
- `InMemoryJwtRevocation` scopes revocation identifiers by issuer/audience and uses an expiry queue for O(log n) lazy cleanup instead of O(n) scans.
