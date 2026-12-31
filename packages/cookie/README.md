# renesans/cookie

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

PSR-7/PSR-15 cookies для Renesans: value object `Cookie`, форматтер и парсер, `CookieJar`, middleware для `Set-Cookie` и HMAC-подпись значений с ротацией секретов.

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/cookie":"0.1.0"}}}'
composer require renesans/cookie:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

## Быстрый старт

```php
<?php

declare(strict_types=1);

use DateTimeImmutable;
use Renesans\Cookie\Cookie;
use Renesans\Cookie\CookieFormatter;
use Renesans\Cookie\CookieJar;
use Renesans\Cookie\CookieMiddleware;
use Renesans\Cookie\CookieParser;
use Renesans\Cookie\CookieSigner;
use Renesans\Cookie\SameSite;

$cookie = new Cookie(
    'session',
    'user-42',
    expiresAt: new DateTimeImmutable('+1 hour'),
    maxAge: 3600,
    path: '/',
    domain: 'example.com',
    secure: true,
    httpOnly: true,
    sameSite: SameSite::Lax,
    partitioned: false,
);

$header = (new CookieFormatter())->build($cookie);
$parsed = (new CookieParser())->parseSetCookieHeader($header);
```

## Cookie

[`Cookie`](src/Cookie.php) — `readonly`-объект с публичными свойствами `name`, `value`, `expiresAt` (`?DateTimeImmutable`), `maxAge` (`?int`, секунды), `path` (по умолчанию `/`), `domain` (`?string`), `secure` (по умолчанию **`true`**, начиная с `0.1.x`; для локальной разработки по HTTP передайте явно `secure: false`), `httpOnly` (по умолчанию `true`), `sameSite` ([`SameSite`](src/SameSite.php): `Lax` по умолчанию, `Strict`, `None`), `partitioned` (по умолчанию `false`).

- Имя — RFC 6265 token (`[!#$%&'*+\-.^_`|~0-9A-Za-z]+`), значение — без управляющих символов, `;` и CRLF, path начинается с `/`, domain — валидное доменное имя (допускается ведущая точка).
- `SameSite=None` требует `secure: true`; `partitioned: true` также требует `secure: true` (иначе `InvalidCookieException`).
- **BC-внимание:** прежний дефолт `secure: false` изменён на `true` — без явного `secure: false` cookies получают атрибут `Secure` и не отправляются браузером по plain HTTP. Код, создающий `new Cookie(..., partitioned: true, secure: false)`, теперь получает `InvalidCookieException`.
- Префиксы: `__Host-` требует `Secure`, `Path=/`, без `Domain` и без `Partitioned`; `__Secure-` требует `Secure`.
- `isExpired(?int $now = null): bool` — `true` при `maxAge <= 0` или `expiresAt <= $now` (положительный `maxAge` без даты не считается истёкшим: время установки объекту неизвестно).
- `isDeleted(): bool` — признак cookie-удаления (`maxAge <= 0` или `expiresAt` в epoch 0).
- `withValue()`, `withExpiresAt()`, `withMaxAge()`, `withPath()`, `withDomain()`, `withSecure()`, `withHttpOnly()`, `withSameSite()`, `withPartitioned()` возвращают новый экземпляр и повторно проходят валидацию.
- `toSetCookieHeader(): string` — сокращение для `(new CookieFormatter())->build($this)`.

## Форматтер и парсер

[`CookieFormatter`](src/CookieFormatter.php) — `build(Cookie $cookie): string` возвращает значение заголовка `Set-Cookie` (без префикса `Set-Cookie: `) в порядке: `name=value; Expires=... GMT; Max-Age=...; Path=...; Domain=...; Secure; HttpOnly; SameSite=...; Partitioned`. Значение кодируется через `rawurlencode`, домен приводится к нижнему регистру, `Expires` форматируется в UTC по RFC 7231 (`D, d M Y H:i:s GMT`).

[`CookieParser`](src/CookieParser.php):

- `parseCookieHeader(string $header): array<string, string>` — разбирает `Cookie` (`a=b; c=d`), поддерживает значения в кавычках и percent-decoding через `rawurldecode` (`+` сохраняется). При нескольких одноимённых cookie побеждает последняя. Некорректные имена и пары без `=` пропускаются.
- `parseSetCookieHeader(string $header): ?Cookie` — разбирает `Set-Cookie` с атрибутами `Expires` (RFC 1123, RFC 850, asctime и запасной `strtotime`), `Max-Age`, `Path`, `Domain` (ведущая точка отбрасывается), `Secure`, `HttpOnly`, `SameSite`, `Partitioned`. Некорректные необязательные атрибуты игнорируются; при невалидном имени/значении или нарушении префиксов/`SameSite=None` возвращается `null`. Неизвестные атрибуты игнорируются, отсутствующий `HttpOnly` даёт `false`, `SameSite` по умолчанию `Lax`.
- `fromRequest(ServerRequestInterface $request): array<string, string>` — использует `getCookieParams()`, если они непусты, иначе разбирает заголовок `Cookie`.
- Форматтер и парсер согласованы: `parseSetCookieHeader((new CookieFormatter())->build($cookie))` даёт эквивалентный `Cookie` (roundtrip).

## CookieJar

[`CookieJar`](src/CookieJar.php) — изменяемый jar на запрос; cookies идентифицируются тройкой `name/path/domain` (domain нормализуется: нижний регистр, без ведущей точки).

- `set(Cookie $cookie): self` — добавляет или заменяет cookie; отменяет ранее запланированное удаление для той же тройки.
- `remove(string $name, string $path = '/', ?string $domain = null): self` — удаляет cookie из jar и планирует отправку просроченной cookie (`Expires` в epoch 0, `Max-Age=0`, `value=''`), чтобы клиент удалил её. Для префиксных имён `__Host-`/`__Secure-` выставляется `Secure`. Удаление отсутствующей cookie всё равно отправляет просроченную.
- `get(string $name, string $path = '/', ?string $domain = null): ?Cookie`, `has(...)`, `all(): list<Cookie>`, `count(): int`, `clear(): void` (очищает и cookies, и очередь удалений).
- `applyTo(ResponseInterface $response): ResponseInterface` — добавляет свои `Set-Cookie` через `withAddedHeader`, сохраняя уже существующие заголовки ответа; точные дубликаты не добавляются. Порядок: сначала установленные cookies, затем удаления.

## CookieMiddleware

[`CookieMiddleware`](src/CookieMiddleware.php) реализует `Psr\Http\Server\MiddlewareInterface`: на каждый запрос создаёт свежий `CookieJar`, кладёт его в атрибут запроса `CookieJar::class`, вызывает handler и применяет jar к ответу. Заголовки `Set-Cookie`, добавленные handler напрямую, сохраняются; middleware только дописывает cookies из jar.

```php
<?php

declare(strict_types=1);

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Cookie\Cookie;
use Renesans\Cookie\CookieMiddleware;

$middleware = new CookieMiddleware();

$handler = new class implements RequestHandlerInterface {
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $jar = CookieMiddleware::jarFromRequest($request);
        $jar?->set(new Cookie('theme', 'dark'));

        return new \Renesans\Http\Message\Response(200);
    }
};

$response = $middleware->process($request, $handler);
```

`CookieMiddleware::jarFromRequest(ServerRequestInterface $request): ?CookieJar` — возвращает jar из атрибута запроса или `null`.

## CookieSigner

[`CookieSigner`](src/CookieSigner.php) — HMAC-SHA256 подпись значений с base64url без padding и constant-time сравнением (`hash_equals`).

- Конструктор `new CookieSigner(string|list<string> $secrets, bool $allowLegacyV1 = false, ?int $legacyV1Until = null)`: первый секрет используется для подписи, все — для проверки (ротация: новый + предыдущие). Секрет должен быть непустой строкой; ключ HMAC выводится как `hash('sha256', $secret, true)`, поэтому допустима любая длина. Пустой список/пустой секрет — `InvalidArgumentException`; отрицательный `legacyV1Until` — `InvalidArgumentException`.
- `sign(string $value, int $ttlSeconds = 0, ?int $now = null, string $context = ''): string` — возвращает токен `v1.<base64url(value)>.<expires>.<base64url(hmac)>` при пустом `$context` (BC raw API) или `v2.<base64url(value)>.<expires>.<base64url(hmac)>` с контекстной привязкой (`v2\0sha256(context)\0payload`) при непустом `$context`. `expires` — unix timestamp (0 — без истечения). Пустое значение и отрицательный TTL — `InvalidArgumentException`.
- `verify(string $signed, ?int $now = null, string $context = ''): ?string` — возвращает исходное значение или `null` при неверной подписи, истёкшем сроке (`now >= expires`) или повреждённом токене (неверная версия/число частей, пустые части, padding, неканонический base64url). Версия и наличие контекста должны совпадать: `v1` проверяется только без контекста, `v2` — только с контекстом. Подпись проверяется по всем ключам.
- `unsign(string $signed, ?int $now = null, string $context = ''): string` — как `verify`, но бросает `CookieSignatureException`.
- `signCookie(Cookie $cookie, int $ttlSeconds = 0, ?int $now = null, string $purpose = ''): Cookie` — подписывает только `value` (атрибуты cookie не меняются), всегда передавая непустой контекст `cookie\0<name>\0<path>\0<domain>\0<purpose>`, поэтому всегда выпускает **v2**; `verifyCookie(Cookie $cookie, ?int $now = null, string $purpose = ''): ?string` — проверяет только v2 с этим контекстом.
- **Legacy v1 cookies (opt-in с дедлайном):** по умолчанию `verifyCookie()` не принимает v1-токены (защита от cross-cookie трансплантации). Для миграции можно явно включить `new CookieSigner($secrets, allowLegacyV1: true, legacyV1Until: time() + 86400)`; fallback работает только для `purpose === ''` и до `legacyV1Until` (исключительно), использование v1 логируется через `error_log`, cookie нужно перевыпустить в v2. `verify()`/`sign()` с пустым контекстом остаются raw v1 API без cookie-контекста.
- **BC/rolling deploy:** старые v1-cookies требуют явного `allowLegacyV1` на время миграции; старые ноды/воркеры не понимают v2, выпущенные новыми `signCookie()`/`sign()` с непустым `context`. Обновляйте все ноды до включения v2-подписи cookie или ожидайте перелогин.

```php
<?php

declare(strict_types=1);

use Renesans\Cookie\Cookie;
use Renesans\Cookie\CookieSigner;

$signer = new CookieSigner(['new-secret', 'old-secret']);
$signed = $signer->signCookie(new Cookie('session', 'user-42', secure: true), 3600);

$userId = $signer->verifyCookie($signed);
```

## Исключения

- [`CookieException`](src/CookieException.php) — базовое `RuntimeException`.
- [`InvalidCookieException`](src/InvalidCookieException.php) — нарушение валидации `Cookie`.
- [`CookieSignatureException`](src/CookieSignatureException.php) — неверная или истёкшая подпись в `CookieSigner::unsign()`.

## Тесты

```bash
docker compose exec -T php ./vendor/bin/phpunit packages/cookie/tests
docker compose exec -T php ./vendor/bin/phpstan analyse --memory-limit=1G packages/cookie
```
