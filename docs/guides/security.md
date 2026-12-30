# Security-заголовки, CSP и доверенные прокси

Пакет: [`renesans/security`](https://github.com/ivlev-dev/renesans/blob/main/packages/security/README.md). Кроме того, HTTP-усиление
интегрировано в auth-стек (см. [аутентификацию](auth.md)) и готовый каркас
[`skeleton`](https://github.com/ivlev-dev/renesans/blob/main/skeleton/README.md) (health/readiness и `SecurityHeadersMiddleware`).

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
создаётся; существующий nonce в политике переиспользуется. Разбор CSP-строки кэшируется в
`SecurityHeadersMiddleware` с ограниченным кэшем (5.13→0.72 µs на повторных запросах).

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
`X-Real-IP`, `X-Forwarded-Proto/Host/Port` полностью игнорируются. Для доверенного по умолчанию
действует `ClientIpResolver::HEADER_STRICT`: заголовки доверяются только при наличии ровно одного
семейства (`Forwarded`, `X-Forwarded-*` или `X-Real-IP`); при конфликте семейств используются
`REMOTE_ADDR`/URI. Явные режимы `HEADER_FORWARDED`, `HEADER_X_FORWARDED`, `HEADER_X_REAL_IP`
фиксируют семейство. Цепочка разбирается справа налево с пропуском доверенных hop'ов (защита от
spoofing); `ForwardedHeader::parse()` строго валидирует заголовок, `tryParse()` возвращает `null`.
Прежнего приоритета `Forwarded`/fallback `X-Real-IP` больше нет — при нескольких семействах
задайте режим явно, иначе `scheme`/`host`/rate-limit ключ будут строиться по `REMOTE_ADDR`.

## Интеграция с rate-limit и auth

```php
use Renesans\RateLimit\RateLimitMiddleware;
use Renesans\RateLimit\RateLimitRule;
use Renesans\RateLimit\UserOrIpKeyResolver;
use Renesans\RateLimit\ClientIpRateLimitKeyResolver;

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

Тесты пакета самодостаточны: `renesans/rate-limit` подключён в `require-dev` `packages/security`
(как `cookie`/`jwt`/`webauthn`), поэтому `packages/security/tests` запускаются без установки
интеграционных пакетов.

## Расширенная безопасность (сводка)

- **Общая SSRF/IP-политика:** пакет `renesans/network-policy` (`Renesans\NetworkPolicy\IpAddressPolicy`,
  `isBlocked()`/`isPublicUnicast()`/`isLoopback()`/`blockedRange()`) — единый блоклист для всех
  исходящих URL: разрешён только global unicast (IPv6 `2000::/3`), блокируются IPv4
  special-purpose ranges (включая `0/8`, `10/8`, `100.64/10`, `127/8`, `169.254/16`, `172.16/12`,
  `192.0.0/24`, `192.0.2/24`, `192.31.196/24`, `192.88.99/24`, `192.168/16`, `192.175.48/24`,
  `198.18/15`, `198.51.100/24`, `203.0.113/24`, `224/4`, `240/4`, `255.255.255.255/32`) и IPv6
  special-purpose/mapped/transition ranges (всё вне `2000::/3`, IPv4-mapped `::ffff:0:0/96` и
  translated `::ffff:0:0:0/96`, NAT64 `64:ff9b::/96`/`64:ff9b:1::/48`, `100::/64`, ULA
  `fc00::/7`, link-local `fe80::/10`, site-local `fec0::/10`, multicast `ff00::/8`, Teredo/
  benchmarking/ORCHID `2001::/23`, documentation `2001:db8::/32`/`3fff::/20`, 6to4 `2002::/16`,
  `2620:4f:8000::/48`, `5f00::/16`). На нём построены `FetchUrlPolicy` (QUIC revocation/AIA),
  `EndpointAddressPolicy` (OIDC) и `SafeWebhookUrlPolicy` (webhooks).
- **TLS БД/Redis/MongoDB:** PostgreSQL/MySQL при неуказанном `sslmode` используют `verify-full` для
  удалённых хостов и `disable` для loopback/Unix-сокета; `sslmode=disable`/`allowInsecure=true`
  (или `allow_insecure`) — только явный dev opt-out. Redis/MongoDB по умолчанию включают TLS для
  удалённых хостов и plaintext только для loopback (`tls: false` — явный dev opt-out). Проверка
  цепочки/имени включена по умолчанию; для Qdrant/Manticore/S3 требуется HTTPS
  (`allowInsecureHttp: true` — только явный dev opt-in).
- **Web/CORS/OIDC/WebSocket:** `CorsOptions(allowedOrigins: ['*'], allowCredentials: true)` бросает
  `InvalidArgumentException` (нужен явный список origins); при `allowCredentials` возвращается
  конкретный origin. OIDC требует HTTPS для issuer и всех endpoints, хосты endpoint'ов — хост
  issuer либо `allowedEndpointHosts`; `allowInsecureHttp` допускает HTTP только для loopback/dev.
  OIDC-клиент требует `renesans/http-client` и оборачивает `HttpClient` с
  `followRedirects=false`/`maxRedirects=0` и IP-фильтром `EndpointAddressPolicy` (только global
  unicast на общем `IpAddressPolicy`); произвольный PSR-18 клиент обязан реализовать и
  `NonRedirectingHttpClientInterface`, и `AddressFilteringHttpClientInterface`
  (`withAddressFilter()` получает фильтр `EndpointAddressPolicy`), иначе отклоняется без
  dev-флага `allowUnsafeRedirectingClient` (marker-only недостаточно); все `3xx`
  отклоняются, cached/injected metadata перевалидируется под issuer и текущие опции
  (`PolicyAwareDiscoveryCacheInterface::getForPolicy()`; сохранённые в записи политики
  игнорируются, при несовпадении запись кеша удаляется; прямой `get()` по умолчанию валидирует
  под безопасную политику — endpoints только на хосте issuer, без `http://`). WebSocket Hub по
  умолчанию fail-closed
  (`HubOptions::allowAnonymous = false`, `join()` без authorizer отклоняется); `Origin`
  проверяется до `101`.
- **JWT/OAuth2:** `exp` обязателен по умолчанию (`requireExpiration=true`), `alg` и `typ` пиннятся
  `JwtOptions` (`typ: null` отключает проверку `typ` только явно), `none`/несовпадение алгоритма
  отклоняются; минимальная длина HMAC-секрета (≥32/48/64 байт по алгоритму),
  `decodeUnverified()` помечен deprecated как debug-only; PKCE `plain` отключён по умолчанию,
  требуется явный `code_challenge_method` и `S256`; device verification требует
  аутентифицированного пользователя из доверенного атрибута и fail-closed rate limiter;
  `IntrospectionEndpoint` deny-by-default (только `introspectionClients` allowlist, иначе 403);
  ротация refresh-токенов атомарна через `RefreshTokenStoreInterface::consumeByHash()`;
  OIDC JWKS force-refresh при неизвестном `kid` ограничен cooldown `refreshCooldownSeconds=30`;
  `DatabaseTokenStore` требует callbacks шифрования JSON токенов (v2, AAD по ключу; без них
  конструктор бросает `InvalidArgumentException`, plaintext только явным `allowPlaintext: true`),
  legacy открытый v1 читается и перезаписывается в v2 при следующем `save()`.
- **HTTP/HTTP-2/клиент:** сервер отклоняет `Transfer-Encoding` в HTTP/1.0 и TE+CL, сверяет
  `Content-Length` с телом и удаляет его при переходе на chunked; HTTP/2 валидирует
  connection-specific заголовки, `te` (только `trailers`), `content-length` и pseudo-заголовки;
  Router нормализует пути (`%2F` → `/`, схлопывание `.`/`..`) и ограничивает method-кэш
  allowlist/зарегистрированными методами; HTTP-клиент задаёт TLS floor 1.2+, отклоняет ответы с
  TE+CL и в HTTP/2 — connection-specific/TE (кроме `te: trailers`).
- **API-токены:** permissions хранятся как список; пустой список = deny-all; выпуск/отзыв
  токенов только из интерактивной сессии (не по API-токену/remember-me); permissions нового
  токена пересекаются с текущим.
- **Пароли/2FA/remember-me/reset:** password reset и email verification выполняют одинаковую
  последовательность `save()` + один `deleteByTokenHash()` для известного и неизвестного
  пользователя (для неизвестного удаляется временный токен, для известного — несовпадающий
  probe-hash) и возвращают результат той же формы (anti-enumeration по ответу и времени);
  TOTP-секреты шифруются at rest через `SecretCipher` callbacks с AAD (`userId` + поле),
  fail-closed без encrypter (`APP_KEY` ≥32 символов в skeleton), старые base64-секреты не
  читаются; `TwoFactorManager::create()` без явного `TimeStepStoreInterface` бросает
  `InsecureTimeStepStoreException` (in-memory replay-защита — только opt-in
  `allowInMemoryReplayProtection: true` для тестов/одного процесса), в production нужен общий
  `RedisTimeStepStore`/`DatabaseTimeStepStore`; remember-me атомарно расходует токен и пишет tombstone
  (`auth_remember_token_consumed`), при повторном selector отзывает токены пользователя;
  для существующих БД перезапустите `AuthSchema`/миграцию.
- **Кэши и секреты:** `ConfigCache`/`ReflectionCache`/OpenAPI-кэш создают каталоги `0700`, файлы
  `0600`; `ConfigCache` проверяет свежесть `.env`/`config/*.php`, хранит JSON (`format: 2`) без
  `include`/`require`, отклоняет symlink/чужих владельцев/доступ group-others и использует
  `allowed_classes=false` (старые PHP-кэши не исполняются и игнорируются). Проверка владельца
  требует `ext-posix` (`posix_geteuid()`); без расширения кэш отключён fail-closed
  (`store()`/`compile()`/`load()` — `ConfigException`, `isFresh()` — `false`, `loadIfFresh()` —
  `null`), а явный небезопасный opt-in `ConfigCache::allowInsecureMissingPosixFallback(true)`
  использует более слабый `getmyuid()` + POSIX mode bits из `lstat()` (только для не-POSIX
  платформ/тестов, не для production). `ReflectionCache` не
  исполняет кэш как PHP; OpenAPI-кэш — JSON без исполнения кода; `Cache`/`FileStore`/`RedisStore`
  разрешают объекты только через явный allowlist.
  `LineFormatter` экранирует CR/LF и управляющие символы, чтобы значения из запроса не подделывали
  строки лога. `ValueNormalizer`/`Logger::interpolate()` маскируют чувствительные поля;
  `LogTransport` не пишет тело письма по умолчанию; `RedisOptions`/`MongoClientOptions`
  редактируют пароли в `__debugInfo()`; `.env.example` без рабочих паролей, Docker Compose
  требует явные значения.
- **Webhooks:** `SafeWebhookUrlPolicy` (SSRF на общем `NetworkPolicy\IpAddressPolicy`, fail-closed),
  `allow_private=true` разрешает только private/loopback, но metadata/link-local/special-range и
  запрещённые hostnames (`metadata*`, `instance-data`) блокируются всегда (DNS-ответы проверяются
  и при `allow_private`); HMAC-SHA256 подпись привязана к `{webhookId}.{timestamp}.{raw_body}`,
  формат `v1=<hex>`, legacy-подпись без ID только по `allowLegacySignatures: true`;
  `WebhookConsumerVerifier` с `WebhookReplayStoreInterface`; редиректы и `3xx` отклоняются;
  PSR-18 клиент оборачивается в non-redirecting/pinning (`HttpClient` с `addressFilter`),
  произвольный клиент требуется пометить `SafeWebhookHttpClientInterface` или явно разрешить
  `allowUnsafeRedirectingClient: true` (только dev); ретраи неблокирующие (`delay` в корутине,
  вне корутины — отложенный `nextAttemptAt`), `WebhookDnsResolutionException` ретраится; см.
  `webhooks.md`.
- **QUIC/HTTP-3/WebTransport:** TLS-клиент QUIC проверяет сертификат по умолчанию (системное
  хранилище CA, обязательный `serverName`, отключение только явным `insecure: true`);
  `QuicServer` по умолчанию `requireRetry=true`, per-IP token-bucket
  (100 pps, burst 200), `maxConnections=1024`, `maxConnectionsPerPeer=8`, `maxIdleTimeout=30s`,
  короткие/мусорные Initial отбрасываются, callbacks вызываются только после валидации;
  `QuicConnection` стартует с `addressValidated=false` и соблюдает 3× anti-amplification до
  валидации; входящие стримы ограничены локальными `initial_max_streams_*`, idle timeout и PTO
  limit enforced, поддерживаются coalesced-датаграммы и PN>2³²; frame types
  проверяются по encryption level (`PROTOCOL_VIOLATION`), application callbacks 0-RTT — только
  после проверки ticket/replay-cache, HTTP/3 `onRequest` — только после ready. Revocation/AIA
  fetcher использует `FetchUrlPolicy` на общем `Renesans\NetworkPolicy\IpAddressPolicy`
  (HTTPS-only и только global unicast по умолчанию,
  private/http/file — только явным opt-in, редиректы запрещены (`maxRedirects: 0`), rate-limit,
  проверка всех A/AAAA и IP pinning; блокируются IPv4-mapped/translated, NAT64, 6to4, Teredo,
  ULA/link-local/site-local/multicast и special IPv4 ranges), SAN-only hostname
  (`allowCommonNameFallback` — legacy opt-in), критические расширения отклоняются, отзыв
  проверяется для leaf и промежуточных CA. HTTP/3 принимает только аутентифицированные 0-RTT
  потоки (`QuicConnection::isEarlyDataAuthenticated()`), pre-auth Initial/Handshake — нет. Для
  0-RTT в multi-worker используйте
  `ServerTicketStore::forMultiWorker($sharedCache)`/`requireSharedReplayCache: true`.
- **Rate limit:** корректный разбор `Forwarded`/`X-Forwarded-For` справа налево с trusted
  proxies и валидацией IP; `ClientIpRateLimitKeyResolver` находится в `Renesans\RateLimit`
  (старый FQCN `Renesans\Security\ClientIpRateLimitKeyResolver` сохранён как BC-алиас;
  `renesans/security` больше от `rate-limit` не зависит); in-memory store с TTL/LRU; Redis
  `EVALSHA`+fallback; в production неявный `memory`-store запрещён fail-closed
  (`rate_limit.allow_implicit_memory` — явный opt-in, нужен общий store).
- **Swagger UI:** `SwaggerUiHandler` фиксирован на `swagger-ui-dist@5.36.0` и подключает CSS/JS с
  SRI (`integrity` + `crossorigin="anonymous"`), экранируя заголовок и URL спецификации.
- **Логи и PII:** в production отключите `APP_DEBUG`, проверяйте `LogTransport`,
  `AccessLogMiddleware` (trusted proxies), audit log sink и маскирование.

## Security-ревью

По итогам внутреннего security-ревью закрыто **21/21** замечаний с регрессионными тестами;
финальные остаточные пункты N-03..N-07 закрыты в sec-residual: общий SSRF-блоклист
`renesans/network-policy` для QUIC/OIDC/webhooks, обязательный
`AddressFilteringHttpClientInterface` для custom OIDC-клиентов, policy-aware discovery-кеш
(`PolicyAwareDiscoveryCacheInterface`/`getForPolicy()`, безопасный `get()` и удаление отравленных
записей), fail-closed `ConfigCache` без `ext-posix` (с явным небезопасным opt-in), а также
ужесточение `FetchUrlPolicy` (IPv6/IPv4 special-purpose) и timing-выравнивание password
reset/email verification. Дополнительно закрыты R-01 (повторная обёртка OIDC-транспорта не
ослабляет политику — `allowInsecureHttp` только ужесточается) и N-06 (тестовые зависимости
`renesans/security` объявлены в `require-dev`, тесты пакета запускаются автономно). Это не
гарантирует отсутствие других уязвимостей; о проблемах
сообщайте приватно через [`SECURITY.md`](https://github.com/ivlev-dev/renesans/blob/main/SECURITY.md).
