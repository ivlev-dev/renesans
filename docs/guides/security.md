# Security-заголовки, CSP и доверенные прокси

Пакет: [`renesans/security`](../../packages/security/README.md). Кроме того, HTTP-усиление
интегрировано в auth-стек (см. [аутентификацию](auth.md)) и готовый каркас
[`skeleton`](../../skeleton/README.md) (health/readiness и `SecurityHeadersMiddleware`).

## SecurityHeadersMiddleware

```php
<?php

declare(strict_types=1);

use Renesans\Security\ClientIpResolver;
use Renesans\Security\CspBuilder;
use Renesans\Security\PermissionsPolicy;
use Renesans\Security\SecurityHeadersMiddleware;
use Renesans\Security\SecurityHeadersOptions;
use Renesans\Security\TrustedProxies;

$ipResolver = new ClientIpResolver(new TrustedProxies(['10.0.0.0/8', '2001:db8::/32']));

$middleware = new SecurityHeadersMiddleware(
    new SecurityHeadersOptions(
        csp: CspBuilder::strict(),
        cspNonceDirectives: ['script-src', 'style-src'],
        permissionsPolicy: (new PermissionsPolicy())
            ->feature('camera')
            ->feature('geolocation', ['self']),
        hstsPreload: true,
    ),
    $ipResolver,
);
```

По умолчанию `SecurityHeadersOptions` (production-safe):

- `xContentTypeOptions: true` → `X-Content-Type-Options: nosniff`;
- `frameOptions: FrameOption::Deny` → `X-Frame-Options: DENY`;
- `referrerPolicy: StrictOriginWhenCrossOrigin`;
- `crossOriginOpenerPolicy: SameOrigin`, `crossOriginResourcePolicy: SameOrigin`;
- `xssProtection: Disabled` → `X-XSS-Protection: 0`;
- `removeServerHeader: true`, `removePoweredBy: true`;
- `hsts: true` (`hstsMaxAge: 31536000`, `hstsIncludeSubDomains: true`), но заголовок HSTS
  отправляется только для HTTPS-запросов (см. ниже);
- `csp: null`, `permissionsPolicy: null`, `overrideExisting: false`.

Middleware не меняет статус, тело, `Set-Cookie` и существующие заголовки ответа. При
`overrideExisting: false` заголовок handler-а не перезаписывается; при `true` — заменяется.
`customHeaders` применяются последними. Удаление `Server`/`X-Powered-By` выполняется до применения
заголовков. Некорректные имена/значения (CR/LF, `;`, управляющие символы) отклоняются
`InvalidSecurityHeaderException`.

### HSTS и HTTPS за reverse proxy

`Strict-Transport-Security` отправляется только для secure-запроса. Схема берётся из URI запроса
(`https`/`http`), затем из `HTTPS`/`REQUEST_SCHEME` server params; если `REMOTE_ADDR` входит в
`TrustedProxies`, учитываются `Forwarded: proto=` и `X-Forwarded-Proto` (правое значение
доверенной цепочки). Заголовки от недоверенных адресов игнорируются. Для принудительной отправки
HSTS и на HTTP установите `hstsAlways: true`.

### CSP и nonce

`CspBuilder::strict()` — строгая политика (`default-src 'self'`, `frame-ancestors 'none'`, без
`unsafe-inline`, `upgrade-insecure-requests`); `CspBuilder::default()` — мягче (включает
`style-src 'self' 'unsafe-inline'`). Policy immutable/fluent: `directive()`, `addHash()`,
`withNonce()`, `addNonce()`, `reportOnly()`, `fromString()`. Ключевые слова (`self`, `none`,
`unsafe-inline`, `strict-dynamic`, ...) сами получают одинарные кавычки.

`cspNonceDirectives` включает ленивую генерацию `CspNonce`: middleware добавляет `'nonce-...'` в
указанные директивы и передаёт handler-у новый request с атрибутами `CspNonce::class` и
`ContentSecurityPolicy::class`. Nonce также доступен через
`SecurityHeadersMiddleware::nonceFromRequest($request): ?string`. Если CSP не настроен, nonce не
создаётся; существующий nonce в политике переиспользуется.

## PermissionsPolicy

```php
use Renesans\Security\PermissionsPolicy;

$policy = (new PermissionsPolicy())
    ->feature('camera')                          // camera=()
    ->disable('microphone')                      // microphone=()
    ->allowSelf('geolocation')                   // geolocation=(self)
    ->allowAll('fullscreen')                     // fullscreen=*
    ->feature('payment', ['self', 'https://pay.example.com']);

$header = $policy->toString();
$parsed = PermissionsPolicy::fromString($header);
```

Пустой allowlist → `()`, `'self'` → `(self)`, `'*'` → `*`, origin — в кавычках. Имена фич, origins
и структура скобок/кавычек валидируются.

## TrustedProxies и ClientIpResolver

```php
use Renesans\Security\ClientIpResolver;
use Renesans\Security\TrustedProxies;

$proxies = new TrustedProxies(
    proxies: ['10.0.0.0/8', '192.0.2.10', '2001:db8::/32', '::1'],
    excluded: ['10.10.0.0/16'],
);

$proxies->isTrusted('10.0.0.5');          // true
$proxies->isTrusted('10.10.1.2');          // false (исключение)

$resolver = new ClientIpResolver($proxies);
$ip = $resolver->clientIp($request);       // 'unknown', если REMOTE_ADDR отсутствует/невалиден
$scheme = $resolver->scheme($request);     // 'http'|'https'
$secure = $resolver->isSecure($request);
$host = $resolver->host($request);
$port = $resolver->port($request);
```

`TrustedProxies` принимает IPv4/IPv6/CIDR, нормализует IPv4-mapped IPv6, поддерживает исключения
(`InvalidProxyException`). Для недоверенного `REMOTE_ADDR` заголовки `Forwarded`, `X-Forwarded-For`,
`X-Real-IP`, `X-Forwarded-Proto/Host/Port` полностью игнорируются. Для доверенного — `Forwarded`
(RFC 7239) приоритетнее `X-Forwarded-For`, цепочка разбирается справа налево с пропуском доверенных
hop'ов (защита от spoofing); `ForwardedHeader::parse()` строго валидирует заголовок, `tryParse()`
возвращает `null`.

## Интеграция с rate-limit и auth

```php
use Renesans\RateLimit\RateLimitMiddleware;
use Renesans\RateLimit\RateLimitRule;
use Renesans\RateLimit\UserOrIpKeyResolver;
use Renesans\Security\ClientIpRateLimitKeyResolver;

$ipResolver = new ClientIpResolver(new TrustedProxies(['10.0.0.0/8']));
$keyResolver = new ClientIpRateLimitKeyResolver($ipResolver);
$userOrIp = new UserOrIpKeyResolver(userIdResolver: null, fallback: $keyResolver);

$rateLimit = new RateLimitMiddleware($limiter, new RateLimitRule('login', 5, 60), $userOrIp);
```

Рекомендуемый внешний порядок middleware:
`SecurityHeaders -> Auth -> RateLimit -> ... -> handler`, чтобы security-заголовки применялись и к
ответам `401`/`403`/`429`. В `skeleton` `SecurityHeadersMiddleware` подключён в `config/http.php`,
использует `CspBuilder::strict()` и доверенные прокси из `auth.rate_limits.trusted_proxies`; рядом
зарегистрированы `/health`, `/health/live`, `/health/ready`.

Пакет содержит детерминированные fuzz/conformance-тесты публичных парсеров (cookie, URI, CBOR/COSE,
base64url, `Forwarded`, CSP, PermissionsPolicy, заголовки `ServerRequest`).

## Ограничения

- CSP/PermissionsPolicy не заменяют санитизацию и валидацию входных данных; nonce нужно реально
  использовать в разметке/JSONP.
- `SecurityHeadersMiddleware` не редиректит HTTP→HTTPS и не завершает TLS — это задача прокси/балансера.
- Доверенные прокси нужно перечислить явно; при их отсутствии `X-Forwarded-*` игнорируются, и
  rate limit/access log увидят адрес прокси.
- `hstsAlways` намеренно может отправить HSTS по HTTP — используйте только осознанно.
- `SwaggerUiHandler`/CDN или сторонние скрипты могут требовать ослабления CSP; настраивайте
  директивы явно, а не отключайте защиту целиком.

## Тесты

```bash
docker compose exec -T php ./vendor/bin/phpunit --testsuite Security
docker compose exec -T php ./vendor/bin/phpstan analyse --memory-limit=1G packages/security
```

## Расширенная безопасность (сводка)

- **TLS БД/Redis/MongoDB:** PostgreSQL/MySQL поддерживают `sslmode=disable/allow/prefer/require/
  verify-ca/verify-full` (см. `database-drivers.md`); Redis — `rediss://`/TLS 1.2+/CA/сертификаты/
  ACL (`redis.md`); MongoDB — TLS + SCRAM-SHA-256 (`docs/guides/database-drivers.md` и
  `packages/mongodb/README.md`). По умолчанию проверка сертификата/имени включена.
- **JWT/OAuth2:** `exp` обязателен по умолчанию (`requireExpiration=true`), минимальная длина
  HMAC-секрета (≥32/48/64 байт по алгоритму), `decodeUnverified()` помечен deprecated как
  debug-only; PKCE `plain` отключён по умолчанию, требуется явный `code_challenge_method` и
  `S256`; device verification требует аутентифицированного пользователя из доверенного
  атрибута и fail-closed rate limiter.
- **API-токены:** permissions хранятся как список; пустой список = deny-all; выпуск/отзыв
  токенов только из интерактивной сессии (не по API-токену/remember-me); permissions нового
  токена пересекаются с текущим.
- **Rate limit:** корректный разбор `Forwarded`/`X-Forwarded-For` справа налево с trusted
  proxies и валидацией IP; in-memory store с TTL/LRU; Redis `EVALSHA`+fallback.
- **Секреты:** `ValueNormalizer`/`Logger::interpolate()` маскируют чувствительные поля;
  `LogTransport` не пишет тело письма по умолчанию; `RedisOptions`/`MongoClientOptions`
  редактируют пароли в `__debugInfo()`; `.env.example` без рабочих паролей, Docker Compose
  требует явные значения.
- **Webhooks:** `SafeWebhookUrlPolicy` (SSRF, fail-closed), HMAC-подписи с ротацией и
  replay-окном, `hash_equals`, запрет редиректов; см. `webhooks.md`.
- **Логи и PII:** в production отключите `APP_DEBUG`, проверяйте `LogTransport`,
  `AccessLogMiddleware` (trusted proxies), audit log sink и маскирование.
