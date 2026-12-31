# Renesans

**Renesans** — асинхронный backend-фреймворк на PHP 8.6, собранный как монорепозиторий
Composer-пакетов `renesans/*`. В него входят собственный event loop на нативном Polling API,
Fiber-корутины, TCP/TLS-транспорт, HTTP/1.1 и HTTP/2 серверы и клиент, WebSocket, корутиновые
драйверы PostgreSQL/MySQL/SQLite/MongoDB/Redis, ORM с миграциями, полноценный стек
аутентификации (сессии, JWT, API-токены, OAuth2/OIDC, WebAuthn/passkeys, 2FA, rate limiting),
WebDAV, dev-супервизор и production process manager.

## Возможности

- **Event loop и корутины** — `EventLoop` поверх `Io\Poll\*` PHP 8.6, `async`/`await`, `Future`,
  `Channel`, `Mutex`, `Semaphore`, `TaskGroup`, отмена; Fiber-локальный `Loop::scoped()` и
  `CoroutineContext`/`LoopContext` (внутри корутины `Loop::get()` возвращает её цикл).
- **HTTP/1.1 и HTTP/2** — метапакет `renesans/http` (`http-core`: роутер/middleware/CORS/статика/SSE,
  `http-server`: `HttpServer` и транспорт HTTP/1.1/HTTP/2; общий namespace `Renesans\Http\`),
  keep-alive, pipelining, chunked и потоковые тела, PSR-15 middleware,
  роутер с группами/именованными маршрутами/per-route middleware и контроллерами, CORS,
  `multipart/form-data`, content negotiation, Server-Sent Events (SSE, `SseEvent`/`SseResponse`),
  Problem Details (RFC 9457), статика с
  precompressed-сайдкарами, сжатие gzip/deflate/zstd/brotli, in-memory и Redis-кэш ответов, TLS
  с ALPN `h2`/`http/1.1`, h2c prior knowledge/`Upgrade`, Server Push, защита от slowloris,
  backpressure/инкрементальный парсер HTTP/2, upgrade через middleware, maintenance mode,
  версионирование API, dev error pages/профайлер; HTTP/1.1 закрывает TE+CL/HTTP-1.0-TE и сверяет
  `Content-Length`, HTTP/2 валидирует connection-specific/TE/Content-Length/pseudo-заголовки и
  логирует ошибки через опциональный PSR-3 logger, Router нормализует `%2F`/dot-segments и
  ограничивает method-кэш.
- **HTTP-клиент** — PSR-18, keep-alive пул, лимиты активных соединений, h2c, ALPN, редиректы,
  сжатие, потоковые запросы/ответы, server push, асинхронный DNS с кешем/coalescing, лимиты и
  idle-sweep, синхронный режим вне корутин; TLS floor 1.2+, отклонение ответов TE+CL. 
- **WebSocket** — сервер/клиент RFC 6455 (`ws://`/`wss://`), Origin/аутентификация до `101`,
  hub с комнатами/presence/broadcast и pub/sub-мостом для нескольких воркеров.
- **QUIC, TLS 1.3, HTTP/3 и WebTransport** — `renesans/quic` поверх `UdpSocket`
  (`renesans/server`): QUIC v1 connection (Initial/Handshake/1-RTT, CRYPTO/STREAM reassembly,
  ACK, DATAGRAM, Version Negotiation, Retry, anti-amplification, PTO, flow control,
  RESET_STREAM/STOP_SENDING, `RESET_STREAM_AT`, loss detection/PTO, congestion window + pacing,
  CID rotation, PATH_CHALLENGE и миграция, idle timeout/PTO limit, лимиты входящих стримов,
  coalesced-датаграммы/PN>2³²), TLS 1.3 1-RTT (X25519, ECDSA/Ed25519/RSA-PSS,
  KeyUpdate, PSK/session tickets, 0-RTT с replay protection (HTTP/3 принимает аутентифицированные
  0-RTT STREAM/запросы через `isEarlyDataAuthenticated()`, pre-auth Initial/Handshake — нет), mTLS,
  проверка сертификата клиентом по умолчанию через системные CA с обязательным `serverName`
  (`insecure: true` — только явный opt-out),
  `CertificateValidator` с pathLen/keyUsage/EKU/policies, name constraints DNS/IP/email/URI/
  DirName, политики anyPolicy/mappings/constraints, CRL/delta CRL, direct/delegated OCSP,
  OCSP POST/AIA-загрузкой и TTL-кэшем отзыва), HTTP/3 (SETTINGS, HEADERS/DATA, QPACK
  dynamic/Huffman, GOAWAY/cancel, server push, RFC 9218 priorities и per-stream priority
  scheduler в `QuicConnection`: control/ACK первыми, data по urgency 0..7, non-incremental
  раньше incremental, FIFO и round-robin для incremental, перестроение при смене
  приоритета, ретрансмиссии с актуальным приоритетом, control/QPACK streams с `u=0`) и
  WebTransport-h3 draft-17 (extended CONNECT, потоки 0x41/0x54, HTTP Datagrams,
  flow-control/blocked capsules, DRAIN/CLOSE, reset propagation, буферизация ранних
  потоков/датаграмм) и WebTransport over HTTP/2 по draft-ietf-webtrans-http2-16
  (`Http2WebTransportAdapter` + `Http2Connection` на примитивах `renesans/http2`,
  `StreamByteTransport`/`ServerConnectionByteTransport`, `WebTransportHttp2Settings`/
  `WebTransportInit`, `WebTransportCapsule` и логические WT-потоки в capsules на одном
  extended CONNECT stream, `Http2WebTransportServer` поверх `Connection`/event loop и
  `HttpServer::onWebTransport()`), подключаемый 0-RTT replay cache, Retry/Stateless Reset
  hardening, метрики `QuicMetrics` и UDP-тест миграции 4-tuple.
  Ограничения WebTransport over HTTP/2: draft-16 не финальный RFC (коды ошибок 0xTBD
  отображены на 0x100..0x102), нет полного HTTP/2 priority scheduler, при установленном
  `HttpServer::onWebTransport()` все h2-соединения сервера уходят в обработчик (обычные PSR
  HTTP/2 одновременно не обслуживаются, HTTP/1.1 работает), mid-connection обновления
  стандартных SETTINGS не пересоздают FrameParser/HPACK decoder (WT-лимиты работают).
  Не реализованы готовый сетевой адаптер distributed 0-RTT replay cache (есть callable
  Redis adapter), OCSP nonce и per-CID reset-токены/rate-limit.
- **Server-Sent Events** — `Renesans\Http\Sse\SseEvent`/`SseResponse` поверх `StreamingBody`:
  многострочные `data`, `id`/`event`/`retry`, JSON-события, комментарии, `Last-Event-ID`,
  HTTP/1.1 chunked и HTTP/2.
- **Данные** — пул соединений (без гонок `lastInsertId`), собственные драйверы PostgreSQL, MySQL,
  SQLite (без PDO), MongoDB/ODM, Redis RESP2/RESP3; TLS/ACL для Redis/БД/MongoDB, LRU prepared
  statements; PSR-6/16 кэш (батчи, теги, single-flight, безопасная сериализация); DataMapper ORM
  (батч-загрузка N+1, `#[Embedded]`, QueryBuilder SELECT/UPDATE/DELETE, пагинация, репозитории,
  soft delete), миграции `fresh/reset/refresh`, сиды и фабрики; очереди `InMemory`/`Redis`/
  `Database` с воркерами, retry/backoff/DLQ и graceful stop; планировщик cron с Redis-блокировками;
  локальное и S3/MinIO-хранилище с SigV4 и подписанными URL.
- **Auth и security** — Argon2id-пароли, сессии/cookies/CSRF, guards и реестр именованных
  guard'ов, Gate/политики (`renesans/auth-rbac`), RBAC (иерархия, wildcard, in-memory и БД-реестр),
  контракты `renesans/auth-contracts`, audit log (`renesans/auth-audit`),
  remember-me, password reset/email verification, API-токены (deny-all для пустых permissions,
  выдача только из интерактивной сессии), OAuth2 server/client (device grant, PAR, DPoP,
  JAR/JARM), OIDC RP/Provider, WebAuthn/passkeys, TOTP/HOTP 2FA, rate limiting (корректный
  `X-Forwarded-For`, TTL/LRU, `EVALSHA`), security-заголовки/CSP/HSTS/trusted proxies, webhooks
  с SSRF-политикой и HMAC-подписями, fuzz/conformance-тесты парсеров.
- **Сервисы и инфраструктура** — Application/DI/Config/ConfigCache/Console/Logger, события
  PSR-14 и lifecycle-события, почта (MIME/SMTP/TLS/DKIM, шаблоны писем, уведомления с каналами и
  очередью), i18n/склонения с coroutine-safe локалью, feature flags (Redis/БД, аудит), шифрование
  XChaCha20-Poly1305 и секреты, OpenAPI 3.1 (генерация + runtime-валидация), health/readiness/
  Prometheus/OTel-трейсинг/access log/инструментация БД/Redis/очередей/HTTP-клиента, WebDAV
  Class 2, dev-супервизор с inotify, многопроцессный `Runtime` с graceful reload и TLS reload без
  рестарта, `renesans/testing` (TestClient, фабрики, фейки), бенчмарки с пороговыми проверками в CI.

## Быстрый старт

```bash
cp .env.example .env
for key in POSTGRES_PASSWORD MYSQL_PASSWORD MYSQL_ROOT_PASSWORD MONGO_PASSWORD REDIS_PASSWORD; do
  sed -i.bak "s|^${key}=.*|${key}=$(openssl rand -hex 32)|" .env && rm -f .env.bak
done
make up
make composer ARGS="install"

docker compose exec -T php php skeleton/bin/console list
docker compose exec -T php php skeleton/bin/console migrate
docker compose exec -T php php skeleton/bin/console serve
docker compose exec -T php php skeleton/public/index.php
```

`docker-compose.yml` требует явные пароли (`${VAR:?}`) и запускает Redis с `--requirepass`,
поэтому без сгенерированных секретов запуск завершится ошибкой. Полная инструкция —
в [`guides/installation.md`](guides/installation.md).

Готовый каркас содержит JSON API аутентификации (регистрация, вход с 2FA и passkeys, сброс
пароля, подтверждение email, API-токены, CSRF/rate limit), провайдеры, healthchecks
(`/health`, `/health/live`, `/health/ready`), security headers и кросс-СУБД миграции
(SQLite/PostgreSQL/MySQL); см. [`skeleton/README.md`](https://github.com/ivlev-dev/renesans/blob/main/skeleton/README.md).
Подробное описание всех возможностей, быстрый старт и пакеты — в корневом
[`README.md`](https://github.com/ivlev-dev/renesans/blob/main/README.md).

Проверка:

```bash
curl -i -H 'X-Request-Id: demo-1' http://127.0.0.1:8080/health
```

Минимальный HTTP-сервер на `HttpKernel`:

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
        'handler' => static fn ($request) => new Response(200, ['Content-Type' => 'text/plain'], 'OK'),
        'middleware' => [],
    ],
]));

(new HttpKernel($app))->run();
```

## Документация

### Гайды

- [Установка и запуск окружения](guides/installation.md)
- [Конфигурация, DI, Application и консоль](guides/config-di-console.md)
- [HTTP-сервер: Router, middleware, статика, сжатие, кэш](guides/http-server.md)
- [HTTP API-слой: роутинг, CORS, multipart, ошибки, версии](guides/http-api.md)
- [Dev-инструменты: страницы ошибок, профайлер, maintenance](guides/dev-tools.md)
- [WebSocket](guides/websocket.md)
- [Server-Sent Events (SSE)](guides/sse.md)
- [QUIC, HTTP/3 и WebTransport: статус](guides/quic.md)
- [События](guides/events.md)
- [Файлы, S3/MinIO и загрузки](guides/filesystem.md)
- [Переводы и локализация](guides/translation.md)
- [Валидация](guides/validation.md)
- [Сериализация JSON/XML](guides/serializer.md)
- [OpenAPI 3.1](guides/openapi.md)
- [Feature flags](guides/features.md)
- [Security: заголовки, CSP, trusted proxies](guides/security.md)
- [Шифрование и секреты](guides/encryption.md)
- [Машина состояний](guides/state-machine.md)
- [База данных, SQLite, миграции и ORM](guides/database.md)
- [Драйверы БД: SQLite, PostgreSQL, MySQL](guides/database-drivers.md)
- [Redis-клиент](guides/redis.md)
- [Кэш PSR-6/PSR-16](guides/cache.md)
- [Redis и кэш (обзор)](guides/redis-cache.md)
- [Сессии, cookies и CSRF](guides/sessions-cookies-csrf.md)
- [Аутентификация, авторизация, API-токены и rate limiting](guides/auth.md)
- [Двухфакторная аутентификация и WebAuthn/passkeys](guides/two-factor-webauthn.md)
- [OAuth 2.0 и OpenID Connect](guides/oauth2-oidc.md)
- [Почта: MIME, SMTP, DKIM](guides/mailer.md)
- [Webhooks: подписи, SSRF-политика, ретраи и DLQ](guides/webhooks.md)
- [Логирование, health, метрики, трейсинг](guides/observability-logging.md)
- [WebDAV](guides/webdav.md)
- [Dev-режим: serve и inotify](guides/dev-mode.md)
- [Очереди, планировщик, CLI и graceful shutdown](guides/queue-scheduler.md)
- [Production deployment, релиз и масштабирование](guides/production.md)
- [Тестирование и статический анализ](guides/testing.md)

### Архитектура

- [Обзор архитектуры монорепозитория](architecture/overview.md)
- [Границы пакетов и декомпозиция](architecture/package-decomposition.md)
- [Контракт исключений и ошибок](architecture/exception-contract.md)
- [Жизненный цикл HTTP/1.1 и HTTP/2 запроса](architecture/http-lifecycle.md)
- [Event loop и корутины](architecture/event-loop.md)
- [Application, DI и конфигурация](architecture/application-di.md)
- [Архитектура auth-стека](architecture/auth-stack.md)
- [OAuth2 и OpenID Connect](architecture/oauth2-oidc.md)
- [WebAuthn/passkeys и 2FA](architecture/webauthn-2fa.md)
- [Персистентность и auth-хранилища](architecture/persistence.md)
- [Dev- и production-рантайм](architecture/runtime-dev.md)

### Справочники

- [Пакеты: namespace и назначение](reference/packages.md)
- [API Reference (генерируется из исходников)](reference/api/index.md)
- [Команды Makefile и консоли](reference/commands.md)
- [Бенчмарки и пороги](reference/benchmarks.md)
- [Окружение, Docker-сервисы и переменные](reference/environment.md)

### English documentation

- [English overview and docs index](en/index.md)
- [Quickstart](en/quickstart.md)

### Лицензия, версии и границы

- Лицензия — MIT (`LICENSE`); проект следует Semantic Versioning, текущая линия пакетов — `0.1.0`
  (релиз 2026-12-31); изменения после релиза — в разделе `[Unreleased]` (`CHANGELOG.md`).
- Фреймворк API-only (без шаблонизатора); production-деплой поддерживается только собственным
  runtime `renesans/runtime` (без адаптеров PHP-FPM/RoadRunner и аналогов).
- JWT-валидация по умолчанию требует `exp`; OAuth2 PKCE по умолчанию разрешает только `S256`
  (`plain` — только явной опцией `allowPlainPkce: true`).
- В `skeleton` подключены `SecurityHeadersMiddleware` и `/health`, `/health/live`, `/health/ready`.

### Актуальные security-дефолты и миграции

- **76 пакетов** (добавлены `application-bindings`, `auth-audit`, `auth-passkeys`,
  `auth-contracts`, `auth-rbac`, `auth-storage-auth`/`-oauth2-server`/`-oauth2-client`/`-oidc`/
  `-webauthn`/`-two-factor`/`-rate-limit`, `http-core`, `http-server`, `testing-phpunit`,
  `network-policy`);
  `renesans/http` — метапакет совместимости, `auth-contracts`/`auth-rbac` выделены из `auth`
  (BC-алиасы сохранены); ServiceProvider'ы, `ConsoleKernel` и прикладные команды
  перенесены в `renesans/application-bindings` (`Renesans\Bindings\<Domain>`), baseline слоёв
  в `scripts/check-package-dependencies.php` пуст. Для всех перенесённых ServiceProvider'ов
  сохранены BC-алиасы старых FQCN (`autoload.files` в `application-bindings`; команды и
  `ConsoleKernel` алиасов не имеют). `ClientIpRateLimitKeyResolver` теперь
  `Renesans\RateLimit\ClientIpRateLimitKeyResolver` (старый FQCN
  `Renesans\Security\ClientIpRateLimitKeyResolver` — BC-алиас), адаптеры Runtime —
  `Renesans\Application\Runtime\{HttpServerWorker,TcpServerWorker}`; SQL-хранилища auth
  разнесены по `auth-storage-*` с BC-алиасами старых FQCN; `testing` не требует PHPUnit в runtime
  (`testing-phpunit`), `console`/`application` — без обязательного `ext-pcntl`.
- **QUIC/HTTP-3/WebTransport:** TLS-клиент проверяет сертификат по системным CA с обязательным
  `serverName` (отключение только явным `insecure: true`); `QuicServer` по умолчанию
  `requireRetry=true`, per-IP rate-limit
  100 pps/burst 200, `maxConnections=1024`, `maxConnectionsPerPeer=8`, `maxIdleTimeout=30s`,
  callbacks после валидации;
  frame-level enforcement по encryption level, 3× anti-amplification до `addressValidated`,
  HTTP/3 `onRequest` после ready (аутентифицированные 0-RTT потоки принимаются, pre-auth
  Initial/Handshake не доставляются); `FetchUrlPolicy` для revocation/AIA — HTTPS-only и только
  global unicast на общем `NetworkPolicy\IpAddressPolicy` (IPv4 special-purpose ranges, IPv6 вне
  `2000::/3`, IPv4-mapped/translated, NAT64, 6to4, Teredo, ULA/link-local/site-local/multicast
  блокируются; проверяются все A/AAAA и IP pinning), private/file/http только явным opt-in,
  редиректы (`maxRedirects: 0`) и rate-limit; SAN-only hostname (`allowCommonNameFallback` legacy
  opt-in), critical extensions, отзыв leaf+intermediates; для 0-RTT в multi-worker —
  `ServerTicketStore::forMultiWorker()`/`requireSharedReplayCache`.
- **Web/auth:** CORS `allowedOrigins=['*']` + `allowCredentials=true` → `InvalidArgumentException`;
  OIDC HTTPS-only issuer/endpoints (`allowedEndpointHosts`, `allowInsecureHttp` только loopback/dev),
  non-redirecting HTTP-транспорт с IP-фильтром `EndpointAddressPolicy` (только global unicast на
  общем `IpAddressPolicy`), отклонение произвольных PSR-18 клиентов без
  `NonRedirectingHttpClientInterface` + `AddressFilteringHttpClientInterface` (`withAddressFilter()`)
  или `allowUnsafeRedirectingClient`, всех `3xx`, перевалидация cached/injected discovery metadata
  через `PolicyAwareDiscoveryCacheInterface`/`getForPolicy()` под текущие опции (отравленные
  записи удаляются), повторная обёртка транспорта не ослабляет политику; WebSocket Hub
  fail-closed (`allowAnonymous: false`); webhooks привязывают
  `webhookId` к HMAC-подписи,
  требуют replay-store/safe PSR-18 клиент/`HttpClient` с pinning (`SafeWebhookHttpClientInterface`,
  `allowLegacySignatures`/`allowUnsafeRedirectingClient` только opt-in), редиректы/`3xx` отклоняются,
  ретраи неблокирующие, `WebhookDnsResolutionException` ретраится, `allow_private=true` не
  открывает metadata/link-local/special ranges; fail-closed: неявный memory-store rate-limit в
  production запрещён (`allow_implicit_memory` opt-in), `TwoFactorManager::create()` без общего
  `TimeStepStoreInterface` бросает `InsecureTimeStepStoreException`, introspection deny-by-default
  (`introspectionClients`), атомарная ротация refresh (`consumeByHash`), OIDC JWKS cooldown 30 с;
  JWT пиннит `alg`/`typ`; password reset/email verification anti-enumeration: одинаковая
  последовательность `save()` + один `deleteByTokenHash()` для известного и неизвестного
  пользователя;
  TOTP-секреты шифруются callbacks/AAD (fail-closed, старые base64 не читаются, `APP_KEY` ≥32
  символа в skeleton); remember-me атомарный consume + tombstones (`auth_remember_token_consumed`,
  для существующих БД перезапустите `AuthSchema`/миграцию).
- **Хранилища/утилиты:** PostgreSQL/MySQL/Redis/MongoDB включают TLS с проверкой для удалённых
  хостов (plaintext только loopback/явный `sslmode=disable`/`allowInsecure`/`tls=false`);
  Qdrant/Manticore/S3 — HTTPS по умолчанию; `ConfigCache`/`ReflectionCache`/OpenAPI-кэш —
  `0700`/`0600`; `ConfigCache` хранит JSON (`format: 2`, без `include`/`require`, проверка
  владельца/прав/symlink, старые PHP-кэши игнорируются) и инвалидируется по `.env`/конфигам,
  требует `ext-posix` (без него fail-closed; явный небезопасный opt-in
  `allowInsecureMissingPosixFallback(true)` — только для не-POSIX/разработки),
  ReflectionCache не исполняет PHP, OpenAPI кэширует JSON; `LineFormatter` экранирует
  CR/LF/control; `SwaggerUiHandler` фиксирован на `swagger-ui-dist@5.36.0` с SRI.
- **Тесты/CI/бенчмарки:** `ServiceAvailability` + `RENESANS_TEST_REQUIRE_SERVICES`/
  `RENESANS_TEST_SKIP_SERVICES`/`RENESANS_REQUIRE_EXTENSIONS`/`CI=true`; CI запускает h2c-бенчмарк
  клиента, PHPStan level 8 без baseline (включая `packages/*/tests` всех 76 пакетов), проверку
  гигиены кода (`scripts/check-code-hygiene.php`: пустой `catch`/`@` с обработкой ошибок или
  обоснованием, временных allowlist нет, `eval` только по allowlist `ProxyGenerator`,
  `unserialize` с `allowed_classes`), PHP-CS-Fixer по всему проекту, API-drift, MkDocs strict с
  проверкой ссылок, security-сканирование и coverage-гейт
  `scripts/check-coverage.php --min-total=80 --min-critical=70 --min-branch=40 --min-file-line=1 --min-class-line=1`; `run-packages.php --only=...`
  пишет частичный отчёт, `run-micro.php --self-test` проверяет медиану (чётные/нечётные раунды).
- **English docs** поддерживаются с частичным паритетом (ключевые auth/cache/console/queue/
  installation/production обновлены; канонический полный набор — русские гайды в этом индексе).

Дополнительно: [`README.en.md`](https://github.com/ivlev-dev/renesans/blob/main/README.en.md), [`benchmarks/THRESHOLDS.md`](https://github.com/ivlev-dev/renesans/blob/main/benchmarks/THRESHOLDS.md),
[`skeleton/README.md`](https://github.com/ivlev-dev/renesans/blob/main/skeleton/README.md), [`benchmarks/README.md`](https://github.com/ivlev-dev/renesans/blob/main/benchmarks/README.md) и
README каждого пакета в `packages/<name>/README.md`.
