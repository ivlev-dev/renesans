# Renesans

[![CI](https://github.com/ivlev-dev/renesans/actions/workflows/ci.yml/badge.svg)](https://github.com/ivlev-dev/renesans/actions/workflows/ci.yml)
[![Release](https://img.shields.io/badge/release-v0.1.0-blue)](https://github.com/ivlev-dev/renesans/releases)
[![PHP](https://img.shields.io/badge/PHP-8.6-777BB4?logo=php&logoColor=white)](https://www.php.net/)

**Renesans** — асинхронный backend-фреймворк для **PHP 8.6**: монорепозиторий Composer-пакетов
`renesans/*`, собственный event loop и корутины, собственные сетевые серверы и клиенты,
ORM, миграции, очереди, планировщик, полноценный auth/security-стек, наблюдаемость и готовый
каркас приложения.

- **Лицензия:** [MIT](LICENSE).
- **Позиционирование:** **API-only** — фреймворк для JSON/HTTP API, WebSocket и фоновых задач.
  Шаблонизатор и HTML-слой не входят в ядро (в планах — отдельный асинхронный шаблонизатор).
- **Деплой:** поддерживается собственный runtime [`renesans/runtime`](packages/runtime/README.md)
  (PHP CLI-процессы, graceful shutdown/reload, TLS-reload). Адаптеров PHP-FPM/RoadRunner и
  аналогов нет.
- **Версия:** `0.1.0` (релиз 2026-12-31); текущая линия пакетов — `0.1.0`, изменения после
  релиза — в `[Unreleased]` [`CHANGELOG.md`](CHANGELOG.md) (76 пакетов).
- **Документация:** [`docs/`](docs/index.md) (MkDocs-сайт), [`README.en.md`](README.en.md)
  (English overview), [`docs/en/`](docs/en/index.md) (English guides).

## Содержание

- [Ключевые возможности](#ключевые-возможности)
- [Требования](#требования)
- [Установка и запуск](#установка-и-запуск)
- [Быстрый старт](#быстрый-старт)
- [Архитектура и жизненный цикл](#архитектура-и-жизненный-цикл)
- [HTTP-сервер и прикладной HTTP-слой](#http-сервер-и-прикладной-http-слой)
- [База данных, миграции, сиды и ORM](#база-данных-миграции-сиды-и-orm)
- [Кэш, Redis и HTTP response cache](#кэш-redis-и-http-response-cache)
- [Аутентификация, авторизация и безопасность](#аутентификация-авторизация-и-безопасность)
- [Валидация, переводы, сериализация и OpenAPI](#валидация-переводы-сериализация-и-openapi)
- [Почта, шаблоны и уведомления](#почта-шаблоны-и-уведомления)
- [Очереди, планировщик и события](#очереди-планировщик-и-события)
- [Наблюдаемость и отладка](#наблюдаемость-и-отладка)
- [WebSocket и realtime](#websocket-и-realtime)
- [Webhooks](#webhooks)
- [Feature flags](#feature-flags)
- [Файловые системы, WebDAV, поиск, шифрование и state machine](#файловые-системы-webdav-поиск-шифрование-и-state-machine)
- [Консоль и DX](#консоль-и-dx)
- [Каркас приложения (skeleton)](#каркас-приложения-skeleton)
- [Тестирование, линтеры и CI](#тестирование-линтеры-и-ci)
- [Бенчмарки и пороги](#бенчмарки-и-пороги)
- [Production-чек-лист](#production-чек-лист)
- [Ограничения и планы](#ограничения-и-планы)
- [Пакеты](#пакеты)
- [Структура репозитория](#структура-репозитория)

## Ключевые возможности

### Рантайм и сеть

- **Нативный Polling API PHP 8.6** (`Io\Poll\Context`, `Watcher`, `Event`, `Backend`) — event loop
  [`renesans/event-loop`](packages/event-loop/README.md) без C-расширений и без `stream_select()`.
- **Fiber-корутины** [`renesans/coroutine`](packages/coroutine/README.md): `async`/`go`/`await`,
  `Future`, `Deferred`, `Channel`, `Mutex`, `Semaphore`, `WaitGroup`, `TaskGroup`, отмена.
  Текущая корутина/цикл хранятся Fiber-локально: [`Loop::scoped()`](packages/event-loop/README.md)
  и `CoroutineContext`/`LoopContext` изолируют корутины на разных циклах без глобального состояния.
- **TCP/TLS-сервер** [`renesans/server`](packages/server/README.md): non-blocking, backpressure,
  таймауты, `reusePort`, TLS 1.2/1.3, ALPN; `UdpSocket`/`UdpDatagram` для неблокирующего UDP.
- **HTTP/1.1 и HTTP/2** [`renesans/http`](packages/http/README.md) (метапакет),
  [`renesans/http-core`](packages/http-core/README.md) (router/middleware/CORS/static/SSE) и
  [`renesans/http-server`](packages/http-server/README.md) (`HttpServer`, транспорт HTTP/1.1 и
  HTTP/2), [`renesans/http2`](packages/http2/README.md): h2c, TLS/ALPN, server push,
  chunked/streaming, сжатие `gzip`/`deflate`/`zstd`/`brotli`, Server-Sent Events
  (`SseEvent`/`SseResponse`), Range/ETag, precompressed-статика, slowloris-защита. Оба HTTP-пакета
  используют namespace `Renesans\Http\` без дублирования классов.
- **HTTP-клиент** [`renesans/http-client`](packages/http-client/README.md): PSR-18, HTTP/1.1 и
  HTTP/2 (ALPN/h2c/Upgrade/push), асинхронный DNS с кешем и coalescing, пул соединений, лимиты
  активных соединений, idle-sweep, streaming, редиректы, таймауты.
- **QUIC + TLS 1.3 + HTTP/3 + WebTransport** [`renesans/quic`](packages/quic/README.md):
  QUIC v1 connection поверх UDP ([`UdpSocket`](packages/server/README.md)): Initial/Handshake/
  1-RTT protection, TLS 1.3 handshake (X25519, ECDSA/Ed25519/RSA-PSS CertificateVerify, KeyUpdate,
  PSK/session tickets, mTLS), CRYPTO/STREAM reassembly, ACK, Version Negotiation, DATAGRAM,
  Retry/anti-amplification/PTO, loss detection, flow control, `RESET_STREAM_AT`, congestion
  window + pacing (`CongestionController`/`Pacer`), CID rotation и `PATH_CHALLENGE`/migration;
  HTTP/3 (SETTINGS, HEADERS/DATA, QPACK dynamic/Huffman, GOAWAY/cancel) и WebTransport-h3
  draft-17 (extended CONNECT, WT_STREAM 0x41, uni 0x54, потоки, HTTP Datagrams,
  flow-control/blocked capsules, DRAIN/CLOSE, reset propagation, буферизация ранних потоков/
  датаграмм), а также WebTransport over HTTP/2 по draft-ietf-webtrans-http2-16
  (`Http2WebTransportAdapter` + `Http2Connection` на примитивах `renesans/http2`,
  `StreamByteTransport`/`ServerConnectionByteTransport`, `WebTransportHttp2Settings`/
  `WebTransportInit`, `WebTransportCapsule` с WT_STREAM/RESET_STREAM/STOP_SENDING/DATAGRAM/
  flow-control capsules на одном extended CONNECT stream, `Http2WebTransportServer` поверх
  `Connection`/event loop и хук `HttpServer::onWebTransport()`); 0-RTT с replay protection,
  включая приём аутентифицированных 0-RTT STREAM/запросов в HTTP/3
  (`QuicConnection::isEarlyDataAuthenticated()`), pre-auth Initial/Handshake не доставляются.
  Ограничения WebTransport over HTTP/2: draft-16 не финальный RFC (коды ошибок 0xTBD
  отображены на 0x100..0x102); нет полного HTTP/2 priority scheduler (PRIORITY
  валидируется/сохраняется); при установленном `HttpServer::onWebTransport()` все h2-
  соединения сервера уходят в обработчик (обычные PSR HTTP/2 на нём одновременно не
  обслуживаются, HTTP/1.1 работает); mid-connection обновления стандартных SETTINGS не
  пересоздают FrameParser/HPACK decoder (WT-лимиты работают). Подробности — в
  `packages/quic/README.md`.
- **DNS** [`renesans/dns`](packages/dns/README.md): wire-кодек и корутиновый UDP/TCP-клиент с
  положительным/отрицательным кешем TTL, coalescing и переиспользованием сокетов.
- **WebSocket** [`renesans/websocket`](packages/websocket/README.md): RFC 6455 сервер/клиент,
  `ws://`/`wss://`, проверка `Origin` и аутентификация до `101`, комнаты/presence/broadcast,
  pub/sub-мост для нескольких воркеров.
- **Server-Sent Events (SSE):** [`SseEvent`/`SseResponse`](docs/guides/sse.md) поверх `StreamingBody`
  для HTTP/1.1 и HTTP/2 — многострочные события, `id`/`event`/`retry`, JSON-события, комментарии,
  `Last-Event-ID` и инкрементальная отдача без буферизации.

### Приложение и API

- **Application/DI/Config** [`application`](packages/application/README.md),
  [`di`](packages/di/README.md), [`config`](packages/config/README.md): провайдеры, сервис-контейнер
  PSR-11 с `singleton`/`scoped`/`transient` и async-фабриками, request scope на каждый
  HTTP-запрос/HTTP-2 stream, конфиг-кэш `config:cache`/`config:clear`.
- **PSR-15 pipeline:** middleware, error boundary внутри pipeline, Problem Details (RFC 9457),
  request context, lifecycle-события.
- **Router:** группы/префиксы, именованные маршруты и генерация URL, per-route middleware,
  контроллеры `[Class::class, 'method']`, резолв аргументов (route/query, PSR-7, DI-сервисы,
  DTO через `RequestMapper`, валидация).
- **CORS, multipart/form-data** (включая файлы и вложенные имена), **content negotiation** и
  автоматическая JSON-сериализация ответов.
- **OpenAPI 3.1:** генерация из роутера/DTO/атрибутов, Swagger UI, **runtime-валидация запросов
  и ответов**, версионирование API и заголовки депрекаций.
- **Maintenance mode**, dev/prod error renderer, профайлер запросов и debug toolbar.
- **Health/readiness**, метрики Prometheus, W3C tracing + OTLP, структурированные логи,
  access log, инструментация БД/Redis/очередей/HTTP-клиента.

### Данные

- **Драйверы БД без PDO/ext-mongodb:** PostgreSQL, MySQL, SQLite (worker-процессы), MongoDB.
  Пулы соединений, транзакции/savepoints, TLS (PostgreSQL/MySQL/Redis/MongoDB), SCRAM,
  prepared statements с LRU-кешем.
- **ORM** [`renesans/orm`](packages/orm/README.md): DataMapper, атрибуты/XML, `#[Embedded]`,
  identity map, lazy-прокси/коллекции, батч-загрузка связей (устранение N+1), батчевый
  multi-row INSERT, `QueryBuilder` SELECT/UPDATE/DELETE, критерии/операторы, пагинация,
  кастомные репозитории, soft delete, оптимистичная блокировка.
- **Миграции, сиды и фабрики:** `migrate`, `migrate:fresh`, `migrate:reset`, `migrate:refresh`,
  `migrate:rollback`, `migrate:status`, `migrate:diff`, `db:seed`/`migrate:seed`, `make:seeder`;
  `Factory<T>`, `Fake`, `FactoryRegistry` в `renesans/testing`.
- **Кэш:** PSR-6/PSR-16, Memory/File/Redis, безопасная сериализация с allowlist классов,
  батчевые операции (`MGET`/`MSET`/pipeline), теги, single-flight `getOrSet()`, Redis-backed
  HTTP response cache.
- **Feature flags:** allow/deny, детерминированный rollout, варианты; хранилища Array/Memory/
  JSON-файл/Redis/БД и аудит мутаций.

### Безопасность и auth

- **Auth-стек:** сессии, cookie (HMAC-подпись, ротация), CSRF, rate limiting (fixed/sliding/
  token bucket, in-memory/Redis/SQL), guards (session/JWT/API-token/remember-me + реестр
  именованных и кастомных guard'ов), RBAC (`renesans/auth-rbac`: иерархия ролей, wildcard, кэш,
  in-memory и БД-реестр; Gate), общие контракты `renesans/auth-contracts` (`UserInterface`,
  `AuthException`, `AuthorizationException`), audit log (`renesans/auth-audit`), API-токены,
  сброс пароля, подтверждение email, 2FA (TOTP/HOTP + recovery), WebAuthn/passkeys, OAuth2
  server/client, OIDC provider/relying party.
- **Криптография:** Argon2id, AEAD XChaCha20-Poly1305 с ротацией ключей, JWT/JWS с whitelist
  алгоритмов, JWKS, обязательным `exp` и минимальной длиной HMAC-секретов.
- **Security-дефолты:** security headers/CSP/HSTS, доверенные прокси и корректный разбор
  `X-Forwarded-For`, защита от SSRF (webhooks, IP pinning), path traversal, XXE, CL/TE smuggling,
  CRLF/control-экранирование в логах; общий SSRF-блоклист `renesans/network-policy`
  (`Renesans\NetworkPolicy\IpAddressPolicy`) используется `FetchUrlPolicy` (quic),
  `EndpointAddressPolicy` (oidc) и `SafeWebhookUrlPolicy` (webhooks); CORS fail-fast на
  wildcard+credentials, OIDC HTTPS-only
  issuer/endpoints и `allowedEndpointHosts`, non-redirecting/IP-pinning HTTP-транспорт
  (`NonRedirectingHttpClientInterface` + `AddressFilteringHttpClientInterface` /
  `withAddressFilter()`, `EndpointAddressPolicy`, все `3xx` отклоняются, marker-only клиенты
  отклоняются без `allowUnsafeRedirectingClient`, `PolicyAwareDiscoveryCacheInterface`/`getForPolicy()`,
  перевалидация discovery-кеша под текущие опции с удалением отравленных записей и повторная
  обёртка транспорта без ослабления политики),
  WebSocket Hub fail-closed (`allowAnonymous: false`),
  webhooks с привязкой `webhookId` к HMAC/`v1=` и replay store, неблокирующими ретраями
  (`delay` в корутине/отложенный `nextAttemptAt`) и транзитным retry для
  `WebhookDnsResolutionException` (`allow_private=true` не открывает metadata/link-local/
  special-range); TLS по умолчанию для удалённых
  БД/Redis/MongoDB, HTTPS для Qdrant/Manticore/S3; QUIC hardening (TLS-проверка по системным CA
  с обязательным `serverName` и только явным `insecure: true`, `maxIdleTimeout=30s`,
  Retry/rate-limit/лимиты соединений/входящих стримов/frame-level/anti-amplification/SAN-only,
  enforced idle timeout/PTO limit, coalesced-датаграммы/PN>2³², `FetchUrlPolicy` — только global
  unicast через общий `IpAddressPolicy` с проверкой всех A/AAAA и IP pinning); fail-closed
  дефолты: неявный memory-store rate-limit в production запрещён (`allow_implicit_memory` —
  opt-in), `TwoFactorManager::create()` без общего `TimeStepStoreInterface` бросает
  `InsecureTimeStepStoreException`, introspection deny-by-default (`introspectionClients`),
  атомарная ротация refresh (`consumeByHash`), OIDC JWKS cooldown 30 с; JWT pinned `alg`/`typ`;
  TOTP-секреты шифруются at rest (fail-closed); remember-me tombstones; password reset/email
  verification anti-enumeration с выровненной последовательностью операций хранилища;
  `ConfigCache` без `ext-posix` fail-closed (явный небезопасный opt-in
  `allowInsecureMissingPosixFallback(true)` использует `getmyuid()`); Swagger UI `5.36.0` с SRI.
- **Секреты:** обязательные пароли сервисов в Docker Compose, `requirepass` для Redis, TLS по
  умолчанию для удалённых БД/Redis/MongoDB, HTTPS по умолчанию для Qdrant/Manticore/S3,
  маскирование секретов в логах и debug-выводе, экранирование CR/LF/control в `LineFormatter`,
  шифрование TOTP-секретов at rest (`APP_KEY` в skeleton, fail-closed), защита кэшей
  `0700`/`0600`.

## Требования

- **PHP 8.6** (CLI, NTS в Docker-образе).
- Расширения: `curl`, `zip`, `intl`, `exif`, `gd`, `mbstring`, `pcntl`, `posix`, `openssl`,
  `sodium`, `gmp`, `sqlite3`, `pdo_sqlite`, `fileinfo`, `dom`, `libxml`, `xml`, `xmlreader`,
  `xmlwriter`, `simplexml`, `zlib`, `bz2`; для production/тестов также `inotify` (dev-server),
  `zstd`/`brotli` (сжатие), `imagick` (проверка окружения), `pcov` (coverage).
- Для разработки в репозитории: Docker + Docker Compose v2, `make`.

## Установка и запуск

### Docker (рекомендуется для разработки)

Сервисы `docker-compose.yml`: `php`, `postgres`, `mysql`, `mongo`, `redis`, `qdrant`, `manticore`.
Порты наружу не публикуются, сервисы доступны в сети `renesans`. **Пароли обязательны** —
`docker-compose.yml` использует `${VAR:?}`, а Redis запускается с `--requirepass`:

```bash
cp .env.example .env
for key in POSTGRES_PASSWORD MYSQL_PASSWORD MYSQL_ROOT_PASSWORD MONGO_PASSWORD REDIS_PASSWORD; do
  sed -i.bak "s|^${key}=.*|${key}=$(openssl rand -hex 32)|" .env && rm -f .env.bak
done

make up
make composer ARGS="install"
make test
```

Пакеты `renesans/*` не публикуются отдельно в Packagist: они доступны через path-репозиторий
`packages/*` этого монорепозитория (или git-тег `v0.1.0`); у каждого пакета есть `LICENSE` (MIT)
и `CHANGELOG.md` со ссылкой на корневой [`CHANGELOG.md`](CHANGELOG.md).

Проверить конфигурацию без запуска: `docker compose config -q`. Полезные цели:

```bash
make php                  # bash в контейнере php (/app)
make logs SERVICE=php     # логи
make test                 # PHPUnit (все пакеты)
make test-skeleton        # PHPUnit skeleton
make analyse              # PHPStan level 8
make lint                 # php -l всех PHP-файлов
make cs / make cs-fix     # PHP-CS-Fixer PSR-12
make deps-check           # проверка зависимостей пакетов
make docs-api             # перегенерация API Reference
```

### Автономный skeleton

`skeleton/` — готовое приложение; `skeleton/composer.json` настроен на path-репозитории
`../packages/*` и содержит все используемые пакеты:

```bash
cd skeleton
composer install
cp .env.example .env
# для 2FA задайте APP_KEY (>=32 символа); без него 2FA fail-closed
php bin/console list
php bin/console migrate
php bin/console serve
```

Если запускаете вне Docker, нужен PHP 8.6 CLI с перечисленными расширениями и Composer 2.
Каталог `vendor/` и `.env` не коммитятся.

## Быстрый старт

### Минимальное приложение

```php
<?php

declare(strict_types=1);

use Renesans\Application\Application;
use Renesans\Application\HttpKernel;
use Renesans\Config\Config;
use Renesans\Http\Message\Response;

$app = new Application(__DIR__, new Config([
    'app' => ['env' => 'development'],
    'http' => [
        'address' => '127.0.0.1:8080',
        'handler' => static fn ($request) => new Response(
            200,
            ['Content-Type' => 'text/plain'],
            'OK',
        ),
        'middleware' => [],
        'options' => ['keep_alive_timeout' => 10.0],
    ],
]));

$app->onShutdown(static function (): void {
    // освобождение ресурсов
});

(new HttpKernel($app))->run();
```

`Application` читает `.env` и `config/*.php` из `basePath`, поднимает DI-контейнер и
провайдеров из `app.providers`, а `HttpKernel` собирает `HttpServer` по секции `http.*`,
подключает request scope, error pipeline, lifecycle-события и корректно завершается по
`SIGTERM`/`SIGINT`. Полный список ключей `http.options`/`http.server_options` — в
[`packages/application/README.md`](packages/application/README.md) и
[`docs/guides/http-server.md`](docs/guides/http-server.md).

### Роутер, группы, именованные маршруты и middleware

```php
use Renesans\Http\Router;
use Renesans\Http\Message\Response;

$router = new Router();

$router->group('/api', function (Router $r): void {
    $r->get('/health', static fn (): array => ['status' => 'ok'])->name('health');
    $r->get('/users/{id:\d+}', [UserController::class, 'show'])
        ->name('users.show')
        ->middleware($authMiddleware);
}, [
    'middleware' => [$requestIdMiddleware],
    'namePrefix' => 'api.',
]);

$url = $router->route('api.users.show', ['id' => 42]); // /api/users/42
```

- Группы поддерживают вложенность, префикс пути, middleware и префикс имени.
- Порядок middleware: глобальные `HttpServer::use()` → middleware групп (снаружи внутрь) →
  per-route middleware → handler.
- Контроллеры: `[ClassName::class, 'method']`, `[object, 'method']`, `'Class@method'`,
  callable, PSR-15 handler.
- Аргументы контроллера резолвятся по типам/именам: параметры маршрута/query (с приведением
  типов), `ServerRequestInterface`, `UriInterface`, сервисы контейнера, DTO через `RequestMapper`
  + валидатор (`#[Valid]`, `ValidationException` → `422` Problem Details).
- Возврат массива/DTO/scalar/`null` сериализуется в JSON по `Accept`; XML подключается
  `CallbackFormatter`/`XmlEncoder`, неподдерживаемый `Accept` → `406`.
- `throwHttpExceptions()` превращает `404`/`405` в Problem Details; доступны
  `setNotFoundHandler()`/`setMethodNotAllowedHandler()`.
- `CorsMiddleware`/`CorsOptions`: точные origin, `*`, glob-паттерны, credentials, preflight.
- `MultipartParser`: поля и файлы `multipart/form-data` в HTTP/1.1 и HTTP/2, вложенные имена,
  лимиты, очистка `filename`; результаты в `getParsedBody()`/`getUploadedFiles()`.

### Обработка ошибок и Problem Details

`ErrorHandlingHandler` находится **внутри** PSR-15 pipeline: исключение handler'а или middleware
превращается в `Response` на соответствующий слой, поэтому внешние middleware (security headers,
cookies, request-id, tracing) выполняют пост-обработку и на ошибках.

- `ExceptionMapper` и `ProblemDetails` формируют `application/problem+json` (RFC 9457):
  `ValidationException` → `422` (+ `errors`), `AuthenticationException` → `401`,
  `AuthorizationException`/`ForbiddenException` → `403`, `NotFoundException` →
  `404`, `MethodNotAllowedException` → `405` (+ `Allow`), `HttpException` → свой статус,
  `UnsupportedMediaTypeException` → `415`, прочие → `500`.
- В production generic `500` не раскрывает сообщение/стектрейс; `setErrorDebug(true)` /
  `http.error_debug` / `app.debug` добавляет `trace` и `exception`.
- Для браузерных запросов в debug доступен HTML error renderer (`Renesans\Http\Dev\HtmlErrorRenderer`),
  в production — безопасная страница/JSON; секреты в request headers/context маскируются.
- Lifecycle-события `RequestReceived`, `RequestFailed`, `RequestHandled` публикуются и для
  HTTP/1.1, и для HTTP/2, включая pushed-потоки; для upgrade-handshake события не публикуются.

### Versioning, OpenAPI и runtime-валидация

```php
use Renesans\Http\Versioning\ApiVersionMiddleware;
use Renesans\Http\Versioning\ApiVersionMiddlewareOptions;
use Renesans\OpenApi\OpenApiValidationMiddleware;
use Renesans\OpenApi\OpenApiValidationOptions;

$server->use(new ApiVersionMiddleware(new ApiVersionMiddlewareOptions(
    supported: ['1', '2'],
    deprecated: ['1' => '2027-01-01'],
    default: '2',
)));

$server->use(new OpenApiValidationMiddleware(
    new \Renesans\OpenApi\OpenApiRequestValidator($openApiDocument),
    new OpenApiValidationOptions(mode: 'enforce', validateResponse: true),
));
```

- `ApiVersionResolver` определяет версию из `X-API-Version`, параметра `version=` в `Accept`
  или path-префикса `/api/v1`; `ApiVersionMiddleware` проверяет supported/deprecated, добавляет
  `X-API-Version`, заголовки `Deprecation`/`Sunset`/`Link`/`Warning`, возвращает `406` Problem
  Details для неподдерживаемой версии. `DeprecationMiddleware` задаёт депрекацию для отдельных
  маршрутов/предикатов.
- `OpenApiRequestValidator` проверяет path/query/header/cookie-параметры и JSON-тело по OpenAPI
  3.1 (включая `$ref`, `allOf/oneOf/anyOf`, `nullable`, `additionalProperties`, форматы),
  поддерживает `enforce`/`log`-режимы, `ignorePaths`, `validateResponse` и возвращает `400/422`
  Problem Details. Подробности — в [`docs/guides/openapi.md`](docs/guides/openapi.md) и
  [`packages/openapi/README.md`](packages/openapi/README.md).

### Upgrade через middleware и maintenance mode

WebSocket/HTTP Upgrade проходит через тот же PSR-15 pipeline глобальных middleware, что и
обычный запрос: `AuthMiddleware`, `SessionMiddleware`, `RateLimitMiddleware`, security headers,
request-id, tracing. Middleware может отклонить handshake обычным ответом (`401`/`403`/`429`) —
тогда `101` не отправляется. Для новых протоколов используйте `UpgradeHandlerInterface` и
`UpgradeContext::afterUpgrade()`; legacy `onUpgrade(callable)` сохранён (подробности и примеры —
в [`packages/http/README.md`](packages/http/README.md)).

`MaintenanceMiddleware` + `MaintenanceMode` возвращают `503` с `Retry-After` (JSON или HTML),
поддерживают bypass по IP/CIDR, trusted proxies, `exceptPaths` (по умолчанию `/health*`), секрет
в header/query/cookie и файл-флаг/резолвер состояния. `ProfilerMiddleware` в debug-режиме
собирает профиль запроса, добавляет `X-Debug-Token`, внедряет debug toolbar в HTML-ответы и
отдаёт JSON профиля через `/_profiler/{token}` (в production — no-op).

## Архитектура и жизненный цикл

- **DI:** [`renesans/di`](packages/di/README.md) — PSR-11 `Container`, автовайринг, lifetime
  `singleton`/`scoped`/`transient`, атрибуты `#[Inject]`/`#[Singleton]`/`#[Scoped]`/`#[Transient]`,
  async-фабрики, `withScope()`, `isRegistered()`/`hasDefinition()`.
- **Request scope:** `ContainerRequestScope`/`RequestScopeInterface` оборачивает каждый HTTP/1
  keep-alive запрос, каждый HTTP/2 stream и upgrade-handshake; scoped-сервисы освобождаются
  после запроса даже при исключении.
- **Service providers:** `register()`/`boot()`; провайдеры и прикладные команды вынесены в
  `renesans/application-bindings` (`Renesans\Bindings\<Domain>\*`, `ConsoleKernel` —
  `Renesans\Bindings\Console\ConsoleKernel`): `Cache`, `Logger`, `Migrations`, `Orm`, `Queue`,
  `Scheduler`, `Csrf`, `Events`, `Features`, `Filesystem`, `Mailer`, `Observability`, `RateLimit`,
  `Security`, `Session`, `Webhooks`, `WebSocket`. Для всех перенесённых ServiceProvider'ов
  сохранены BC-алиасы старых FQCN (`autoload.files` в `renesans/application-bindings`), команды и
  `ConsoleKernel` алиасов не имеют. Провайдеры ленивы, читают конфиг и не
  перезаписывают явно зарегистрированные сервисы. Baseline слоёв в
  `scripts/check-package-dependencies.php` пуст: `application-bindings` — единственный
  интеграционный пакет, которому разрешено зависеть от `application`/`console`, а `redis` в 16
  пакетах объявлен через `suggest` (Redis-адаптеры опциональны).
- **События:** `renesans/events` совместим с PSR-14 (`EventDispatcherInterface`,
  `ListenerProviderInterface`, `StoppableEventInterface`), поддерживает подписчиков, приоритеты,
  wildcard, строковые/сервисные слушатели, async-доставку. `Renesans\Bindings\Events\EventServiceProvider` читает секцию
  `events.listeners/subscribers`. `Application` публикует `ApplicationBooting`,
  `ApplicationBooted`, `ApplicationShuttingDown`, `ApplicationShutdown`.
- **Конфигурация:** `Config` (dot-нотация), `Env`/`Dotenv`; `ConfigCache` компилирует итоговый
  конфиг в JSON-файл данных `storage/cache/config.json` (`format: 2`, `0700`/`0600`, атомарно,
  `allowed_classes=false`, отказ на замыканиях/ресурсах/объектах). Кэш никогда не подключается
  через `include`/`require`, отклоняется при symlink/чужом владельце/широких правах, старые
  PHP-кэши (`storage/cache/config.php`) игнорируются и требуют пересборки (старый файл удалите
  вручную); свежесть проверяется по `config/*.php` и `.env`/`.env.local`. Проверка владельца
  требует `ext-posix` (`posix_geteuid()`); без расширения кэш отключён fail-closed (`store()`/
  `compile()`/`load()` бросают `ConfigException`, `isFresh()` — `false`, `loadIfFresh()` — `null`),
  явный небезопасный opt-in — `ConfigCache::allowInsecureMissingPosixFallback(true)`
  (`getmyuid()` + POSIX mode bits, только для не-POSIX платформ/разработки).
- **Runtime:** [`renesans/runtime`](packages/runtime/README.md) — `WorkerInterface`, multi-worker
  через `SO_REUSEPORT`, рестарты с backoff (`maxRestarts=5` по умолчанию, `null` запрещён), memory
  limit по RSS, graceful stop, rolling reload по `SIGHUP` с `reloadTimeout=30`/`maxReloadAttempts=3`,
  перезагрузка TLS по `SIGUSR1`; адаптеры `HttpServerWorker`/`TcpServerWorker` —
  `Renesans\Application\Runtime\*` (в `renesans/application`), `Runtime` принимает
  `WorkerInterface` или callable `$workerAdapter`; примеры systemd/Docker — в
  `packages/runtime/examples/`.

Подробные архитектурные обзоры: [`docs/architecture/overview.md`](docs/architecture/overview.md),
[`application-di.md`](docs/architecture/application-di.md),
[`http-lifecycle.md`](docs/architecture/http-lifecycle.md),
[`auth-stack.md`](docs/architecture/auth-stack.md),
[`persistence.md`](docs/architecture/persistence.md).

## HTTP-сервер и прикладной HTTP-слой

### Сервер

- HTTP/1.1 и HTTP/2: h2c (prior knowledge и `Upgrade: h2c`), HTTPS с TLS/ALPN `h2`/`http/1.1`,
  server push через `PushRequest`/`setPushHandler()`, лимиты и таймауты заголовков/тела,
  `maxLeadingEmptyLines`, защита от slowloris (абсолютный deadline запроса), backpressure на
  приём тела HTTP/2 (`WINDOW_UPDATE` по мере потребления, watermark'и, инкрементальный парсер
  кадров, frame/header timeouts, лимит CONTINUATION). HTTP/1.1 закрывает smuggling (`TE` в
  HTTP/1.0 и `TE+CL` отклоняются `400`, `Content-Length` ответа сверяется с телом и удаляется при
  переходе на chunked); HTTP/2 валидирует connection-specific заголовки, `te` (только
  `trailers`), `content-length` и pseudo-заголовки, логирует ошибки через опциональный PSR-3
  logger (`HttpServer` конструктор/`setLogger()`); Router нормализует пути (`%2F` → `/`,
  схлопывание `.`/`..`) и ограничивает кэш методов allowlist/зарегистрированными методами.
- CORS: `CorsOptions(allowedOrigins: ['*'], allowCredentials: true)` отклоняется
  `InvalidArgumentException` (wildcard нельзя с credentials; при `allowCredentials` возвращается
  конкретный origin). HTTP/2-соединения и WebTransport over HTTP/2 используют общий слой
  `Renesans\Http2\Connection\*`; `HttpServer::onWebTransport()` передаёт h2-соединения в
  WebTransport-обработчик.
- Сжатие ответов `gzip`/`deflate`/`zstd`/`brotli` (`CompressionOptions`), precompressed-статика
  (`.br`/`.zst`/`.gz`), `StaticFileHandlerOptions` (`maxAge`, `staleWhileRevalidate`),
  Range/conditional-запросы, streaming-запросы/ответы (`StreamingBody`).
- `ResponseCacheMiddleware` — PSR-15 кеш ответов с `X-Cache`, TTL, `Vary`, обходом
  `Authorization`/`Cookie`; in-memory LRU (`MemoryResponseCacheStore`) или Redis-backed
  `RedisResponseCacheStore` (бакеты `Vary`, глобальный LRU, `clear`/`removeWhere`).
- `HttpServerOptions`/`ServerOptions` пробрасываются через `HttpKernel` полностью: TLS, `reusePort`,
  `maxConnections`, backlog, таймауты, HTTP/2-лимиты, compression. Поддерживаются `http.server`,
  `http.server_factory`, сервис `HttpServer::class` в DI.
- Безопасные дефолты: `readTimeout=15s`, `writeTimeout=30s`, `idleTimeout=60s`,
  `keepAliveTimeout=30s`, `requestHeaderTimeout=10s`, `requestBodyTimeout=30s`; TLS-сервер
  требует валидные цепочки/имена по умолчанию, минимальный TLS 1.2; `ServerOptions::allowInfiniteTimeouts`
  по умолчанию `false`, превышение лимита буфера чтения закрывает соединение
  (`LimitExceededException`), accept `EMFILE`/`ENFILE` обслуживается экспоненциальным backoff
  (метрики/`setAcceptErrorHandler()`); HTTP-клиент задаёт TLS floor 1.2+, отклоняет ответы с
  `TE+CL` (`ProtocolException`) и в HTTP/2 — connection-specific/`TE` кроме `te: trailers`.

### Middleware и статика

`MiddlewareDispatcher` реализует PSR-15; middleware можно добавлять через `HttpServer::use()`
или `HttpKernel`/конфиг. `StaticFileHandler` отдаёт статику с precompressed-сайдкарами и
эффективными заголовками кеширования.

## База данных, миграции, сиды и ORM

### Подключение и драйверы

```php
use Renesans\Database\Postgres\PostgresDriver;
use Renesans\Database\ConnectionPool;

$pool = new ConnectionPool(
    driver: new PostgresDriver(
        host: 'postgres',
        port: 5432,
        database: 'renesans',
        username: 'renesans',
        password: getenv('POSTGRES_PASSWORD'),
        sslMode: 'verify-full',
        sslRootCert: '/etc/ssl/certs/db-ca.pem',
    ),
    maxConnections: 16,
);
```

- **PostgreSQL** (`database-postgres`): wire protocol v3, SCRAM/MD5, `sslmode` `disable/allow/
  prefer/require/verify-ca/verify-full` (по умолчанию `verify-full` для удалённых хостов,
  `disable` для loopback/Unix; `allowInsecure=true`/`sslmode=disable` — явный dev opt-out),
  CA/сертификаты/ключи, именованные prepared statements с LRU-кешем и безопасным retry при
  `cached plan`/`26000`.
- **MySQL** (`database-mysql`): handshake v10, `caching_sha2`/native auth, TLS upgrade, те же
  дефолты `sslmode`, LRU prepared statements с `COM_STMT_CLOSE` при вытеснении/закрытии.
- **SQLite** (`database-sqlite`): отдельный worker-процесс на соединение, неблокирующие pipes,
  безопасная десериализация протокола.
- **MongoDB** (`mongodb`): BSON, OP_MSG, CRUD/aggregate, cursors, SCRAM-SHA-256, TLS (для
  удалённых хостов включён по умолчанию; `tls=false` — явный dev opt-out; `tlsCAFile`,
  `tlsCertificateKeyFile`, `tlsAllowInvalidCertificates`, `tlsInsecure`, SNI/peer_name),
  редактирование секретов в `__debugInfo()`.
- `ConnectionPool`: ожидание соединения, `acquireTimeout`, `idleTimeout`, `maxLifetime`,
  транзакции с закреплением за корутиной, вложенные savepoint'ы, `lastInsertId()` per-coroutine
  (без гонок между корутинами), типизированные исключения (unique/FK/deadlock).
- Ограничения: потоковых курсоров/стриминга `Result` пока нет — результат материализуется в
  массив; составные FK связи в ORM пока не поддерживаются.

### Миграции, сиды, фабрики

```bash
php bin/console migrate
php bin/console migrate:status
php bin/console migrate:rollback --steps=1
php bin/console migrate:fresh --force
php bin/console migrate:reset --force
php bin/console migrate:refresh --force
php bin/console migrate:diff --name=add_posts --dry-run
php bin/console make:migration add_posts_table
php bin/console db:seed --class=DatabaseSeeder --force
```

- `Migrator`: `migrate`, `rollback`, `status`, `fresh`, `reset`, `refresh`, `install`, dry-run,
  блокировки (PostgreSQL advisory/MySQL `GET_LOCK`/файл); pending перечитывается под блокировкой,
  `fresh()`/`wipe()` также под блокировкой (TOCTOU закрыт). `SchemaWiper` очищает схему для
  SQLite/PostgreSQL/MySQL; destructive-команды в production требуют `--force`.
- Сиды: `SeederInterface`/`Seeder`/`DatabaseSeeder`, `SeederRegistry`, `SeederRunner`
  (топологический порядок зависимостей, защита от циклов, логирование), команды `db:seed`,
  `migrate:seed`, `make:seeder`.
- Фабрики (`renesans/testing`): `Factory<T>` с `make()/create()/count()/state()/sequence()`,
  авто-заполнение `#[Column]` полей (включая embedded), `Fake` (seedable генератор без Faker),
  `FactoryRegistry`.

### ORM

```php
use Renesans\Orm\Attribute as ORM;

#[ORM\Entity(table: 'posts')]
final class Post
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column(type: 'integer')]
    public ?int $id = null;

    #[ORM\Column(length: 200)]
    public string $title = '';

    #[ORM\Embedded(prefix: 'author_')]
    public Author $author;
}

$posts = $em->getRepository(Post::class)->paginate(
    criteria: ['author.country' => ['IN' => ['RU', 'KZ']]],
    page: 2,
    perPage: 20,
    orderBy: ['id' => 'DESC'],
);
```

- `EntityManager`, `UnitOfWork`, identity map (`WeakReference` + амортизированная чистка),
  lazy-прокси и коллекции.
- **Устранение N+1:** коллекции `OneToMany`/`ManyToMany` догружаются одним `WHERE fk IN (...)`
  для всех уже гидратированных владельцев; прокси to-one — батчем `WHERE id IN (...)`;
  eager-коллекции и inverse `OneToOne` — на этапе батча гидрации.
- **Запись:** multi-row INSERT для сущностей с явными id/одинаковыми колонками без зависимостей
  и persist-слушателей; для generated id и связей — построчный путь с корректным `RETURNING`.
- `#[Embedded]` разворачивает value-object в колонки с префиксом (включая вложенные embedded,
  nullable), поддерживает DDL, гидрацию, частичный UPDATE и criteria по dotted-путям.
- `QueryBuilder`: SELECT с join/group/having/order/limit/params; `whereCriteria` с операторами
  (`=`, `!=`, `>`, `>=`, `<`, `<=`, `IN`, `NOT IN`, `LIKE`, `IS NULL`, `BETWEEN`), `withDeleted()`/
  `onlyDeleted()`, а также `update()`/`delete()` (bulk DML не обновляет identity map — вызывайте
  `clear()`/evict при необходимости).
- **Пагинация:** `Paginator`/`PaginatorInterface` (`items`, `total`, `page`, `perPage`,
  `lastPage`, `hasNextPage()`, `hasPreviousPage()`, URL-хелперы, `JsonSerializable`),
  `EntityManager::paginate()`, `EntityRepository::paginate()`.
- **Репозитории:** `EntityRepositoryInterface`, `EntityRepository`, `ServiceEntityRepository`,
  кастомный `repositoryClass` у сущности; методы `find/findAll/findBy/findOneBy/count/save/remove/
  paginate`.
- **Soft delete:** `SoftDeletableInterface` + `SoftDeletableTrait` (`getDeletedAt/setDeletedAt/
  isDeleted`), `EntityManager::restore()`, фильтрация в запросах `withDeleted/onlyDeleted`.
- Ограничения: составные FK в связях, XML-embedded, second-level cache и потоковая гидратация
  не реализованы; `orderDeletes()` использует heap (O(V+E+V log V)).

## Кэш, Redis и HTTP response cache

```php
use Renesans\Cache\CacheItemPool;
use Renesans\Cache\Store\RedisStore;
use Renesans\Cache\TagAwareCacheItemPool;

$pool = new CacheItemPool(new RedisStore($redisClient));
$pool->setMultiple(['a' => 1, 'b' => 2], ttl: 60);
$values = $pool->getMultiple(['a', 'b', 'c']); // MGET/батч

$tags = new TagAwareCacheItemPool($pool);
$tags->saveWithTags('posts:1', $post, ttl: 300, tags: ['posts', 'posts:1']);
$tags->invalidateTag('posts');

$value = $pool->getOrSet('expensive:key', fn () => compute(), ttl: 30); // single-flight
```

- **Безопасность:** `FileStore`/`RedisStore` по умолчанию разрешают только скаляры/массивы
  (`allowedClasses = []`); объекты/enum — только через явный allowlist (`allowed_classes` в
  конфиге). Повреждённые/недопустимые записи удаляются. Каталоги файлового кэша `0700`, файлы
  `0600`. `ReflectionCache` читает файлы с `allowed_classes=false`, никогда не исполняет кэш как
  PHP, пишет `0700`/`0600`; OpenAPI-кэш документа — JSON (`openapi-<sha1>.json`, `0700`/`0600`).
  `RedisStore` хранит ключи в namespace `prefix . 'store:' . substr(sha256(prefix), 0, 16) . ':' . sha256(key)`
  (пустой `prefix` запрещён); дефолт `cache.prefix` — `renesans:cache:` (ранее `renesans:`).
  **BC/миграция:** старые ключи/файлы прежнего формата не читаются и не удаляются `clear()` —
  выполните одноразовый `SCAN MATCH` + `DEL` (или временно задайте прежний prefix) и очистите старый
  namespace файлов.
- **Батчи:** `BatchStoreInterface` (`getMany/setMany/deleteMany`); `MemoryStore`, `FileStore`,
  `RedisStore` (MGET-чанки, MSET, pipeline для TTL, DEL-чанки); legacy-сторы работают через
  последовательный fallback.
- **Теги:** `TagAwareCacheItemPool` хранит обратный индекс тегов и очищает связи при
  пересохранении/удалении; операции с индексами сериализуются через
  `LockingStoreInterface::withLock` (MemoryStore Mutex, FileStore `flock`, RedisStore
  распределённая `SET NX PX` + Lua unlock).
- **Response cache:** `ResponseCacheMiddleware` с заменяемым `ResponseCacheStoreInterface`;
  `MemoryResponseCacheStore` — O(1) LRU, `RedisResponseCacheStore` — общий кеш для нескольких
  воркеров (бакеты `Vary`, `SCAN`, лимит записей). Детали и ограничения — в
  [`packages/http/README.md`](packages/http/README.md).

### Redis

- RESP2/RESP3, инкрементальный декодер (без повторного парсинга буфера), лимит размера ответа
  `maxResponseBytes` (по умолчанию 64 MiB), pipeline/MULTI/EXEC, pub/sub.
- **TLS/ACL:** DSN `redis://`, `rediss://`, `unix://`, `redis+unix://`; `RedisOptions`:
  `tls` (по умолчанию `true` для удалённых хостов и `false` для loopback/Unix; явный `tls: false` —
  dev opt-out), `tlsCaFile`, `tlsCert`, `tlsKey`, `tlsPassphrase`, `tlsPeerName`, `tlsVerifyPeer`,
  `tlsVerifyPeerName`, `tlsMinVersion` (1.2/1.3); `AUTH password` / `AUTH username password` /
  ACL, `__debugInfo()` скрывает пароли. `RedisConnection` корректно обрабатывает `NOAUTH`/
  `WRONGPASS`, `HELLO 3` с fallback на RESP2, `CLIENT SETNAME`.
- Пул соединений отслеживает владение выданными соединениями (повторный `release()` игнорируется),
  `subscribe()` не применяет `commandTimeout` к ожиданию сообщений (автопереподключения нет);
  `RedisRateLimitStore` использует `EVALSHA` с fallback на `EVAL` при `NOSCRIPT`.

## Аутентификация, авторизация и безопасность

### Пароли, сессии, cookie, CSRF

- `PasswordHasher` (Argon2id по умолчанию, bcrypt/Argon2i legacy, `verifyAndRehash`,
  `verifyDummy` для выравнивания времени; для bcrypt пароль >72 байт — `PasswordException`),
  `PasswordPolicy` (`forHasher`/`fromHasherOptions`; bcrypt-политика `maxBytes: 72`,
  `bcryptCompatible()`; `PasswordResetManager` по умолчанию `forHasher`).
- Сессии: `SessionManager`/`Session`, TTL/idle/absolute, flash, ротация ID, подписанные cookie;
  хранилища `InMemorySessionStore`, `FileSessionStore`, `RedisSessionStore`. Запись выполняется
  только при изменении payload; при неизменённых данных обновляется TTL/activity через
  `SessionStoreTouchInterface` (in-place 46-байтный заголовок для файла, Lua `SETRANGE`+`EXPIRE`
  для Redis) с fallback на полную запись.
- Cookie: `Cookie`/`CookieJar`/`CookieMiddleware`, HMAC-SHA256 `CookieSigner` с ротацией ключей;
  `Cookie::$secure` по умолчанию `true` (для HTTP-dev `secure: false` явно), `partitioned` требует
  `secure`; `signCookie()` выпускает v2-токен с контекстом, `verifyCookie()` читает v2 и fallback
  v1, raw `sign()`/`verify()` без context остаются v1 (rolling: старые ноды не проверят v2).
- CSRF: `CsrfMiddleware` на сессионном токене, сравнение `hash_equals`, исключения/`skipWhen`,
  кастомный обработчик 403; `SessionGuard::login()`/`logout()` автоматически ротируют CSRF-токен
  (клиенту нужен новый токен).

### Guards, RBAC и аудит

- `AuthManager`: guard'ы `SessionGuard`, `JwtGuard`, `ApiTokenGuard`, `RememberMeGuard`;
  `GuardRegistry` с именованными/кастомными guard'ами; `authenticate($request, ?string $guard)`,
  `authenticateUsing()`, `authenticateChain()`, `guards()`, `guard(string $name)`.
- **RBAC:** пакет `renesans/auth-rbac` (`Renesans\Auth\Rbac\*`; `Gate` — `Renesans\Auth\Rbac\Gate`,
  BC-алиас `Renesans\Auth\Gate`): `AccessControlRegistryInterface`/`MutableAccessControlRegistryInterface`/
  `RevisionAwareAccessControlRegistryInterface`; `InMemoryAccessControlRegistry` (иерархия
  ролей, граф импликаций прав, wildcard `*`, `posts.*`, `reports.*.daily`, валидация циклов);
  `DatabaseAccessControlRegistry` + `ConnectionAccessControlExecutor` + `RbacSchema` (таблицы
  ролей, прав, связей, наследования и назначений пользователям; SQLite/PostgreSQL/MySQL),
  `AccessControl` с кэшем и инвалидацией по ревизии. `Gate`/`AuthContext`/`RequireRoleMiddleware`/
  `RequireAbilityMiddleware` учитывают реестр; без него сохраняется прежняя семантика.
  Контракты `UserInterface`/`AuthException`/`AuthorizationException` вынесены в
  `renesans/auth-contracts` (`Renesans\Auth\Contracts\*` с BC-алиасами старых FQCN).
- **API-токены:** хранятся хеши, plain-токен показывается один раз; пустой список permissions
  означает **deny-all**, а не wildcard; выпуск/управление API-токенами разрешены только из
  интерактивной сессии (не по API-токену и не по remember-me); permissions нового токена
  пересекаются с permissions текущего. `ApiTokenOptions::$defaultTtl` по умолчанию 30 дней
  (`2592000`; явный `null` — без TTL). `Gate`: ability callback/политика авторитетны, permissions
  — fallback; `AuthContext::hasRole()` для API-токена требует `role:<role>` или `*`.
- **Audit log:** пакет `renesans/auth-audit` (`Renesans\Auth\Audit`): `AuditEvent`,
  `AuditAction`, `AuditOutcome`, `AuditTrail`, `AuditLogInterface` (`InMemoryAuditLog`,
  `PsrAuditLogger`, `CallableAuditLog`, `NullAuditLog`), рекурсивное маскирование секретов.
  Пишутся события login success/failed, logout, session invalidation, password change/reset,
  email verification, API-token issue/revoke/rotate, WebAuthn/2FA, RBAC mutations; без логгера —
  no-op. В `skeleton` таблицы RBAC создаются отдельной миграцией.
- **Passkeys:** `Renesans\Auth\Passkeys\PasskeyLoginService`/`PasskeyAuthenticator`/
  `PasskeyAuthenticationResult`/`PasskeyException` — пакет `renesans/auth-passkeys` (BC-алиасы
  `Renesans\Auth\Passkey*` сохранены); `renesans/auth` больше не требует `renesans/webauthn`.
- **JWT** (`renesans/jwt`): HS/RS/ES/EdDSA, `KeySet`/JWKS, whitelist алгоритмов, пиннинг `alg` и
  `typ` настройками `JwtOptions` (`typ: null` отключает проверку `typ` только явно), `hash_equals`,
  `exp` обязателен по умолчанию (`requireExpiration=true`), минимальная длина HMAC-секрета
  (≥32 байта HS256, ≥48 HS384, ≥64 HS512); `decodeUnverified()` помечен `@deprecated` как
  debug-only.
- **OAuth2/OIDC:** authorization code + PKCE (`S256` по умолчанию; `plain` только явным
  `allowPlainPkce=true`), атомарная refresh rotation через
  `RefreshTokenStoreInterface::consumeByHash()` с отзывом семейства, client credentials, device
  grant с обязательным аутентифицированным пользователем и fail-closed rate limiter, revocation,
  introspection deny-by-default (только `introspectionClients` allowlist, иначе `403`), DPoP,
  PAR/JAR/JARM; OIDC provider с discovery/JWKS/UserInfo/ID Token (JWKS force-refresh при
  неизвестном `kid` ограничен cooldown `refreshCooldownSeconds=30`); OIDC
  `InMemoryUserInfoProvider` фильтрует claims по scope; `DatabaseTokenStore` требует callbacks
  и шифрует токены AEAD v2 (fail-closed без них; legacy v1 читается и перезаписывается в v2). OIDC требует HTTPS для
  issuer и всех endpoint-ов (`http://` только loopback при явном `allowInsecureHttp: true`), хосты
  endpoint-ов — хост issuer или `allowedEndpointHosts`; SQL-реализации — в
  `auth-storage-oauth2-server`, `auth-storage-oauth2-client`, `auth-storage-oidc` (старые
  `Database*Store` — BC-алиасы).
- **2FA/WebAuthn:** TOTP/HOTP, replay-защита, recovery-коды (HMAC-SHA256 `r1$` с pepper;
  legacy Argon2 читается через `PasswordHasher`, атомарное расходование), throttle
  `verify*()`/`confirmEnrollment()` (`TooManyAttemptsException`, 10/60с по умолчанию);
  WebAuthn/passkeys (CBOR/COSE, challenge, origin/rpIdHash, signCount, clone detection,
  attestation `none`/`packed`, `x5c` без validator — fail-closed/opt-in `allowUnverifiedX5c`).
  `TwoFactorManager::create()` без явного
  `TimeStepStoreInterface` fail-closed (`InsecureTimeStepStoreException`; in-memory replay — только
  `TwoFactorOptions(allowInMemoryReplayProtection: true)` для тестов/одного процесса). В `DatabaseTwoFactorStore`/`RedisTwoFactorStore`
  активный и pending TOTP-секреты шифруются at rest callbacks `encrypt`/`decrypt` (AAD = userId +
  поле); без callbacks операции с секретами fail-closed (`TwoFactorException`), старые
  base64/plaintext-секреты не читаются (нужен re-enrollment или одноразовая миграция с известным
  старым ключом; `APP_KEY`/callbacks стабильны). В `skeleton` callbacks построены на
  `Encrypter` из `APP_KEY` (≥32 символа; без `APP_KEY` 2FA fail-closed), `APP_KEY` также служит
  `recoveryPepper`.
- **Password reset/email verification:** одноразовые токены (SHA-256), атомарный consume,
  anti-enumeration — известный и неизвестный пользователь проходят одинаковую последовательность
  `save()` + один `deleteByTokenHash()` (для неизвестного удаляется временный токен, для
  известного — несовпадающий probe-hash) и получают результат той же формы (timing-выравнивание).
  `EmailVerificationManager::request($userId, ?$email)` сохраняет email, `verify($token, ?$expectedEmail)`
  сверяет его case-insensitive (несовпадение → `null` + audit `email_mismatch`); legacy-токены с
  `email=null` после `AuthSchema::upgrade()` читаются без проверки. `PasswordResetManager` принимает
  опциональные `$revokers`/`addRevoker()` (вызываются после смены пароля).
- **Remember-me:** атомарный consume с tombstone-таблицей `auth_remember_token_consumed`
  (Redis/in-memory — consumed-ключ) и reuse detection: повторный selector отзывает все токены
  пользователя; для существующих БД выполните идемпотентный `AuthSchema::upgrade()`.
- **SQL-хранилища auth:** ядро `renesans/auth-storage` (`AuthSchema`, `TableNames`, `Dialect`,
  `AbstractDatabaseStore`) + адаптеры `auth-storage-auth`, `-oauth2-server`, `-oauth2-client`,
  `-oidc`, `-webauthn`, `-two-factor`, `-rate-limit` (namespace
  `Renesans\AuthStorage\<Domain>`, BC-алиасы `Renesans\AuthStorage\Database*` при установленном
  адаптере).

### Rate limiting

`RateLimiter` + `RateLimitMiddleware`: fixed window, sliding window, token bucket; хранилища
`InMemoryRateLimitStore` (TTL/LRU-эвикция, O(1)-агрегация sliding window, лимит ключей),
`RedisRateLimitStore` (`EVALSHA` + fallback, атомарные Lua), SQL-хранилище в `auth-storage`.
Резолверы ключей: `ClientIpRateLimitKeyResolver` (`Renesans\RateLimit`, корректный разбор
`X-Forwarded-For`/`Forwarded` справа налево с trusted proxies и валидацией IP; старый FQCN
`Renesans\Security\ClientIpRateLimitKeyResolver` — BC-алиас; `renesans/security` от `rate-limit`
развязан), `UserOrIpKeyResolver`, callable. Заголовки
`RateLimit-*`, `Retry-After`, кастомный `onExceeded`. В production `RateLimitServiceProvider`
запрещает неявный `memory` store (fail-closed; нужен общий `store` или явный opt-in
`rate_limit.allow_implicit_memory => true`).

### Заголовки, прокси и секреты

- `SecurityHeadersMiddleware`: CSP (`CspBuilder`/nonce), `Permissions-Policy`, HSTS (только для
  secure-запросов/по флагу), `X-Frame-Options`, `X-Content-Type-Options`, `Referrer-Policy`,
  COOP/CORP, удаление `Server`/`X-Powered-By`; в `skeleton` включён по умолчанию со строгим CSP.
- `TrustedProxies`/`ClientIpResolver`: разбор `Forwarded`/`X-Forwarded-For` справа налево,
  корректное определение HTTPS-схемы по TLS-состоянию соединения (HSTS работает и за TLS-
  терминацией фреймворка). По умолчанию `HEADER_STRICT`: при нескольких семействах заголовков
  (`Forwarded`/`X-Forwarded-*`/`X-Real-IP`) заголовки не доверяются и используется `REMOTE_ADDR`
  (fallback `X-Real-IP` убран); для прокси с несколькими семействами задайте явный
  `ClientIpResolver::HEADER_X_FORWARDED`/`HEADER_FORWARDED`/`HEADER_X_REAL_IP`.
- HTTP-парсеры защищены от CL/TE smuggling, дублей `Content-Length`, невалидных заголовков,
  CRLF в reason-phrase/заголовках, path traversal, XXE (`LIBXML_NONET`, запрет DOCTYPE),
  переполнения multipart; webhooks — `SafeWebhookUrlPolicy` против SSRF.
- **OIDC/WebSocket/Webhooks:** OIDC HTTPS-only issuer/endpoints, `allowedEndpointHosts`,
  `AddressFilteringHttpClientInterface::withAddressFilter()` + non-redirecting транспорт,
  policy-aware discovery-кеш и повторная обёртка транспорта без ослабления политики;
  WebSocket Hub fail-closed (`HubOptions::allowAnonymous = false`,
  `join()` без authorizer отклоняется); webhooks: `WebhookSigner` подписывает
  `webhookId.timestamp.raw_body` (HMAC-SHA256, `v1=<hex>`), legacy-подпись только
  `allowLegacySignatures: true`, replay store, редиректы/`3xx` отклоняются,
  `SafeWebhookHttpClientInterface`/`HttpClient` с `addressFilter` pinning (произвольный PSR-18
  клиент отклоняется без dev-флага `allowUnsafeRedirectingClient`); `allow_private=true` не
  открывает metadata/link-local/special-range и запрещённые hostnames, DNS проверяется всегда;
  ретраи неблокирующие, `WebhookDnsResolutionException` ретраится.
- `docker-compose.yml` требует явные пароли БД/Mongo/Redis, Redis с `requirepass`; `.env.example`
  содержит только пустые placeholders и команду генерации секретов. Подробности —
  [`docs/guides/security.md`](docs/guides/security.md) и
  [`docs/guides/production.md`](docs/guides/production.md).

## Валидация, переводы, сериализация и OpenAPI

### Валидация

- Встроенные правила: `Required`, `NotBlank`, `Length`, `Range`, `Email`, `Url`, `Regex`,
  `Choice`, `Integer`, `Numeric`, `Positive`, `Boolean`, `DateTime`, `Uuid`, `Count`, `Each`,
  `Valid`, `Groups`, `Confirmed`, `Same`, `Different`, `RequiredIf`, `Nullable`, `In`, `NotIn`,
  `Exists`, `Unique`, `File`, `Image`, `Mimes`, `MaxSize`, кастомные `ConstraintInterface`.
- `Each`/`Valid` рекурсивно валидируют вложенные DTO/массивы (пути `items[0].name`, группы).
- `DatabasePresenceChecker` (SQLite/PostgreSQL/MySQL): параметризованные `Exists`/`Unique`/
  `count()`, строгая валидация идентификаторов, ignore-семантика, ошибки БД fail-closed;
  `ValidationFactory` собирает `Validator` из конфига `validation`.
- Сообщения переводятся через `MessageTranslatorInterface`/`ValidationTranslator`,
  `ValidationResult::errors()`/`toArray()` и `ValidationException::errors()`/`toArray()` дают
  `field => list<string>` для JSON. `MaxSize` fail-closed, если размер файла определить нельзя.
- `#[Valid]` DTO в HTTP-контроллерах интегрируется с `RequestMapper` и Problem Details (`422`).

### Переводы

- `Translator` (каталоги Array/JsonFile/PhpFile/Database), fallback, плейсхолдеры, склонения
  `Pluralizer`, `LocaleNegotiator`.
- `LocaleMiddleware`: выбор локали (`query` → `cookie` → `Accept-Language`) и изоляция на
  время запроса/корутины: `Translator::runWithLocale()`/`withLocale()` использует WeakMap по
  текущей корутине (вне корутин — стек), поэтому параллельные корутины не перетирают локаль;
  после запроса базовая локаль восстанавливается. `DatabaseCatalog` — каталог из БД/loader с
  кешем и `clear()`. `ValidationTranslator` связывает переводы с валидацией.

### Сериализация и OpenAPI

- `renesans/serializer`: JSON/XML ↔ типизированные DTO, `RequestMapper`, потоковые декодеры
  NDJSON/JSON/XML, безопасный XML.
- `renesans/openapi`: `OpenApiGenerator` (роуты, DTO, атрибуты `ApiOperation`/`ApiParam`/
  `ApiResponse`/`ApiSchema`/`ApiSecurity`), `OpenApiValidator`, `SwaggerUiHandler` (CDN-версия
  зафиксирована `swagger-ui-dist@5.36.0` с SRI, заголовок/URL экранируются),
  `OpenApiRequestValidator`/`OpenApiValidationMiddleware` (runtime-валидация запросов/ответов),
  `OpenApiValidationOptions` (`enforce`/`log`, `ignorePaths`, `validateResponse`, `failureHandler`);
  JSON-кэш документа (`compiledCacheDirectory`) — `0700`/`0600`, без исполнения PHP-кода.

## Почта, шаблоны и уведомления

- `Mailer` + `Message`/`MessageBuilder`/`MessageRenderer`: MIME multipart/alternative/mixed,
  вложения (файлы/потоки/данные), DKIM (`DkimSigner`), транспорты `SmtpTransport` (TLS/AUTH:
  `AUTH` без TLS запрещён по умолчанию с `SmtpException` на этапе `AUTH`, `allowInsecureAuth: true`
  — явный dev opt-in), `MemoryTransport`, `LogTransport` (по умолчанию **не** пишет тело письма;
  `includeBody: false`), `NullTransport`.
- **Шаблоны:** `StringTemplateRenderer` (`{{ path.to.value }}`, HTML-экранирование по умолчанию,
  фильтры `| raw`, `| e`/`escape`), `PhpFileTemplateRenderer` (файлы относительно base-каталога,
  layout, защита от path traversal/symlink-выхода, `$esc()`), `MailMessage` —
  fluent-билдер (`to/cc/bcc/replyTo/subjectTemplate/htmlTemplate/textTemplate/data/attach/...`),
  `Mailer::renderMessage()/sendTemplate()/newMailMessage()`.
- **Уведомления:** `NotificationInterface`/`Notification`, `NotifiableInterface`/`Notifiable`/
  `AnonymousNotifiable`, `NotificationManager` (`send/sendNow/sendLater/queue`), каналы
  `MailChannel`, `MemoryChannel`/`ArrayChannel`, `DatabaseChannel` (через `NotificationStoreInterface`/
  callable), маркер `ShouldQueue`; ошибки каналов логируются без PII и агрегируются в
  `NotificationException::failures()`. Очередь подключается через `NotificationQueueInterface`/
  `CallbackNotificationQueue` без жёсткой зависимости от `renesans/queue`.
- `Renesans\Bindings\Mailer\MailerServiceProvider` регистрирует шаблоны/уведомления/каналы из
  конфига `mailer` (совместим с секцией `mail`).

## Очереди, планировщик и события

### Очереди

- Драйверы: `InMemoryQueueDriver`, `RedisQueueDriver` (Lua-атомарность), `DatabaseQueueDriver`
  (SQLite/PostgreSQL/MySQL, `QueueSchema`), JSON-сериализация без `unserialize`.
  `QueueSchema::upgrade()`/`create()` идемпотентно добавляют `metadata` и индексы в существующую
  БД (дубли `(queue, unique_id)` сохраняются с warning). `HandlerRegistry` по умолчанию не
  инстанцирует классы обработчиков по имени — регистрируйте обработчики или явно
  `new HandlerRegistry(true)` (провайдер создаёт `new HandlerRegistry()`).
- `Worker`: повторы, экспоненциальный backoff, visibility timeout, dead-letter queue,
  продление lease долгих задач через `QueueLeaseRenewalInterface`, `stopWhenEmpty`,
  `maxJobs`/`maxTime`/`maxMemory`, graceful `requestStop()`.
- `Renesans\Bindings\Queue\QueueServiceProvider` + `RetryFailedInterface` во всех драйверах; CLI:
  `queue:work` (`--connection`, `--queue`, `--once`, `--stop-when-empty`, `--max-jobs`, `--max-time`,
  `--max-memory`, `--sleep`), `queue:failed`, `queue:retry <id|all>`, `queue:flush`.
  Сигналы `SIGTERM`/`SIGINT` завершают текущую задачу и выходят с кодом `0`.

### Планировщик

- `CronExpression` (5 полей, таймзоны/DST), `Scheduler` (`runDue()`, `nextRunAt()`, `work()` —
  сон до ближайшей due-минуты без busy-loop, `withoutOverlapping` с Redis/in-memory store);
  выполнение задач ограничено `taskTimeoutSeconds=300` (зависший `Future` прерывается как
  `Failed` и не блокирует тики; `null` — явное отключение).
- `Renesans\Bindings\Scheduler\SchedulerServiceProvider`, CLI `schedule:run`, `schedule:work`
  (`--max-iterations`, `--max-runtime`, `--no-immediate`), `schedule:list`; graceful остановка по
  сигналам при наличии `ext-pcntl` (опционально/`suggest`).

### События

- `EventDispatcher` (PSR-14-совместимый), приоритеты, `listenOnce`, wildcard `user.*`/`*`,
  подписчики `EventSubscriberInterface`, строковые/сервисные слушатели через `ContainerCallableResolver`,
  async-доставка `dispatchAsync()`.
- `Renesans\Bindings\Events\EventServiceProvider` из конфига `events` (`listeners`, `subscribers`).
- Lifecycle-события: `ApplicationBooting/Booted/ShuttingDown/Shutdown`;
  HTTP `RequestReceived/RequestFailed/RequestHandled` (с request/response/route/requestId/error).

Подробные гайды: [`queue-scheduler.md`](docs/guides/queue-scheduler.md),
[`events.md`](docs/guides/events.md).

## Наблюдаемость и отладка

- **Логи:** PSR-3 `Logger`, каналы, интерполяция контекста; `ValueNormalizer` рекурсивно маскирует
  чувствительные ключи (`password`, `token`, `authorization`, `cookie`, `secret`, `api_key`,
  `credential`, `session_id`, `otp`, ...), `Logger::interpolate()` маскирует секретные
  плейсхолдеры; `LineFormatter` экранирует CR/LF и управляющие ASCII-символы (0x00–0x1F/0x7F),
  чтобы данные запроса не подделывали строки лога/escape-последовательности.
- **Health:** `HealthRegistry`, `LivenessHandler`, `ReadinessHandler`; в `skeleton` реальные
  проверки БД и файлового хранилища: `/health` (детали и `checks`), `/health/live`, `/health/ready`
  (`503` при недоступности).
- **Метрики Prometheus:** `MetricsRegistry` (Counter/Gauge/Histogram), `MetricsHandler`,
  `MetricsMiddleware` (`http_requests_total`, duration); `AccessLogMiddleware` (json/logfmt,
  request_id, trace_id, client_ip через trusted proxies).
- **Трейсинг:** W3C `traceparent`/`tracestate`, `TracerProvider`/`Tracer`/`Span`, sampling,
  `TracingMiddleware`, `OtlpExporter`/OTLP/HTTP JSON, flush на shutdown.
- **Инструментация** (включается через `observability.instrumentation.*`):
  - `InstrumentedConnection`: spans `db.query`, метрики `db_queries_total`,
    `db_query_duration_seconds`, `db_errors_total`; SQL нормализуется, параметры не попадают.
  - `InstrumentedQueueDriver`: spans `queue.process`, метрики `queue_jobs_total`,
    `queue_job_duration_seconds`, `queue_jobs_failed_total`, `queue_job_lag_seconds`, `queue_size`.
  - `InstrumentedHttpClient`: client spans, propagation `traceparent`/`tracestate`, метрики
    `http_client_requests_total`, `http_client_request_duration_seconds`, `http_client_errors_total`.
  - `InstrumentedRedisClient` + `RedisClient::setCommandWrapper()`: `redis.command` span,
    `redis_commands_total`, `redis_command_duration_seconds`, `redis_errors_total` (без ключей/значений).
- **Профайлер и dev-toolbar:** `Profiler`, `ProfilerMiddleware`, `ProfilerHandler`,
  `RequestProfile`, `ProfileStoreInterface`/`InMemoryProfileStore`, `DebugToolbarRenderer`
  (только debug; JSON/streaming получают только заголовки `X-Debug-Token`/`X-Request-Id`).
  Коллекторы `ProfilerCollectorInterface` позволяют добавлять SQL/HTTP/queue/log-события.

Подробнее — [`docs/guides/observability-logging.md`](docs/guides/observability-logging.md).

## WebSocket и realtime

- `WebSocketServer`/`WebSocketClient` RFC 6455: фрагментация, ping/pong, close-коды,
  subprotocols, лимиты; `Renesans\Bindings\WebSocket\WebSocketServiceProvider` (в
  `application-bindings`), `WebSocketClientFactory`.
- **Безопасность:** проверка `Origin` (по умолчанию same-origin с `Host`; `allowedOrigins` —
  точный allowlist, отклонение cross-origin/`null`/невалидных до `101`), pre-upgrade hook
  `onHandshake()` для `401`/`403`, TLS-клиент `wss://` с проверкой сертификата/имени по
  умолчанию (TLS 1.2+).
- **Hub:** `WebSocketHub`/`RoomManager` — комнаты, `join/leave/leaveAll`, broadcast в комнату/
  несколько комнат/всем (`except`), JSON-конверт `HubMessage` (`{"event","data"}`), лимиты
  (`HubOptions`: комнат на соединение/участников/размер метаданных), authorizer fail-closed,
  `allowAnonymous: false` по умолчанию (`join()` без authorizer отклоняется), хуки
  enter/leave/presence/update, очистка при disconnect, изоляция ошибок доставки.
- **Presence:** `PresenceStoreInterface`/`InMemoryPresenceStore` (snapshot, дедупликация,
  события `presence.*`); для мульти-воркеров нужен shared store.
- **Мульти-воркерный broadcast:** `PubSubBroadcastBridgeInterface`, `InMemoryBroadcastBroker/
  Bridge`, `RedisBroadcastBridge` (callable publisher/subscriber, `origin`/`nodeId` подавляет
  дубли, ошибки bridge изолируются).
- Производительность: очередь кадров по индексу, блочное маскирование, инкрементальная
  UTF-8-валидация.

Подробнее — [`docs/guides/websocket.md`](docs/guides/websocket.md).

## Webhooks

Пакет [`renesans/webhooks`](packages/webhooks/README.md) (`Renesans\Webhooks`) — исходящие
вебхуки с подписью, защитой от SSRF, ретраями и DLQ:

- `WebhookEndpoint` (immutable, `http`/`https` без userinfo, secret ≥32 байт, wildcard-события
  `order.*`/`*.paid`/`*`, запрет небезопасных заголовков), `WebhookSigner` (HMAC-SHA256
  `"{webhookId}.{timestamp}.{raw_body}"`, `v1=<hex>`, `hash_equals`, ротация нескольких секретов;
  legacy-подпись без ID только `allowLegacySignatures: true`), `WebhookConsumerVerifier` с
  tolerance/привязкой `X-Webhook-Id`/`id` payload и `WebhookReplayStoreInterface`
  (`InMemoryWebhookReplayStore`; свой shared backend для multi-worker).
- `SafeWebhookUrlPolicy`: fail-closed блокировка private/loopback/link-local/metadata IPv4/IPv6
  через общий `Renesans\NetworkPolicy\IpAddressPolicy` (global unicast allowlist, special-purpose
  IPv4 ranges, IPv6 вне `2000::/3`, IPv4-mapped/translated, NAT64, 6to4, Teredo,
  ULA/link-local/site-local/multicast), `localhost`/`.local`, DNS-резолв всех адресов,
  `allowedHosts`; `allowPrivate` только для dev и не открывает metadata/link-local/special-range
  и запрещённые hostnames (DNS-ответы проверяются всегда);
  редиректы запрещены (`3xx` — ошибка); `WebhookDispatcher` оборачивает `HttpClient` в
  non-redirecting клиент с `addressFilter` IP pinning, а произвольный PSR-18 клиент требует
  `SafeWebhookHttpClientInterface` или dev-флаг `allowUnsafeRedirectingClient`.
- `WebhookDispatcher::dispatch(event, data, options)` с `WebhookDeliveryPolicy` (экспоненциальный
  backoff + jitter, `maxAttempts`, таймауты, лимит чтения ответа); неблокирующие ретраи (`delay`
  в корутине, вне корутины — отложенный `nextAttemptAt`), транзитный `WebhookDnsResolutionException`
  ретраится; `WebhookDeliveryStoreInterface` (`InMemory`/`JsonFile` с правами `0600`),
  `retryFailed()`, DLQ, автоотключение при `410 Gone`.
- `WebhookQueueInterface`/`WebhookQueue`, `WebhookDeliveryJob`/`WebhookDeliveryJobHandler` для
  очереди, `WebhookEventBridge` для событий; `Renesans\Bindings\Webhooks\WebhooksServiceProvider`
  (конфиг `webhooks`) с `HttpClient` без редиректов и закрытием на shutdown.

Примеры и ограничения — [`docs/guides/webhooks.md`](docs/guides/webhooks.md).

## Feature flags

- `FeatureManager`/`FeatureFlag`/`FeatureContext`: allow/deny-списки, детерминированный
  rollout по `crc32b("name:bucketKey") % 100`, взвешенные варианты; `isEnabled()`, `variant()`,
  `define/set/forget/all/active`.
- Хранилища: `InMemoryFeatureStore`, `ArrayFeatureStore`, `JsonFileFeatureStore`,
  `RedisFeatureStore` (ключи `prefix:flag:<sha256(name)>`, TTL, SCAN+pipeline, ошибки →
  `FeatureStoreException`), `DatabaseFeatureStore` (SQLite/PostgreSQL/MySQL, parameterized
  upsert, in-memory TTL-кеш и инвалидация, `ensureSchema()`/`schemaSql()`).
- Аудит мутаций: `FeatureAuditLogInterface` (`CallableFeatureAuditLog`, `InMemoryFeatureAuditLog`)
  с безопасной сводкой (`feature.created/updated/deleted`).
- `Renesans\Bindings\Features\FeaturesServiceProvider`: драйверы
  `array/memory/json_file/redis/database/db`, audit, `services`/override.

Подробнее — [`docs/guides/features.md`](docs/guides/features.md).

## Файловые системы, WebDAV, поиск, шифрование и state machine

- **Filesystem:** `FilesystemInterface`, `LocalFilesystem` (безопасные пути, запрет выхода за
  root), `S3Filesystem`/MinIO (AWS SigV4, подписанные URL), `UploadManager` (безопасные имена,
  MIME/расширения, лимиты), `Renesans\Bindings\Filesystem\FilesystemServiceProvider`.
- **WebDAV:** `DavServer` (Class 2: `OPTIONS/PROPFIND/PROPPATCH/MKCOL/GET/HEAD/PUT/DELETE/COPY/
  MOVE/LOCK/UNLOCK`), подключаемые `DavBackendInterface`/`PropertyStoreInterface`/
  `LockStoreInterface`/`AtomicLockStoreInterface` (in-memory по умолчанию, без штатного
  S3/local backend из коробки); блокировки атомарны (`transaction()` или файловый mutex), а
  `COPY`/`MOVE` используют staging+backup-транзакцию с откатом при сбое.
- **Поиск:** HTTP-клиенты `renesans/qdrant` и `renesans/manticore` (коллекции/точки/поиск/scroll/
  payload; Manticore HTTP API). Автоматической индексации/синхронизации с ORM нет.
- **Шифрование:** `Encrypter` (XChaCha20-Poly1305 AEAD, случайный nonce, AAD), `KeyRing` с
  ротацией по `kid`/перешифровкой, секреты `EnvSecrets`/`JsonFileSecrets`/`CompositeSecrets`.
  HKDF выводит `Key::derive($secret, $salt, KeyDerivation $derivation = KeyDerivation::V2)` (соль в
  параметре `salt`); **BC:** старые данные `KeyRing::fromSecrets()` (любой salt, включая `''`) и
  `Encrypter::fromSecret()`/`Key::derive()` с непустой солью требуют миграции через
  `KeyRingMigrator`/`Key::deriveLegacy()`/`KeyDerivation::V1Legacy` (см. `packages/encryption/README.md`).
  `JsonFileSecrets` оборачивает ошибки чтения/расшифровки в `SecretsException` (`previous`) и
  отклоняет symlink.
- **State machine:** `StateMachine`/`StateMachineBuilder` — графовое событийное FSM с
  корутиновыми guard/action/onEnter/onExit, очередью событий, лимитом вложенных переходов
  `maxTransitions` (по умолчанию 100, превышение — `TransitionLimitExceededException`),
  экспортом в Mermaid/DOT.
- **MongoDB ODM:** `Document`, `Id`, `Field`, `Reference`, `DocumentManager`, identity map,
  flush/changeset, репозиторий; criteria допускают только allowlist операторов
  (`$and`/`$or`/`$nor`, condition-операторы), `$where`/`$expr` и неизвестные `$`-ключи
  отклоняются `OdmException`; sort допускает только `$meta`.

## Консоль и DX

`renesans/console` — Artisan-подобная консоль (аргументы/опции, ANSI, таблицы, прогресс-бар,
интерактивный ввод, `list`/`help`). Команды подключаются через `config/console.php`.

| Команда | Назначение |
|---|---|
| `migrate`, `migrate:rollback`, `migrate:status`, `migrate:diff`, `migrate:fresh`, `migrate:reset`, `migrate:refresh`, `migrate:install` | Миграции и schema diff |
| `make:migration <name>`, `make:seeder <Name>`, `orm:schema:create`, `orm:schema:drop`, `make:entity <Class>` | Генерация кода и схемы |
| `db:seed`, `migrate:seed` | Сиды (`--class`, `--force`) |
| `queue:work`, `queue:failed`, `queue:retry <id\|all>`, `queue:flush` | Очереди и failed jobs |
| `schedule:run`, `schedule:work`, `schedule:list` | Планировщик |
| `about` | PHP/SAPI/ОС, окружение, версия Renesans, пакеты, провайдеры, расширения, статус config-кэша (без секретов) |
| `route:list` | Таблица маршрутов (фильтры `--method`, `--path`, `--name`) |
| `config:cache`, `config:clear` | Компиляция/очистка кэша конфигурации |
| `make:controller`, `make:provider`, `make:middleware`, `make:test`, `make:request`, `make:command` | Генераторы со stub-шаблонами (`--force`, `--dry-run`, `--path`, `--namespace`) |
| `serve` (skeleton) | Dev-сервер с inotify-перезапуском (`--no-watch`, `--prod`, `--watch=DIR`, `--address=HOST:PORT`) |

`ConfigCache` компилирует `config/*.php` + `.env` в JSON-кэш (`storage/cache/config.php`,
`format: 2`, без исполнения PHP), проверяет актуальность по SHA-256 и атомарно записывает;
symlink/чужие права/владелец отклоняются, старые PHP-кэши игнорируются, замыкания/ресурсы/объекты
отклоняются с указанием ключа. Без `ext-posix` кэш fail-closed (`store()`/`compile()`/`load()` —
`ConfigException`, `isFresh()` — `false`, `loadIfFresh()` — `null`); явный небезопасный dev-opt-in
`ConfigCache::allowInsecureMissingPosixFallback(true)` включает fallback на `getmyuid()`.

## Каркас приложения (skeleton)

[`skeleton/`](skeleton/README.md) — эталонное API-only приложение:

- `skeleton/config/*.php`: `app`, `auth`, `console`, `csrf`, `database` (SQLite/PostgreSQL/MySQL),
  `http`, `mail`, `observability`, `security`, `session`; `.env.example`.
- Провайдеры (`Renesans\Bindings\*` из `renesans/application-bindings`):
  `LoggerServiceProvider`, `SessionServiceProvider`, `SecurityServiceProvider`,
  `CsrfServiceProvider`, `RateLimitServiceProvider`, `MailerServiceProvider`,
  `ObservabilityServiceProvider`, `OrmServiceProvider`, `MigrationServiceProvider`;
  `AppServiceProvider` (доменные сервисы, маршруты, auth/2FA/WebAuthn/Passkeys) использует
  `auth-passkeys`/`auth-storage-*`. `APP_KEY` (≥32 символа) в `.env` обязателен для 2FA
  (шифрование TOTP-секретов at rest, без него fail-closed).
- JSON API auth: регистрация, вход (пароль/2FA/passkey), выход, `/auth/me`, подтверждение email,
  сброс пароля, API-токены (`/api-tokens`, `/api/me`, только интерактивная выдача), `/auth/csrf`,
  rate limiting, security headers/CSP/HSTS; anti-enumeration reset/verification, remember-me
  reuse detection, TOTP-секреты шифруются `Encrypter` из `APP_KEY`.
- Health: `/health` (проверки БД и хранилища), `/health/live`, `/health/ready`.
- Миграции `users` и auth-таблиц с драйвер-специфичным DDL для SQLite/PostgreSQL/MySQL
  (`UsersTableSchema`, `AuthSchema`) и RBAC-таблиц; `migrate`/`migrate:status`/`rollback`.
- Команды `serve`, `about`, `route:list`, `config:cache/clear`, `make:*`, `app:hello`.
- Тесты: `phpunit -c skeleton/phpunit.xml` (включая auth-flow, health/security headers,
  API-токены, CLI, миграции; интеграционные PG/MySQL корректно skip без серверов).

## Тестирование, линтеры и CI

```bash
make test                                      # весь phpunit.xml (пакеты + корневые tests)
make test ARGS="--testsuite=Http"              # один пакет
make test ARGS="--filter=itAutowiresNestedDependencies"
make test-skeleton                             # skeleton/phpunit.xml
make analyse                                   # PHPStan level 8
make lint                                      # php -l
make cs / make cs-fix                          # PHP-CS-Fixer (PSR-12)
make deps-check                                # зависимости пакетов
php scripts/check-code-hygiene.php             # catch/@/eval/unserialize правила гигиены
```

- Пакет `renesans/testing`: `TestClient`/`TestResponse` (in-process HTTP + middleware),
  `AuthTestKit`, `SessionTestHelper`, `TestClock`, `JwtTestHelper`, `ServiceAvailability`,
  `Factory<T>`/`Fake`, `FactoryRegistry` — без PHPUnit в runtime. PHPUnit-хелперы
  (`ResponseAssertions`, `MailerTester`, `FakeMailer`, `FakeHttpClient`) — отдельный пакет
  `renesans/testing-phpunit` (namespace `Renesans\Testing\PhpUnit`, BC-алиасы старых имён).
- `ServiceAvailability` + env: `RENESANS_TEST_REQUIRE_SERVICES=1|all|<список>` (CI запрещает
  skip), `RENESANS_TEST_SKIP_SERVICES`, `RENESANS_REQUIRE_EXTENSIONS=1`, `CI=true`; Argon2i-тесты
  пропускаются, если алгоритм недоступен (дефолт Argon2id). Для изолированных сценариев с
  корутинами/HTTP используйте `new EventLoop()` и `Loop::scoped($loop, fn () => ...)` (внутри
  корутины `Loop::get()` возвращает её цикл), а `Loop::set()`/`Loop::reset()` оставляйте только
  fallback-циклу процесса. HTTP-обработчики без сокетов тестируются на `http-core`.
- `phpunit.xml`: корневой набор + набор на каждый пакет (включая новые пакеты), `failOnWarning`/
  `failOnRisky`. Тесты Redis/PostgreSQL/MySQL/MongoDB корректно помечаются skipped, если сервис
  недоступен (в CI — fail при `RENESANS_TEST_REQUIRE_SERVICES=1`).
- CI (`.github/workflows/ci.yml`): `composer validate --strict` по root/skeleton/всем пакетам/
  benchmarks, `deps:check` (включая тестовые импорты/`require-dev`), `composer audit --locked`
  (root/benchmarks/skeleton), `php -l`; PHPUnit с PCOV и coverage-гейтом
  `php scripts/check-coverage.php --coverage=coverage.xml --min-total=80 --min-critical=70
  --min-branch=40 --min-file-line=1 --min-class-line=1` (критичные пакеты `http-core`, `http-server`, `http2`, `quic`, `jwt`, `auth`,
  `security`, `oauth2-server`, `oidc`, `webauthn`, `two-factor`, `redis`, `database`/`database-*`,
  `websocket`, `webhooks`, `application-bindings`, `auth-audit`, `auth-storage`/`auth-storage-*`,
  `testing-phpunit`), затем skeleton; PHPStan level 8 без baseline по всем путям `phpstan.neon` —
  `src`, `packages` (включая `packages/*/tests` всех пакетов), `skeleton/src`, корневые `tests`
  и `benchmarks/src`, проверка drift API reference
  (`generate-api-reference.php`), проверка гигиены кода
  (`scripts/check-code-hygiene.php`: обоснование пустых `catch`/`@`, `eval` только по allowlist
  `ProxyGenerator`, `unserialize` с `allowed_classes`; временных allowlist для `catch`/`@` нет),
  PHP-CS-Fixer `--dry-run` по всему проекту;
  job `docs` собирает MkDocs `build --strict` с проверкой ссылок; job `thresholds-check` выполняет
  quick-прогоны всех групп (включая `run-http-client.php --h2c --quick`) и проверяет пороги
  `check-thresholds.php --quick`; job `security` запускает `composer audit`, CodeQL, gitleaks и
  Trivy; job `release` (workflow `release.yml`) проверяет SemVer-тег и публикует GitHub Release
  (пакеты не публикуются отдельно в Packagist — только path/git-тег монорепозитория). В CI
  создаётся `.env` с `openssl rand -hex 32` для обязательных паролей.
- `.github/dependabot.yml` обновляет Composer, GitHub Actions и Docker-образы.
- `scripts/check-package-dependencies.php`: **baseline слоёв пуст** — `application-bindings`
  единственный интеграционный пакет с зависимостью от `application`/`console`; `redis` в 16
  пакетах через `suggest`; проверяются импорты `Renesans\...` в `src` и `tests`, `ext-*`, циклы и
  allowlist.
- `scripts/check-code-hygiene.php`: проверяет `packages/*/src` — пустой `catch` только с
  комментарием-обоснованием, `@`-подавление только с комментарием на той же/предыдущей строке,
  языковой `eval()` запрещён вне allowlist (`packages/orm/src/Internal/ProxyGenerator.php`),
  `unserialize()` обязан указывать `allowed_classes` и не может разрешать
  `allowed_classes => true`; временные allowlist для `catch`/`@` удалены, выполняется шагом CI
  `static-analysis`.
- `scripts/generate-api-reference.php`: 76 пакетов (75 с `src/`; `renesans/http` — метапакет) /
  актуальные публичные типы (BC-алиасы не дублируются как основные namespace; страницы API
  формируются по пакетам с `src/`);
  `php scripts/check-coverage.php` — coverage-гейт.

## Бенчмарки и пороги

`benchmarks/` сравнивает Renesans с Revolt/ReactPHP/Amp/Workerman/OpenSwoole/RoadRunner/
FrankenPHP на одинаковом PHP 8.6 (CLI NTS, OPcache + JIT): микробенчмарки event loop/корутин,
HTTP/WebSocket/raw TCP серверы, HTTP/1.1 и HTTP/2 клиент, сжатие и response cache, пакетные
сценарии (БД, ORM, Redis, auth/OAuth2/WebAuthn/2FA, rate-limit, search, validation, filesystem,
mailer, observability, features и др.).

```bash
make bench-up
make bench                                   # микробенчмарки (или make bench-quick)
make bench-servers / make bench-servers-quick
make bench-http-client / make bench-http2 / make bench-http-features
make bench-packages / make bench-packages-quick
php benchmarks/bin/check-thresholds.php --quick
```

Пороги заданы в `benchmarks/thresholds.json` (формат `version: 2`: обязательны `min_ops_per_sec` и
`quick_min_ops_per_sec`, добавлены `max_memory_peak_bytes`/алиасы), методика — в
`benchmarks/THRESHOLDS.md`. `check-thresholds.php --quick` — legacy-override и игнорируется для
отчётов с `config.quick`/`config.mode` (режим берётся из метаданных отчёта), новые
`--require-services`/`CI_REQUIRE_BENCH_SERVICES=1` превращают skipped/missing в FAIL; старые
timestamp-отчёты и внешние скрипты под `*-run-<run_id>.json`/`*.manifest.json` требуют миграции.

Горячий путь оптимизирован без изменения API: ограниченный кэш и нативная таблица HPACK Huffman
(повторные декодирования 81.9→0.43 µs, уникальные 576B 82.3→44.9 µs), индекс динамических
маршрутов `Router` (11.1→5.1 µs), кэш решений CORS preflight (10.6→5.0 µs), кэш разбора CSP
(5.13→0.72 µs), переиспользование времени/`writeAt`/`readAt` в сессиях (~6–8%), буферизация
небольших non-seekable загрузок (59.6→30.1 µs) и меньше аллокаций `TimerQueue` (−4 MB peak).
`run-packages.php --only=core,database` пишет частичный `packages-<only>-latest.json` и не
перезаписывает полный `packages-latest.json`; `run-micro.php --self-test` проверяет медиану для
чётных/нечётных раундов; QUIC/WebTransport quick — 3 раунда, full — 5; для `latest.json` и
`servers-latest.json` заданы `quick_min_ops_per_sec` (~50% от full-порогов), `ws_echo_openswoole`
допускает `skipped`/`missing` (OpenSwoole опционален). JIT-паритет: `opcache.enable_cli=1`,
`opcache.jit=tracing`, `opcache.jit_buffer_size=128M`. Скрипты бенчмарков требуют
`POSTGRES_PASSWORD`/`MYSQL_PASSWORD`/`MONGO_PASSWORD`/`REDIS_PASSWORD` (и `REDIS_DB`) и корректно
помечают сценарии `skipped` при отсутствии сервиса/переменных.

## Production-чек-лист

- [ ] `APP_ENV=production`, `APP_DEBUG=false`; `.env` не коммитится, секреты уникальные
  (`openssl rand -hex 32`), не переиспользуются из dev.
- [ ] PostgreSQL/MySQL: TLS (`verify-full` по умолчанию для удалённых хостов + CA/сертификаты),
  strong пароли; MongoDB: TLS + SCRAM-SHA-256; Redis: `requirepass`/ACL, TLS для удалённых
  подключений (включён по умолчанию), порт не публикуется наружу; Qdrant/Manticore/S3 — HTTPS
  (без `allowInsecureHttp`).
- [ ] `SecurityHeadersMiddleware` включён (CSP, HSTS, COOP/CORP, X-Frame-Options и т.д.),
  `TrustedProxies` настроены, rate limiting на login/2FA/password-reset/API через общий store
  (SQL-адаптер `auth-storage-rate-limit`/Redis; неявный memory в production запрещён); JWT
  пиннит `alg`/`typ`; OAuth2 — `introspectionClients` allowlist, атомарная ротация refresh,
  `DatabaseTokenStore` с callbacks шифрования; OIDC — HTTPS-only issuer/endpoints +
  `allowedEndpointHosts`, non-redirecting/IP-pinning клиент с `AddressFilteringHttpClientInterface`
  и policy-aware discovery-кешем (без `allowUnsafeRedirectingClient`), JWKS cooldown 30 с;
  `ConfigCache` требует `ext-posix` (без него fail-closed, небезопасный opt-in
  `allowInsecureMissingPosixFallback` только для dev); 2FA — `APP_KEY` ≥32 символа (также
  `recoveryPepper`; recovery-коды HMAC `r1$`, throttle `TooManyAttemptsException`), общий
  `TimeStepStoreInterface` и `ThrottleStoreInterface` (`TwoFactorManager::create()` fail-closed);
  после обновления выполнены идемпотентные `AuthSchema::upgrade()` (таблица
  `auth_remember_token_consumed`, новые колонки/индексы) и `QueueSchema::upgrade()` (`metadata`);
  старые TOTP-секреты требуют re-enrollment/миграции; SMTP без TLS не использует `AUTH` (без
  `allowInsecureAuth`); CORS без wildcard+credentials.
- [ ] Healthchecks/readiness (`/health/live`, `/health/ready`) подключены к оркестратору;
  queue/scheduler-воркеры запущены под systemd/supervisor с graceful stop.
- [ ] Включены audit log, structured JSON-логи с маскированием секретов, метрики/трейсинг
  (OTLP) и алерты; dev-профайлер/toolbar в production выключены (no-op автоматически).
- [ ] Миграции/бэкапы/восстановление проверены; destructive-команды требуют `--force`.
- [ ] Webhooks: `SafeWebhookUrlPolicy` (без `allowPrivate`; даже при `allow_private=true`
  metadata/link-local/special-range блокируются), IP pinning/`addressFilter`,
  egress-фильтрация, HTTPS, подпись с привязкой `webhookId` (без `allowLegacySignatures`), replay
  store, `SafeWebhookHttpClientInterface`/`HttpClient` (без `allowUnsafeRedirectingClient`),
  неблокирующие ретраи (`delay`/`nextAttemptAt`), мониторинг DLQ (`retryFailed()` из
  cron/scheduler); WebSocket Hub fail-closed (`allowAnonymous: false`); CORS без
  wildcard+credentials.
- [ ] CI зелёный: `composer validate`, `composer audit`, PHPStan, PHPUnit, skeleton, бенчмарк-
  пороги.
- [ ] TLS на сервере (`TlsOptions`/HTTPS), минимальный TLS 1.2; за reverse proxy — корректные
  `trusted_proxies` и `X-Forwarded-*`.

## Ограничения и планы

- **API-only:** шаблонизатор/HTML-слой не входят; в планах — собственный асинхронный
  шаблонизатор (вне текущего ядра).
- **Только собственный runtime:** нет PHP-FPM/RoadRunner/Swoole/FrankenPHP адаптеров.
- **Данные:** результат SQL-запросов материализуется в память (нет cursor/stream API); ORM не
  поддерживает составные FK в связях, XML-embedded, second-level cache; `orderDeletes`
  использует heap; soft delete требует `SoftDeletableInterface`.
- **БД/кэш:** Redis-клиент не реализует Cluster/Sentinel; MongoDB — только SCRAM-SHA-256,
  один хост (без `mongodb+srv`/нескольких хостов/ретраев выбора сервера); PostgreSQL/MySQL
  integration-тесты требуют живых серверов; `DatabaseFeatureStore` использует локальные
  индексы, а тег-индексы `TagAwareCacheItemPool` сериализуются через
  `LockingStoreInterface::withLock` (включая распределённую блокировку Redis).
- **Auth/RBAC:** RBAC DB-реестр не имеет UI/админки; audit log — интерфейсы и адаптеры (нужен
  ваш sink/БД для долгосрочного хранения); роли пользователя в skeleton по-прежнему строки в
  `users` (RBAC-реестр доступен отдельно).
- **Webhooks:** для `HttpClient`/`SafeWebhookHttpClientInterface` pinning/запрет редиректов
  выполняются обёрткой/клиентом; для произвольного клиента с `allowUnsafeRedirectingClient`
  гарантий нет (только dev + egress-контроль). Ретраи неблокирующие (`delay` в корутине, вне
  корутины — отложенный `nextAttemptAt`/`retryFailed()`, фоновый воркер не обязателен); JSON-хранилища
  не шифруют секреты (только права `0600`); редиректы не поддерживаются.
- **Observability:** instrumentation-декораторы включаются опционально и не покрывают все
  возможные операции (например, Redis pipeline — одна операция); профиль запроса хранится
  in-memory (ограниченный LRU).
- **WebSocket:** broadcast/presence в нескольких воркерах требуют shared store/bridge
  (Redis). SSE реализован в `renesans/http-core` (`Renesans\Http\Sse`), но история событий и
  heartbeat остаются на стороне приложения.
- **QUIC/HTTP-3/WebTransport:** [`renesans/quic`](packages/quic/README.md) реализует QUIC v1 connection через UDP, TLS 1.3 1-RTT с ECDSA/Ed25519/RSA-PSS, KeyUpdate, PSK/session tickets, 0-RTT с replay protection, mTLS и опциональным `CertificateValidator` (trust store, цепочка, hostname только по SAN с legacy CN opt-in `allowCommonNameFallback`, критические расширения, pathLen/keyUsage/EKU/policies, name constraints DNS/IP/email/URI/DirName, политики anyPolicy/mappings/constraints, CRL/delta CRL, direct/delegated OCSP, OCSP POST/AIA-загрузка и TTL-кэш отзыва; отзыв leaf+промежуточных CA; `FetchUrlPolicy` HTTPS-only и только global unicast по умолчанию (общий `Renesans\NetworkPolicy\IpAddressPolicy` — блокируются IPv4-mapped/translated, NAT64, 6to4, Teredo, ULA/link-local/site-local/multicast и special IPv4 ranges; проверяются все A/AAAA и IP pinning; private/file/http только явным opt-in, редиректы запрещены (`maxRedirects: 0`), rate-limit), Retry, anti-amplification, loss detection/PTO, flow control, `RESET_STREAM_AT`, congestion window + pacing (`CongestionController`/`Pacer`), Retry TTL/peer-binding, Stateless Reset, метрики `QuicMetrics`, ротацию CID и `PATH_CHALLENGE`/migration; HTTP/3 с QPACK dynamic/Huffman, GOAWAY/cancel, server push, RFC 9218 priorities и per-stream priority scheduler в `QuicConnection` (control/ACK первыми, data по urgency 0..7, non-incremental раньше incremental, FIFO и round-robin для incremental, перестроение при смене приоритета, приоритетные ретрансмиссии, HTTP/3 control/QPACK streams с `u=0`), WebTransport-h3 draft-17 с flow-control/blocked capsules, DRAIN/CLOSE, reset propagation и буферизацией ранних потоков/датаграмм, а также WebTransport over HTTP/2 по draft-ietf-webtrans-http2-16 (`Http2WebTransportAdapter` + общий `Http2Connection`/`Renesans\Http2\Connection\*`, `StreamByteTransport`/`ServerConnectionByteTransport`, `WebTransportHttp2Settings`/`WebTransportInit`, `WebTransportCapsule` и логические WT-потоки в capsules на одном extended CONNECT stream, `Http2WebTransportServer` поверх `Connection`/event loop и `HttpServer::onWebTransport()`). Security defaults: TLS-клиент проверяет сертификат по системным CA с обязательным `serverName` (отключение только явным `insecure: true`); `QuicServer` — `requireRetry=true`, per-IP rate-limit 100 pps/burst 200, `maxConnections=1024`, `maxConnectionsPerPeer=8`, `maxIdleTimeout=30s`, callbacks после валидации; `QuicConnection` — `addressValidated=false` до валидации, 3× anti-amplification, лимиты входящих стримов по `initial_max_streams_*`, enforced idle timeout/PTO limit (закрытие `NO_VIABLE_PATH`), coalesced-датаграммы/PN>2³², frame-level enforcement по encryption level, application callbacks 0-RTT/1-RTT только после handshake/валидации, HTTP/3 `onRequest` после ready (аутентифицированные 0-RTT STREAM/запросы принимаются после проверки ticket/replay-cache через `isEarlyDataAuthenticated()`, pre-auth Initial/Handshake не доставляются); 0-RTT в multi-worker — `ServerTicketStore::forMultiWorker()`/`requireSharedReplayCache: true` (in-memory cache только single-worker). Ограничения: draft-16 не финальный RFC, коды ошибок `WT_ERROR`/`WT_STREAM_STATE_ERROR`/`WT_FLOW_CONTROL_ERROR` выбраны как 0x100..0x102; нет полного HTTP/2 priority scheduler (PRIORITY валидируется/сохраняется); при `onWebTransport()` h2-соединения HttpServer полностью уходят в обработчик (обычные PSR HTTP/2 одновременно не обслуживаются); mid-connection обновления стандартных SETTINGS не пересоздают FrameParser/HPACK decoder. Не реализованы готовый сетевой адаптер распределённого 0-RTT replay-кэша (есть callable Redis adapter), OCSP nonce, per-CID reset-токены/rate-limit. Прикладной транспорт по-прежнему TCP/TLS HTTP/1.1 и HTTP/2.
- **Экосистема:** нет GraphQL/gRPC, multi-tenancy, платежей/SMS/push, админ-панели, встроенной
  обработки изображений; есть HTTP-клиенты Qdrant/Manticore без индексатора.
- **Пакетные границы:** baseline слоёв `scripts/check-package-dependencies.php` пуст;
  провайдеры/команды/`ConsoleKernel` вынесены в `renesans/application-bindings` — единственный
  интеграционный пакет, которому разрешено зависеть от `application`/`console`. `renesans/redis`
  подключён через `suggest` в 16 пакетах; `renesans/console` и `application` не требуют
  `ext-pcntl`, `event-loop` использует его опционально. Пакеты не публикуются отдельно в
  Packagist: подключение — через path-репозиторий `packages/*` или git-тег монорепозитория.
  Пакеты с тестами объявляют `phpunit/phpunit` и тестовые зависимости в `require-dev`.
  Внутренние декомпозиции
  (`QuicConnection` 3581→1785, `Http3Connection` 2236→1777, `Http2WebTransportSession` 2075→1134,
  `HttpServer` 1169→290, DI `Container` 1920→551, `HttpKernel` 1190→185, `EntityManager`
  2349→1108, `UnitOfWork` 1935→708, `AppServiceProvider` 700→163, `S3Filesystem` 1107→377,
  `Denormalizer` 1168→47, `SchemaGenerator` 1657→128, `MetadataFactory` 1470→807,
  `XmlMappingLoader` 958→119, `RateLimitServiceProvider` 1470→31,
  `ObservabilityServiceProvider` 1335→36, `MailerServiceProvider` 1156→72,
  `FeaturesServiceProvider` 705→59; провайдеры RateLimit/Observability/Mailer/Features вынесены
  в 28 внутренних helper-классов `Internal\*`) и длинные методы (`buildOperation` 365→95, `validate` 232→44,
  `ResponseSerializer::send` 217→110, `PacketCipher::open` 232→77, `EventLoop::tick` 257→82;
  дополнительно декомпозированы 15 методов >150 строк/CC ≥ 40) сохраняют публичный API; общий
  HTTP/2 connection-слой вынесен в `Renesans\Http2\Connection\*`.

## Пакеты

Всего **76** пакетов (линия `0.1.0`, релиз 2026-12-31; изменения после релиза — в `[Unreleased]`); у каждого есть
`packages/<name>/README.md`; тесты HTTP-слоя лежат в `packages/http/tests`. Корневой `composer.json` подключает `packages/*` как
path-репозитории, поэтому в монорепо они доступны по именам. Полный справочник —
[`docs/reference/packages.md`](docs/reference/packages.md).

| Зона | Пакеты |
|---|---|
| Ядро и рантайм | `application`, `application-bindings`, `di`, `config`, `event-loop`, `coroutine`, `server`, `runtime`, `console`, `events`, `reflection`, `dev-server` |
| HTTP и API | `http` (метапакет), `http-core`, `http-server`, `http2`, `http-message`, `http-client`, `openapi`, `websocket`, `webhooks`, `dns`, `quic` |
| Данные | `database`, `database-postgres`, `database-mysql`, `database-sqlite`, `orm`, `migrations`, `mongodb`, `mongodb-odm`, `redis`, `cache` |
| Auth и security | `auth`, `auth-contracts`, `auth-rbac`, `auth-audit`, `auth-passkeys`, `auth-storage`, `auth-storage-auth`, `auth-storage-oauth2-server`, `auth-storage-oauth2-client`, `auth-storage-oidc`, `auth-storage-webauthn`, `auth-storage-two-factor`, `auth-storage-rate-limit`, `session`, `cookie`, `csrf`, `security`, `network-policy`, `password`, `encryption`, `jwt`, `two-factor`, `webauthn`, `oauth2-server`, `oauth2-client`, `oidc`, `rate-limit` |
| Фоновые задачи и коммуникации | `queue`, `scheduler`, `mailer`, `translation` |
| Валидация, сериализация, утилиты | `validation`, `serializer`, `filesystem`, `webdav`, `state-machine`, `features`, `observability`, `logger`, `manticore`, `qdrant`, `testing`, `testing-phpunit` |

## Структура репозитория

```text
.
├── .github/                 # CI, Dependabot, шаблоны issue/PR
├── LICENSE                  # MIT
├── CHANGELOG.md / SECURITY.md / CONTRIBUTING.md / CODE_OF_CONDUCT.md
├── Makefile                 # цели разработки, тестов, анализа, бенчмарков, docs-api
├── bin/console              # корневая консоль
├── config/                  # конфигурация корневого приложения/команд
├── composer.json            # path-репозитории packages/* и скрипты
├── docker-compose.yml       # php, postgres, mysql, mongo, redis, qdrant, manticore (секреты обязательны)
├── docker/php/              # Dockerfile образа renesans/php:8.6 (расширения, PCOV, Composer, PIE)
├── docs/                    # MkDocs: guides, architecture, reference, en, API Reference
├── packages/                # 76 пакетов: README, composer.json, src (кроме http), tests
├── benchmarks/              # бенчмарки, пороги, Docker-стенд
├── scripts/                 # generate-api-reference.php, check-package-dependencies.php, check-coverage.php, check-code-hygiene.php
├── skeleton/                # эталонное приложение (auth API, health, миграции, CLI, тесты)
├── tests/                   # корневые интеграционные тесты окружения/HTTP/HTTP2
├── phpstan.neon             # PHPStan level 8
├── phpunit.xml              # наборы пакетов + корень
└── .php-cs-fixer.dist.php   # PSR-12
```

## Лицензия

[MIT](LICENSE) © 2026 Renesans contributors. Условия использования, сообщение об уязвимостях и
правила участия — в [`SECURITY.md`](SECURITY.md), [`CONTRIBUTING.md`](CONTRIBUTING.md) и
[`CODE_OF_CONDUCT.md`](CODE_OF_CONDUCT.md).
