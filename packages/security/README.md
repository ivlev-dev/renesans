# renesans/security

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

Безопасные HTTP-заголовки, Content Security Policy, Permissions Policy, доверенные прокси и определение клиентского IP, а также детерминированные fuzz/conformance-тесты публичных парсеров экосистемы.

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/security":"0.1.0"}}}'
composer require renesans/security:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

Требования: PHP 8.6, `psr/http-message`, `psr/http-server-handler`, `psr/http-server-middleware`, `renesans/http-message`. Для тестов пакет подключает через `require-dev` `renesans/rate-limit` (а также `renesans/cookie`, `renesans/jwt`, `renesans/webauthn`), поэтому тесты пакета самодостаточны и запускаются без установки интеграционных пакетов в runtime. `ClientIpRateLimitKeyResolver` перенесён в [`renesans/rate-limit`](../rate-limit/README.md) (`Renesans\RateLimit\ClientIpRateLimitKeyResolver`), поэтому `security` не зависит от `rate-limit`.

## Быстрый старт

```php
<?php

declare(strict_types=1);

use Renesans\Security\CspBuilder;
use Renesans\Security\PermissionsPolicy;
use Renesans\Security\SecurityHeadersMiddleware;
use Renesans\Security\SecurityHeadersOptions;

$options = new SecurityHeadersOptions(
    csp: CspBuilder::strict(),
    cspNonceDirectives: ['script-src', 'style-src'],
    permissionsPolicy: (new PermissionsPolicy())
        ->feature('camera')
        ->feature('geolocation', ['self'])
        ->feature('fullscreen', '*'),
    hstsPreload: true,
);

$middleware = new SecurityHeadersMiddleware($options);
```

## SecurityHeadersMiddleware

PSR-15 middleware применяет заголовки к ответу handler-а и не меняет статус, тело, `Set-Cookie` и прочие существующие заголовки ответа.

По умолчанию (`overrideExisting: false`) middleware **не перезаписывает** заголовок, если handler уже установил его явно, и не дублирует значения. При `overrideExisting: true` заголовки middleware заменяют установленные handler-ом через `withHeader()` (дубликатов не будет). `customHeaders` применяются последними и могут переопределять встроенные заголовки.

Удаление `Server` (`removeServerHeader: true`) и `X-Powered-By` (`removePoweredBy: true`) выполняется до применения заголовков, поэтому явно заданный `customHeaders['Server']` сохранится.

### `SecurityHeadersOptions`

Readonly-объект с production-safe дефолтами:

- `csp`: `ContentSecurityPolicy|string|null`, по умолчанию `null`;
- `hsts`: `bool` (по умолчанию `true`), `hstsMaxAge` (`31536000`), `hstsIncludeSubDomains` (`true`), `hstsPreload` (`false`), `hstsAlways` (`false`);
- `xContentTypeOptions`: `bool` (`true`) → `X-Content-Type-Options: nosniff`;
- `frameOptions`: `FrameOption|string|null` (`FrameOption::Deny`) → `X-Frame-Options: DENY|SAMEORIGIN`;
- `referrerPolicy`: `ReferrerPolicy|string|null` (`StrictOriginWhenCrossOrigin`);
- `permissionsPolicy`: `PermissionsPolicy|string|null` (`null`);
- `crossOriginOpenerPolicy`: `CrossOriginOpenerPolicy|string|null` (`SameOrigin`);
- `crossOriginEmbedderPolicy`: `CrossOriginEmbedderPolicy|string|null` (`null`, заголовок добавляется только при явной настройке);
- `crossOriginResourcePolicy`: `CrossOriginResourcePolicy|string|null` (`SameOrigin`);
- `xssProtection`: `XssProtection|string|false|null` (`XssProtection::Disabled` → `0`);
- `removeServerHeader`, `removePoweredBy`: `bool` (`true`);
- `customHeaders`: `array<string, string|list<string>>`;
- `cspNonceDirectives`: `list<string>` — директивы, в которые middleware добавит сгенерированный nonce;
- `overrideExisting`: `bool` (`false`).

Все строковые варианты валидируются в конструкторе: недопустимые значения, CR/LF/`;`/управляющие символы и некорректные имена заголовков приводят к `InvalidSecurityHeaderException`.

### HSTS и HTTPS за доверенным прокси

`Strict-Transport-Security` отправляется только для HTTPS-запросов. Схема определяется так: URI запроса (`https`/`http`), затем `HTTPS`/`REQUEST_SCHEME` из server params; если `REMOTE_ADDR` входит в `TrustedProxies`, учитываются `Forwarded: proto=` и `X-Forwarded-Proto` (берётся крайнее правое значениеtrusted-цепочки). Заголовки от недоверенных адресов игнорируются. Для принудительной отправки HSTS и на HTTP установите `hstsAlways: true`.

Пример с доверенным reverse proxy:

```php
use Renesans\Security\ClientIpResolver;
use Renesans\Security\SecurityHeadersMiddleware;
use Renesans\Security\TrustedProxies;

$resolver = new ClientIpResolver(new TrustedProxies(['10.0.0.0/8', '::1']));
$middleware = new SecurityHeadersMiddleware(options: $options, clientIpResolver: $resolver);
```

### CSP nonce

`cspNonceDirectives` включает ленивую генерацию nonce: при обработке запроса middleware создаёт `CspNonce`, добавляет `'nonce-...'` в указанные директивы и передаёт handler-у новый request (PSR-15 не позволяет изменить request вызывающего кода) с атрибутами:

- `CspNonce::class` → объект `CspNonce` (`value`, `headerValue()`, `__toString()`);
- `ContentSecurityPolicy::class` → итоговая политика с nonce.

В handler-е nonce доступен через `SecurityHeadersMiddleware::nonceFromRequest($request): ?string`. Если CSP не настроен, nonce не создаётся. Если в политике уже есть nonce, он переиспользуется. Nonce генерируется только при наличии CSP; при отсутствии `cspNonceDirectives` автоматически не добавляется.

## ContentSecurityPolicy

Immutable/fluent builder CSP. Методы `directive()`, `withDirective()`, `addDirectiveValue()`, `addHash()`, `removeDirective()/withoutDirective()`, `withNonce()`, `reportOnly()` возвращают новый экземпляр. `addNonce(string $directive): string` генерирует base64 nonce, сохраняет его в политике (повторный вызов вернёт тот же nonce) и добавляет `'nonce-...'` в директиву.

```php
use Renesans\Security\ContentSecurityPolicy;

$policy = (new ContentSecurityPolicy())
    ->directive('default-src', ['self'])
    ->directive('script-src', "self 'strict-dynamic' https://cdn.example.com")
    ->addHash('script-src', 'sha256', base64_encode(hash('sha256', 'inline', true)))
    ->directive('style-src', "'self'")
    ->directive('object-src', "'none'")
    ->directive('base-uri', "'self'")
    ->directive('form-action', "'self'")
    ->directive('frame-ancestors', "'none'")
    ->directive('report-uri', '/csp-report')
    ->directive('report-to', 'csp-endpoint')
    ->directive('sandbox', ['allow-scripts', 'allow-forms'])
    ->directive('upgrade-insecure-requests');

$nonce = $policy->addNonce('script-src');
$headerValue = $policy->toString();
$reportOnly = $policy->reportOnly(); // Content-Security-Policy-Report-Only
```

- Поддерживаются любые валидные имена директив (`default-src`, `script-src`, `style-src`, `img-src`, `font-src`, `connect-src`, `object-src`, `base-uri`, `form-action`, `frame-ancestors`, `upgrade-insecure-requests`, `report-uri`, `report-to`, `sandbox`, `require-trusted-types-for`, ...).
- Значения принимаются списком или строкой, разделённой пробелами; ключевые слова (`self`, `none`, `unsafe-inline`, `strict-dynamic`, ...) автоматически берутся в одинарные кавычки.
- Валидация запрещает CR/LF, `;`, управляющие символы, некорректные кавычки и произвольные токены. `fromString(string $header, bool $reportOnly = false)` разбирает и валидирует готовый заголовок.
- `CspNonce::generate()` — value object base64 nonce; `ContentSecurityPolicy::nonceValue()`, `hashValue()` — хелперы.
- `CspBuilder::strict()` — строгая политика (`default-src 'self'`, `frame-ancestors 'none'`, без `unsafe-inline`, `upgrade-insecure-requests`); `CspBuilder::default()` — разумная базовая политика с `frame-ancestors 'self'` и `style-src 'self' 'unsafe-inline'`.

## PermissionsPolicy

Immutable/fluent builder заголовка `Permissions-Policy`:

```php
use Renesans\Security\PermissionsPolicy;

$policy = (new PermissionsPolicy())
    ->feature('camera')                              // camera=()
    ->disable('microphone')                          // microphone=()
    ->allowSelf('geolocation')                       // geolocation=(self)
    ->allowAll('fullscreen')                         // fullscreen=*
    ->feature('payment', ['self', 'https://pay.example.com']);

$policy->toString(); // camera=(), microphone=(), geolocation=(self), fullscreen=*, payment=(self "https://pay.example.com")
$parsed = PermissionsPolicy::fromString($policy->toString());
```

Пустой allowlist (или строка `''`/`'()'`/`'none'`) → `()`, `'self'` → `(self)`, `'*'` → `*`, origin → в кавычках. Валидируются имена фич, origins и структура скобок/кавычек; ошибки — `InvalidSecurityHeaderException`.

## TrustedProxies и ClientIpResolver

```php
use Renesans\Security\ClientIpResolver;
use Renesans\Security\TrustedProxies;

$proxies = new TrustedProxies(
    proxies: ['10.0.0.0/8', '192.0.2.10', '2001:db8::/32', '::1'],
    excluded: ['10.10.0.0/16'],
);

$proxies->isTrusted('10.0.0.5');          // true
$proxies->isTrusted('10.10.1.2');         // false (исключение)
$proxies->isTrusted('::ffff:10.0.0.5');   // true (IPv4-mapped IPv6 нормализуется)

$resolver = new ClientIpResolver($proxies);

$clientIp = $resolver->clientIp($request); // 'unknown' если REMOTE_ADDR отсутствует/невалиден
$scheme = $resolver->scheme($request);     // 'http'|'https'
$isSecure = $resolver->isSecure($request);
$host = $resolver->host($request);
$port = $resolver->port($request);
```

Поведение:

- `TrustedProxy` принимает IPv4/IPv6 адрес или CIDR, валидирует префикс (`0..32` / `0..128`), нормализует network-адрес и IPv4-mapped IPv6; ошибки — `InvalidProxyException`.
- `TrustedProxies` поддерживает список прокси и исключений; повторный вызов `isTrusted()` — строка.
- `ClientIpResolver` читает `REMOTE_ADDR` из server params через `RemoteAddress`. Если адрес отсутствует или невалиден — `clientIp()` возвращает `'unknown'`, `scheme()`/`host()`/`port()` используют только URI/server params, заголовки не доверяются.
- Если `REMOTE_ADDR` не входит в `TrustedProxies`, `Forwarded`, `X-Forwarded-For`, `X-Real-IP`, `X-Forwarded-Proto`, `X-Forwarded-Host`, `X-Forwarded-Port` полностью игнорируются.
- Второй аргумент конструктора — `$headerMode` (по умолчанию `ClientIpResolver::HEADER_STRICT`): `strict` доверяет заголовкам только если присутствует **ровно одно семейство** (`Forwarded`, `X-Forwarded-*`, `X-Real-IP`); при одновременном наличии разных семейств заголовки не доверяются (берётся `REMOTE_ADDR`/URI). Явные режимы `HEADER_FORWARDED`, `HEADER_X_FORWARDED`, `HEADER_X_REAL_IP` фиксируют одно семейство; неизвестный режим — `InvalidArgumentException`.
- `Forwarded` (RFC 7239) и `X-Forwarded-For` разбираются справа налево, trusted-hop-ы пропускаются, возвращается первый недоверенный адрес (защита от spoofing левых значений); поддерживаются несколько элементов, quoted/escaped значения, IPv6 `[addr]:port`, IPv4 `addr:port`, `unknown` и `_obfuscated`. При наличии хотя бы одного некорректного элемента `X-Forwarded-For` игнорируется целиком. Автоматического fallback `X-Real-IP` при пустом `X-Forwarded-For` больше нет — `X-Real-IP` используется только в режиме `HEADER_X_REAL_IP`.
- Схема: `Forwarded: proto=` (крайний правый элемент с `proto`), иначе `X-Forwarded-Proto` (крайнее правое значение), иначе URI/server params. `host`/`port`: `Forwarded: host=`, `X-Forwarded-Host` (крайнее правое), `X-Forwarded-Port`, затем URI/Host. `host()` возвращает хост без порта, `port()` — порт (по умолчанию 443 для https и 80 для http).
- **BC-миграция:** прежний приоритет `Forwarded`/`X-Forwarded-For`/fallback `X-Real-IP` заменён `HEADER_STRICT`. Если прокси/балансировщик добавляет несколько семейств заголовков (например, `Forwarded` и `X-Forwarded-*` или `X-Forwarded-For` и `X-Real-IP`), rate limit/scheme/host начнут использовать `REMOTE_ADDR`/URI; выберите явный режим: `new ClientIpResolver($proxies, ClientIpResolver::HEADER_X_FORWARDED)` (или `HEADER_FORWARDED`/`HEADER_X_REAL_IP`).
- `ForwardedHeader::parse()` бросает `ForwardedHeaderException` на malformed-заголовки (CR/LF, незакрытые кавычки, дубли параметров, некорректные node/proto/host/port); `tryParse()` возвращает `null`; `ForwardedElement` содержит `for`, `by`, `proto`, `host` и методы `forIp()/forPort()/byIp()/byPort()`.

## Интеграция с rate-limit и auth

`Renesans\RateLimit\ClientIpRateLimitKeyResolver` (живёт в пакете `renesans/rate-limit`) реализует `RateLimitKeyResolverInterface` и использует `ClientIpResolver`:

```php
use Renesans\RateLimit\CallableKeyResolver;
use Renesans\RateLimit\RateLimitKeyResolverInterface;
use Renesans\RateLimit\RateLimitMiddleware;
use Renesans\RateLimit\RateLimitRule;
use Renesans\RateLimit\UserOrIpKeyResolver;
use Renesans\RateLimit\ClientIpRateLimitKeyResolver;
use Renesans\Security\ClientIpResolver;
use Renesans\Security\TrustedProxies;

$ipResolver = new ClientIpResolver(new TrustedProxies(['10.0.0.0/8']));

// Вариант 1: готовый адаптер
$keyResolver = new ClientIpRateLimitKeyResolver($ipResolver);

// Вариант 2: callable-ключ на основе ClientIpResolver
$keyResolver = new CallableKeyResolver(
    static fn (ServerRequestInterface $request): string => $ipResolver->clientIp($request),
);

// UserOrIpKeyResolver: сначала AuthContext/user_id, затем наш fallback
$userOrIp = new UserOrIpKeyResolver(
    userIdResolver: null,
    fallback: $keyResolver,
);

$middleware = new RateLimitMiddleware(
    limiter: $limiter,
    rule: new RateLimitRule('login', 5, 60),
    keyResolver: $userOrIp,
);
```

`UserOrIpKeyResolver` без собственного `userIdResolver` сам читает `Renesans\Auth\AuthContext` из атрибутов запроса и `user_id`, а при отсутствии пользователя обращается к переданному fallback. Для auth-middleware (`AuthMiddleware`, `RequireAuthMiddleware` из `renesans/auth`) `SecurityHeadersMiddleware` можно ставить outermost-слоем стека, чтобы заголовки и nonce применялись к ответам, включая 401/403/429:

```php
$stack = new MiddlewareDispatcher([
    new SecurityHeadersMiddleware($options, $ipResolver),
    $authMiddleware,
    $rateLimitMiddleware,
    $handler,
]);
```

Nonce из `SecurityHeadersMiddleware::nonceFromRequest($request)` можно использовать при рендере HTML/JSONP в handler-е или в шаблонах.

## Сервис-провайдер

[`SecurityServiceProvider`](../application-bindings/src/Security/SecurityServiceProvider.php) собирает `TrustedProxies`, `ClientIpResolver`, `SecurityHeadersOptions`, `SecurityHeadersMiddleware` и `ClientIpRateLimitKeyResolver` из секции `security`. Провайдер ленив (валидация прокси/заголовков и построение middleware выполняются при `get()`) и уважает готовые сервисы контейнера или объекты в `security.trusted_proxies`, `security.client_ip_resolver`, `security.options`, `security.middleware`, `security.rate_limit_key_resolver`.

```php
<?php

declare(strict_types=1);

use Renesans\Application\Application;
use Renesans\Config\Config;
use Renesans\Config\Env;
use Renesans\Security\SecurityHeadersMiddleware;
use Renesans\Bindings\Security\SecurityServiceProvider;

$app = new Application(__DIR__, new Config([
    'security' => [
        'trusted_proxies' => ['10.0.0.0/8', '::1'],
        'excluded_proxies' => ['10.10.0.0/16'],
        'csp' => 'strict', // 'strict' | 'default' | header-строка | ContentSecurityPolicy | массив директив | false/null
        'csp_nonce_directives' => ['script-src', 'style-src'],
        'hsts' => true,
        'hsts_max_age' => 31536000,
        'hsts_include_subdomains' => true,
        'hsts_preload' => false,
        'hsts_always' => false,
        'x_content_type_options' => true,
        'frame_options' => 'DENY',
        'referrer_policy' => 'strict-origin-when-cross-origin',
        'permissions_policy' => [
            'camera' => '',
            'geolocation' => ['self'],
            'fullscreen' => '*',
        ],
        'cross_origin_opener_policy' => 'same-origin',
        'cross_origin_embedder_policy' => null,
        'cross_origin_resource_policy' => 'same-origin',
        'xss_protection' => '0',
        'remove_server_header' => true,
        'remove_powered_by' => true,
        'custom_headers' => ['X-Custom' => 'value'],
        'override_existing' => false,
    ],
]), new Env());

$app->register(new SecurityServiceProvider());
$app->boot();

$middleware = $app->get(SecurityHeadersMiddleware::class);
```

- `security.trusted_proxies` также принимает готовый `TrustedProxies`. Если ключ отсутствует, список прокси берётся из `rate_limit.trusted_proxies` / `rate_limits.trusted_proxies` / `auth.rate_limits.trusted_proxies`, затем пустой. `excluded_proxies` (алиас `trusted_proxies_excluded`) — исключения для `TrustedProxies`.
- `csp`: `'strict'` (`CspBuilder::strict()`), `'default'` (`CspBuilder::default()`), `true` (= strict), `false`/`null` (выключен), готовая `ContentSecurityPolicy`, строка заголовка или массив директив. `permissions_policy`: готовая `PermissionsPolicy`, строка заголовка, массив фич или `false`/`null`.
- Булевы ключи (`hsts*`, `x_content_type_options`, `remove_server_header`, `remove_powered_by`, `override_existing`), enum-строки (`frame_options`, `referrer_policy`, `cross_origin_*_policy`, `xss_protection`) и `custom_headers`/`csp_nonce_directives` валидируются `SecurityException` (`InvalidSecurityHeaderException`/`InvalidProxyException` для значений заголовков и прокси).
- Регистрируются `TrustedProxies::class`, `ClientIpResolver::class`, `SecurityHeadersOptions::class`, `SecurityHeadersMiddleware::class`, `ClientIpRateLimitKeyResolver::class` (синглтоны). Провайдер вынесен в [`renesans/application-bindings`](../application-bindings/README.md); для него нужны `renesans/application`, `renesans/config`, `renesans/di` и `renesans/rate-limit`.

## Fuzz и conformance

`packages/security/tests/FuzzConformanceTest.php` содержит детерминированный fuzz-набор (фиксированные seed и корпус мутаций: битовые/байтовые вставки, удаления, дублирование, усечение, переполнения, интересные символы) для публичных парсеров:

- `Renesans\Cookie\CookieParser::parseCookieHeader()` / `parseSetCookieHeader()`;
- `Renesans\Http\Message\Uri` (парсинг, строковые формы, геттеры);
- `Renesans\WebAuthn\CborDecoder::decode()` и `CoseKey::fromCbor()`;
- `Renesans\Jwt\Base64Url::decode()`;
- `Renesans\Security\ForwardedHeader::parse()` / `tryParse()`;
- `Renesans\Security\ContentSecurityPolicy::fromString()`;
- `Renesans\Security\PermissionsPolicy::fromString()`;
- конструкторов `Renesans\Http\Message\ServerRequest` / `MessageTrait` (заголовки).

Проверяется отсутствие PHP warnings/notices/deprecations/fatal (через `set_error_handler`), допустимость только типизированных исключений пакетов, разумное время и память. Всего ~27 тысяч итераций; полный прогон fuzz-теста занимает менее секунды-двух на обычной машине.

Conformance-тесты (`ContentSecurityPolicyTest`, `PermissionsPolicyTest`, `SecurityHeadersOptionsTest`, `SecurityHeadersMiddlewareTest`, `ForwardedHeaderTest`, `TrustedProxyTest`, `ClientIpResolverTest`) покрывают заголовки, статус/тело/`Set-Cookie`, существующие заголовки и `overrideExisting`, CSP strict/directives/nonce/report-only/инъекции, HSTS HTTPS/HTTP/trusted proxy, Permissions-Policy, IPv4/IPv6 CIDR и исключения, spoofed `Forwarded`/`X-Forwarded-For`, цепочки прокси, порты и IPv6-хосты.

## Тесты

```bash
docker compose exec -T php ./vendor/bin/phpunit --testsuite Security
docker compose exec -T php ./vendor/bin/phpstan analyse --memory-limit=1G packages/security
```
