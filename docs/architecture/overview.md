# Архитектура монорепозитория

## Обзор

Renesans — набор Composer-пакетов `renesans/*`, образующих цельный асинхронный backend-стек на
PHP 8.6. Три технических опоры:

1. **Нативный Polling API PHP 8.6** (`Io\Poll\Context`, `Io\Poll\Watcher`, `Io\Poll\Backend`) —
   собственный event loop без C-расширений и `stream_select()`.
2. **Fiber-корутины** — `async`/`await`, `Future`, `Channel`, `Mutex`, `Semaphore`, `TaskGroup`,
   отмена через `CancellationToken`.
3. **Собственные серверы и протоколы** — TCP/TLS, HTTP/1.1, HTTP/2, WebSocket, DNS-клиент, Redis,
   PostgreSQL/MySQL/SQLite/MongoDB драйверы.

Все задержки принимаются как `int` (секунды), `float` (доли секунды) или `Time\Duration`.

## Слои и зависимости

```mermaid
flowchart TD
    Skeleton["Skeleton / приложение"] --> App["Application, Console, Skeleton"]
    Skeleton --> Bindings["application-bindings: ServiceProviders, ConsoleKernel, команды"]
    Bindings --> App
    Bindings --> Http["renesans/http (метапакет) → http-core + http-server (HTTP/1.1 + HTTP/2)"]
    Bindings --> Auth["Auth + AuthContracts + AuthRbac, AuthAudit, AuthPasskeys, OAuth2, OIDC, WebAuthn, TwoFactor, RateLimit"]
    Bindings --> Data["ORM, Migrations, Cache, Session, Queue, Scheduler"]
    Http --> Server["TcpServer, TLS, ALPN, UDP"]
    Http --> Message["PSR-7/PSR-17 http-message"]
    Http --> Http2["renesans/http2: Frames/HPACK + Connection\*"]
    Http --> Ws["WebSocket"]
    Http --> Quic["QUIC / HTTP3 / WebTransport"]
    Quic --> Http2
    Quic --> Server
    Auth --> Storage["Redis (suggest) + AuthStorage core + auth-storage-* адаптеры"]
    Auth --> Crypto["Password, JWT, Encryption, Cookie"]
    Data --> DB["Database Core + Postgres/MySQL/SQLite/Mongo"]
    Data --> Redis["Redis RESP3 Client (optional suggest)"]
    Server --> Loop["EventLoop"]
    Loop --> Poll["Native Polling API"]
    DB --> Loop
    Redis --> Loop
    Auth --> Session["Session + CSRF + Cookie"]
    App --> DI["DI Container + Config + Logger"]
    Ws --> Http
```

Направление зависимостей — от прикладных пакетов к транспорту, данным и рантайму. Пакеты не
содержат циклических зависимостей: например, HTTP-пакеты (`renesans/http-core`/`http-server`) не знают
о `renesans/auth`, `renesans/auth-contracts` не зависит от `auth`/`auth-rbac`, а
`renesans/rate-limit` читает `AuthContext` только по строке класса-атрибута. `renesans/security`
больше не зависит от `rate-limit` (`ClientIpRateLimitKeyResolver` перенесён в
`Renesans\RateLimit`; старый FQCN `Renesans\Security\ClientIpRateLimitKeyResolver` сохранён как
BC-алиас в `renesans/rate-limit`), `renesans/auth-storage` больше не тянет доменные пакеты, а
`renesans/runtime` не зависит от `renesans/http`/`renesans/server`.

## Пакеты по зонам ответственности

| Зона | Пакеты | Назначение |
|------|--------|------------|
| Рантайм | `event-loop`, `coroutine`, `reflection` | Event loop на Polling API, корутины/Future/каналы, кэш рефлексии |
| Каркас и интеграция | `config`, `di`, `application`, `console`, `application-bindings`, `logger`, `runtime` | Конфигурация/`.env`, PSR-11 DI, жизненный цикл приложения, CLI, провайдеры/команды/ConsoleKernel, PSR-3, production process manager |
| Транспорт и протоколы | `server`, `http-message`, `http2`, `http` (метапакет), `http-core`, `http-server`, `http-client`, `websocket`, `quic`, `webhooks`, `dns` | TCP/TLS и UDP, PSR-7/17, HTTP/2 framing/HPACK + общий `Connection\*`, прикладной HTTP-слой и HTTP-сервер/клиент, WebSocket, QUIC/TLS1.3/HTTP3/WebTransport, исходящие вебхуки, DNS |
| Хранилища | `database`, `database-postgres`, `database-mysql`, `database-sqlite`, `mongodb`, `mongodb-odm`, `redis`, `cache`, `migrations` | Пул соединений, драйверы БД, ORM/ODM, Redis-клиент, PSR-6/16, миграции |
| Прикладные сервисы | `http-client`-базированные `qdrant`, `manticore`, `mailer`, `filesystem`, `scheduler`, `queue`, `events`, `state-machine`, `validation`, `serializer`, `translation`, `features`, `encryption` | Поиск, почта, файлы, планировщик/очереди, события, валидация, сериализация, i18n, флаги, шифрование |
| Безопасность и auth | `password`, `jwt`, `cookie`, `session`, `csrf`, `auth`, `auth-contracts`, `auth-rbac`, `auth-audit`, `auth-passkeys`, `auth-storage`, `auth-storage-auth`, `auth-storage-oauth2-server`, `auth-storage-oauth2-client`, `auth-storage-oidc`, `auth-storage-webauthn`, `auth-storage-two-factor`, `auth-storage-rate-limit`, `oauth2-server`, `oauth2-client`, `oidc`, `webauthn`, `two-factor`, `rate-limit`, `security`, `network-policy` | Пароли, JWT, cookies/сессии/CSRF, guards/контракты/`Gate` и RBAC/API-токены, аудит, passkeys, OAuth2/OIDC, WebAuthn, 2FA, лимиты, security-заголовки, общая SSRF/IP-политика `IpAddressPolicy`, SQL-адаптеры |
| Прочее | `webdav`, `dev-server`, `testing`, `testing-phpunit`, `observability`, `openapi` | WebDAV Class 2, dev-супервизор, тестовые хелперы/фабрики, PHPUnit-хелперы, метрики/трассировка/health/профайлер, OpenAPI 3.1 |

Полная таблица с namespace и ссылками на README — в [справочнике пакетов](../reference/packages.md).
У всех **76** пакетов есть собственный `README.md` с примерами и описанием публичного API; справочник
пакетов и эта страница синхронизированы с актуальным составом `packages/*` (у 75 пакетов есть
`src/`, `renesans/http` — метапакет совместимости для `http-core` + `http-server`).

Сквозные возможности поверх пакетов: `renesans/observability` (health/readiness, Prometheus,
W3C tracing/OTLP, access log, `InstrumentedConnection`/`InstrumentedQueueDriver`/
`InstrumentedHttpClient`/`InstrumentedRedisClient`, dev-профайлер и debug toolbar),
`renesans/openapi` (генерация OpenAPI 3.1 из `Router`/DTO, runtime-валидация запросов/ответов),
`renesans/http` (метапакет для `http-core`: Router с группами/именами, CORS, multipart, Problem
Details, версионирование, upgrade через middleware, maintenance mode; и `http-server`: `HttpServer`,
HTTP/1.1/HTTP-2, TLS/ALPN, push, `onWebTransport()`), `renesans/events`/`scheduler`/`queue` (PSR-14,
lifecycle-события, фоновая обработка и cron), `renesans/mailer` (MIME/SMTP/DKIM, шаблоны писем и
уведомления), `renesans/webhooks` (подписи, SSRF-политика, ретраи/DLQ), `renesans/auth` (реестр
guard'ов, RBAC in-memory/БД, audit log), `renesans/features` (feature flags с Redis/БД
хранилищами), `renesans/webdav`, `renesans/testing` (in-process `TestClient`, фабрики/фейки) и
`renesans/security` (заголовки, CSP, прокси), `renesans/auth-contracts`/`renesans/auth-rbac`
(контракты и `Gate`/RBAC в `Renesans\Auth\Contracts\*` и `Renesans\Auth\Rbac\*`).

## Жизненный цикл приложения

```mermaid
sequenceDiagram
    participant CLI as bin/console or public/index.php
    participant App as Application
    participant Env as Env + Config
    participant DI as Container
    participant Providers as ServiceProviders
    participant Kernel as HttpKernel / ConsoleKernel
    participant Loop as EventLoop

    CLI->>App: new Application(basePath, config, env)
    App->>Env: load .env and config/*.php
    App->>DI: register Application, Config, Env, EventLoop
    CLI->>Kernel: run()
    Kernel->>App: boot()
    App->>Providers: register(app)
    App->>Providers: boot(app)
    Kernel->>Loop: run event loop
    Loop-->>Kernel: SIGTERM / SIGINT / shutdown
    Kernel->>App: shutdown()
    App->>DI: close() and dispose services
```

## Ключевые архитектурные решения

- **Один процесс — один event loop.** Серверы не потокобезопасны; масштабирование достигается
  запуском нескольких воркеров через `renesans/runtime` с `SO_REUSEPORT`.
- **Корутино-безопасный DI.** `Scoped`-сервисы изолированы по корутинам; async-фабрики возвращают
  `Future`, `withScope()` освобождает ресурсы после завершения запроса/задачи. `HttpServer` вызывает
  `RequestScopeInterface::run()` на каждый HTTP/1.1-запрос (включая keep-alive) и каждый
  HTTP/2-поток; `HttpKernel` по умолчанию подключает `ContainerRequestScope` поверх
  `Container::withScope()`.
- **Fiber-локальный контекст цикла и корутины.** `Coroutine` хранит текущую корутину в
  `WeakMap` (`Internal\CoroutineContext`), а `Loop::scoped(EventLoop $loop, callable $callback,
  mixed ...$args): mixed` — явный цикл в Fiber-локальном стеке (`Internal\LoopContext`). Внутри
  корутины `Loop::get()` и прокси-методы возвращают её цикл; вложенные `scoped()` перекрывают и
  восстанавливают контекст при исключении/приостановке Fiber, другие Fiber изолированы.
  `Loop::set()`/`Loop::reset()` управляют только процессным fallback-циклом.
- **HTTP разделён на слои.** `renesans/http-core` — прикладной слой (router, PSR-15 middleware,
  CORS, compression, cache, static, multipart, SSE, versioning, serialization, errors, events,
  dev/maintenance) без зависимости от транспорта; `renesans/http-server` — `HttpServer`,
  `HttpServerOptions`, HTTP/1.1/HTTP-2 и `Server/*` поверх `http-core`; `renesans/http` —
  метапакет, сохраняющий namespace `Renesans\Http\` и все прежние FQCN.
- **Только хеши секретов в хранилищах.** Пароли — Argon2id/bcrypt, OAuth2/API/remember/reset-токены —
  SHA-256, remember-me дополнительно хранит tombstone использованных selector
  (`auth_remember_token_consumed`) и отзывает семейство/пользователя при reuse; TOTP-секреты
  шифруются at rest (AAD = userId + поле) с fail-closed без encrypter/`APP_KEY`; JWT проверяются
  криптографически (pinned `alg`/`typ`) и при необходимости отзываются.
- **Production-хранилища взаимозаменяемы.** Для сессий, кэша, rate-limit, OAuth2/OIDC, WebAuthn и 2FA
  есть in-memory (тесты), Redis (опционально через `suggest`) и SQL (`renesans/auth-storage` +
  адаптеры `renesans/auth-storage-*`) реализации с атомарными операциями. Fail-closed дефолты:
  неявный memory-store rate-limit в production запрещён (`rate_limit.allow_implicit_memory` —
  opt-in), `TwoFactorManager::create()` без общего `TimeStepStoreInterface` бросает
  `InsecureTimeStepStoreException`, `IntrospectionEndpoint` denied-by-default без
  `introspectionClients`, ротация refresh атомарна (`consumeByHash`), OIDC JWKS force-refresh
  ограничен cooldown 30 с.
- **Наблюдаемость и пороги.** `renesans/observability` даёт health/readiness, метрики Prometheus,
  W3C tracing с OTLP/HTTP и access log; `benchmarks/thresholds.json` фиксирует минимальные значения
  ключевых бенчмарков, а CI проверяет их на свежих quick-отчётах (job `thresholds-check`).
- **QUIC/HTTP-3:** `renesans/quic` реализует QUIC v1 connection поверх UDP (`renesans/server`),
  TLS 1.3 1-RTT (X25519, ECDSA/Ed25519/RSA-PSS, KeyUpdate, PSK/session tickets, mTLS и
  опциональный `CertificateValidator` с pathLen/keyUsage/EKU/policies, name constraints
  DNS/IP/email/URI/DirName, политики, CRL/delta CRL и OCSP), Retry, anti-amplification, loss detection/PTO, flow control, reset/stop streams,
  `RESET_STREAM_AT`, congestion window + pacing (`CongestionController`/`Pacer`), CID
  rotation/PATH_CHALLENGE/migration, HTTP/3 (QPACK dynamic/Huffman, GOAWAY/cancel, server
  push, RFC 9218 priorities и per-stream priority scheduler в `QuicConnection`:
  control/ACK первыми, data по urgency, non-incremental раньше incremental, FIFO и
  round-robin для incremental, перестроение при смене приоритета, приоритетные
  ретрансмиссии, control/QPACK streams с `u=0`) и WebTransport-h3 draft-17 с
  flow-control/blocked capsules, DRAIN/CLOSE, reset propagation, буферизацией ранних
  потоков/датаграмм и WebTransport over HTTP/2 по draft-ietf-webtrans-http2-16
  (`Http2WebTransportAdapter` + `Http2Connection` на примитивах `renesans/http2`,
  `StreamByteTransport`/`ServerConnectionByteTransport`, `WebTransportHttp2Settings`/
  `WebTransportInit`, `WebTransportCapsule` и логические WT-потоки в capsules на одном
  extended CONNECT stream, `Http2WebTransportServer` поверх `Connection`/event loop и
  `HttpServer::onWebTransport()`).
  `CertificateValidator` покрывает name constraints (DNS/IP/email/URI/DirName), политики
  с anyPolicy/mappings/constraints, CRL/delta CRL, direct/delegated OCSP, OCSP POST/AIA-загрузку
  и TTL-кэш отзыва (`FetchUrlPolicy` на общем `NetworkPolicy\IpAddressPolicy` допускает только global unicast, проверяет все A/AAAA и
  пиннит IP); поддержан 0-RTT с подключаемым replay cache и учётом в congestion/loss
  (HTTP/3 принимает аутентифицированные 0-RTT потоки через `isEarlyDataAuthenticated()`,
  pre-auth Initial/Handshake отклоняются), Retry/Stateless Reset hardening, метриками
  `QuicMetrics` и UDP-тестом миграции 4-tuple.
  Ограничения WebTransport over HTTP/2: draft-16 не финальный RFC (коды ошибок 0xTBD
  отображены на 0x100..0x102), нет полного HTTP/2 priority scheduler (PRIORITY
  валидируется/сохраняется), при установленном `HttpServer::onWebTransport()` все h2-
  соединения сервера уходят в обработчик (обычные PSR HTTP/2 одновременно не обслуживаются,
  HTTP/1.1 работает), mid-connection обновления стандартных SETTINGS не пересоздают
  FrameParser/HPACK decoder (WT-лимиты работают). Нет готового сетевого адаптера
  distributed 0-RTT replay cache (есть callable Redis adapter), OCSP nonce, серверных
  обычных HTTP/2-потоков, а также per-CID reset-токенов/rate-limit.
- **Безопасность по умолчанию.** `renesans/security` добавляет CSP/nonce, HSTS и Permissions
  Policy; `TrustedProxies`/`ClientIpResolver` используются rate-limit и access log; парсеры
  покрываются детерминированными fuzz/conformance-тестами. HTTP/1.1 закрывает smuggling
  (`Transfer-Encoding` в HTTP/1.0 и TE+CL отклоняются, `Content-Length` сверяется с телом),
  HTTP/2 валидирует connection-specific/TE/Content-Length/pseudo-заголовки и логирует ошибки
  через опциональный PSR-3 logger, Router нормализует пути и ограничивает method-кэш. Дополнительно: CORS запрещает
  `allowedOrigins=['*']` с `allowCredentials=true` (`InvalidArgumentException`); OIDC требует HTTPS
  для issuer/endpoints (`allowedEndpointHosts`, `allowInsecureHttp` только для loopback/dev),
  оборачивает HTTP-клиент без редиректов с IP-фильтром `EndpointAddressPolicy` (global unicast),
  требует от произвольного PSR-18-клиента одновременно `NonRedirectingHttpClientInterface` и
  `AddressFilteringHttpClientInterface` (`withAddressFilter()`), отклоняет marker-only/`3xx` и
  перевалидирует discovery-кеш под текущие опции через `PolicyAwareDiscoveryCacheInterface`
  (отравленные записи удаляются); повторная обёртка OIDC-транспорта не ослабляет политику
  (только ужесточение `allowInsecureHttp`); WebSocket Hub fail-closed
  (`allowAnonymous: false`); webhooks привязывают `webhookId` к подписи, отклоняют редиректы/
  небезопасные PSR-18-клиенты и пиннят IP;
  общий SSRF-блоклист `Renesans\NetworkPolicy\IpAddressPolicy` (`renesans/network-policy`)
  используется `FetchUrlPolicy`/`EndpointAddressPolicy`/`SafeWebhookUrlPolicy`;
  PostgreSQL/MySQL/Redis/MongoDB включают TLS с проверкой для удалённых хостов; Qdrant/Manticore/S3
  требуют HTTPS по умолчанию; `ConfigCache` хранит JSON (`format: 2`) без `include`/`require`,
  отклоняет symlink/чужих владельцев/широкие права, требует `ext-posix` (без него fail-closed,
  явный небезопасный opt-in `allowInsecureMissingPosixFallback(true)`) и игнорирует старые
  PHP-кэши; `ReflectionCache`/OpenAPI-кэш пишутся
  `0700`/`0600` без исполнения/небезопасного `unserialize`; `LineFormatter` экранирует
  CR/LF/control-символы; password reset/email verification выполняют одинаковую последовательность
  операций хранилища для известных и неизвестных пользователей.
- **QUIC hardening.** TLS-клиент QUIC по умолчанию проверяет сертификат по системным CA с
  обязательным `serverName` (отключение — только явным `insecure: true`); `QuicServer` по
  умолчанию `requireRetry=true`, per-IP token-bucket
  (100 pps, burst 200), `maxConnections=1024`, `maxConnectionsPerPeer=8`, `maxIdleTimeout=30s`,
  отбрасывает короткие
  Initial и вызывает callbacks только после валидации; `QuicConnection` стартует с
  `addressValidated=false`, соблюдает 3× anti-amplification до валидации, проверяет допустимые
  frame types по encryption level (`PROTOCOL_VIOLATION`), ограничивает входящие стримы
  локальными `initial_max_streams_*`, enforced idle timeout/PTO limit (закрытие `NO_VIABLE_PATH`),
  поддерживает coalesced-датаграммы и PN>2³², доставляет application callbacks только
  после handshake/валидации 0-RTT; HTTP/3 `onRequest` — только после ready, при этом
  аутентифицированные 0-RTT потоки принимаются (`isEarlyDataAuthenticated()`), а pre-auth
  Initial/Handshake — нет. `FetchUrlPolicy` на общем `Renesans\NetworkPolicy\IpAddressPolicy`
  пропускает только HTTPS и global unicast (IPv4
  special-purpose ranges и IPv6 вне `2000::/3`, IPv4-mapped/translated, NAT64, 6to4, Teredo,
  ULA/link-local/site-local/multicast блокируются; все A/AAAA проверяются, IP пиннится). Для
  0-RTT в multi-worker используйте `ServerTicketStore::forMultiWorker()`/`requireSharedReplayCache`.

## Дисциплина зависимостей пакетов

Манифесты `packages/*/composer.json` проверяются автоматически скриптом
[`scripts/check-package-dependencies.php`](https://github.com/ivlev-dev/renesans/blob/main/scripts/check-package-dependencies.php)
(`composer deps:check`, `make deps-check`, CI job `composer-validate`):

- каждый `use Renesans\...`, FQCN и строковая ссылка на класс в `packages/<pkg>/src` должен
  ссылаться на пакет из `require` (кроме самого пакета); опциональные/динамические ссылки
  перечислены в allowlist скрипта с обоснованием и продублированы в `suggest` манифеста;
- для критичных расширений (`pcntl`, `posix`, `inotify`, `openssl`, `sodium`, `mbstring`, `dom`,
  `libxml`, `xml`, `sqlite3`, `fileinfo`) использование в `src` требует `ext-*` в `require` либо
  в `suggest` + guard (`function_exists`/`defined`/`class_exists`/`extension_loaded`);
- в графе `require` между пакетами не должно быть прямых циклов;
- новые зависимости пакетов на прикладной слой (`renesans/application`, `renesans/console`)
  запрещены. **Baseline слоёв пуст** (`layerBaseline = []`): ServiceProvider'ы, `ConsoleKernel`,
  команды и `about`/`route:list`/`make:*` вынесены в единственный интеграционный пакет
  `renesans/application-bindings`, которому разрешено зависеть от `application`/`console`;
- `renesans/redis` объявлен через `suggest` в 16 пакетах (Redis-адаптеры опциональны и
  проверяются guard'ами); `renesans/security` и `renesans/rate-limit` развязаны; `renesans/runtime`
  не зависит от HTTP/TCP-серверов (адаптеры `Renesans\Application\Runtime\*` живут в
  `renesans/application`);
- `renesans/testing` не требует `phpunit/phpunit` в runtime; PHPUnit-хелперы вынесены в
  `renesans/testing-phpunit`; `console`/`application` не требуют `ext-pcntl`, а `event-loop`
  использует его опционально (`suggest`).

Текущие известные нарушения слоёв (baseline): **отсутствуют** (`layerBaseline = []` в
`scripts/check-package-dependencies.php`); скрипт проверяет граф `require`, allowlist/suggest,
расширения, тестовые импорты против `require`/`require-dev` и слои; `renesans/application-bindings`
— единственное явное исключение как интеграционный слой. Пакеты не публикуются отдельно:
подключение идёт через path-репозиторий или git-тег монорепозитория (см. `docs/reference/packages.md`).
Гигиена исходников (`packages/*/src`: пустой `catch`/`@` только с обоснованием, `eval` только по
allowlist, `unserialize` с `allowed_classes`; временных allowlist для `catch`/`@` нет) проверяется
`scripts/check-code-hygiene.php` в CI job `static-analysis`. PHPStan level 8 без baseline
охватывает `packages/*/tests` наравне с `src`.

## Границы пакетов и контракт исключений

- Размер пакетов (`packages/*/src`: PHP-файлы, LOC, объявленные типы) контролируется
  [`scripts/check-package-size.php`](https://github.com/ivlev-dev/renesans/blob/main/scripts/check-package-size.php)
  (`make size-check`, CI job `static-analysis`): дефолтные лимиты 45 файлов / 6500 LOC /
  45 типов, для существующих крупных пакетов (`quic`, `application-bindings`, `http-core`,
  `orm`, `oauth2-server` и др.) — явные baseline-лимиты с запасом на рост; превышение даёт
  `exit 1`, при достижении 90% лимита выводится предупреждение о старте декомпозиции.
  Поэтапный план безопасного выделения подпакетов из `quic` (TLS/X.509, QUIC-core, HTTP/3,
  WebTransport) и `application-bindings` с BC-алиасами и namespace-преемственностью
  `Renesans\Quic\...` — в [ADR о границах пакетов](package-decomposition.md).
- Контракт HTTP-исключений: новые доменные исключения реализуют
  `Renesans\Http\Message\HttpExceptionInterface` (`getStatusCode()` в диапазоне 400–599,
  клиенто-безопасные сообщение и заголовки) либо маппятся через allowlist FQCN в
  `ExceptionMapper`; legacy `method_exists(getStatusCode)` и allowlist существующих
  доменных исключений (`validation`, `serializer`, `auth`, `auth-contracts`, `orm`) —
  BC-fallback. Правила добавления, порядок маппинга и санитайзинг описаны в
  [ADR о контракте исключений](exception-contract.md).

## Внутренняя декомпозиция и производительность (публичный API сохранён)

Внутренние рефакторинги без изменения публичных контрактов (LOC до→после):

| Класс | LOC | Класс | LOC |
|-------|-----|-------|-----|
| `QuicConnection` | 3581→1785 | `Http3Connection` | 2236→1777 |
| `Http2WebTransportSession` | 2075→1134 | `HttpServer` | 1169→290 |
| DI `Container` | 1920→551 | `HttpKernel` | 1190→185 |
| `EntityManager` | 2349→1108 | `UnitOfWork` | 1935→708 |
| skeleton `AppServiceProvider` | 700→163 | `S3Filesystem` | 1107→377 |
| `Denormalizer` | 1168→47 | `SchemaGenerator` | 1657→128 |
| `MetadataFactory` | 1470→807 | `XmlMappingLoader` | 958→119 |
| `RateLimitServiceProvider` | 1470→31 | `ObservabilityServiceProvider` | 1335→36 |
| `MailerServiceProvider` | 1156→72 | `FeaturesServiceProvider` | 705→59 |

Провайдеры RateLimit/Observability/Mailer/Features декомпозированы на 28 внутренних helper-классов
(`Internal\*`: 7/9/6/6 соответственно), публичные FQCN сохранены.

Длинные методы также разбиты на внутренние шаги: `OperationGenerator::buildOperation` 365→95,
`RequestObjectValidator::validate` 232→44, `ResponseSerializer::send` 217→110,
`PacketCipher::open` 232→77, `EventLoop::tick` 257→82; дополнительно декомпозированы 15 методов
>150 строк/CC ≥ 40 (включая `HttpClient`, `QPackDecoder`, `CertificateValidator`,
`JsonStreamDecoder`, `DpopProof`, `RedisOptions` и др.). Общий HTTP/2 connection-слой вынесен в
`Renesans\Http2\Connection\*` (используется сервером, клиентом и WebTransport over HTTP/2);
внутренние классы разнесены по quic/http/openapi/serializer/filesystem/orph, публичные FQCN и
контракты сохранены, BC-алиасы не дублируются в API reference.

Горячий путь оптимизирован без изменения API: ограниченный кэш и нативная таблица HPACK Huffman
(повторные декодирования 81.9→0.43 µs, уникальные 576B 82.3→44.9 µs), индекс динамических
маршрутов `Router` (11.1→5.1 µs; для малых таблиц сохранён линейный поиск), кэш решений CORS
preflight (10.6→5.0 µs), кэш разбора CSP (5.13→0.72 µs), переиспользование времени запроса и
`writeAt`/`readAt` в сессиях (~6–8%), буферизация небольших non-seekable загрузок (59.6→30.1 µs)
и сокращение аллокаций `TimerQueue` (−4 MB peak).
