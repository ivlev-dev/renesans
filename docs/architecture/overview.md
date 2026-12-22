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
    App["Application, Console, Skeleton"] --> Http["HTTP/1.1 + HTTP/2 Server, Router, Middleware"]
    App --> Auth["Auth, OAuth2, OIDC, WebAuthn, TwoFactor, RateLimit"]
    App --> Data["ORM, Migrations, Cache, Session, Queue"]
    Http --> Server["TcpServer, TLS, ALPN"]
    Http --> Message["PSR-7/PSR-17 http-message"]
    Http --> Http2["HTTP/2 Frames + HPACK"]
    Http --> Ws["WebSocket"]
    Auth --> Storage["Redis, SQL AuthStorage, AuthStorage Schema"]
    Auth --> Crypto["Password, JWT, Encryption, Cookie"]
    Data --> DB["Database Core + Postgres/MySQL/SQLite/Mongo"]
    Data --> Redis["Redis RESP3 Client"]
    Server --> Loop["EventLoop"]
    Loop --> Poll["Native Polling API"]
    DB --> Loop
    Redis --> Loop
    Auth --> Crypto
    Auth --> Session["Session + CSRF + Cookie"]
    App --> DI["DI Container + Config + Logger"]
    Ws --> Http
```

Направление зависимостей — от прикладных пакетов к транспорту, данным и рантайму. Пакеты не
содержат циклических зависимостей: например, `renesans/http` не знает о `renesans/auth`, а
`renesans/rate-limit` читает `AuthContext` только по строке класса-атрибута.

## Пакеты по зонам ответственности

| Зона | Пакеты | Назначение |
|------|--------|------------|
| Рантайм | `event-loop`, `coroutine`, `reflection` | Event loop на Polling API, корутины/Future/каналы, кэш рефлексии |
| Каркас | `config`, `di`, `application`, `console`, `logger` | Конфигурация/`.env`, PSR-11 DI, жизненный цикл приложения, CLI, PSR-3 |
| Транспорт и протоколы | `server`, `http-message`, `http2`, `http`, `http-client`, `websocket`, `quic`, `webhooks`, `dns` | TCP/TLS и UDP, PSR-7/17, HTTP/2 framing/HPACK, HTTP-сервер и клиент, WebSocket, QUIC-кодек и packet protection, исходящие вебхуки, DNS |
| Хранилища | `database`, `database-postgres`, `database-mysql`, `database-sqlite`, `mongodb`, `mongodb-odm`, `redis`, `cache`, `migrations` | Пул соединений, драйверы БД, ORM/ODM, Redis-клиент, PSR-6/16, миграции |
| Прикладные сервисы | `http-client`-базированные `qdrant`, `manticore`, `mailer`, `filesystem`, `scheduler`, `queue`, `events`, `state-machine`, `validation`, `serializer`, `translation`, `features`, `encryption` | Поиск, почта, файлы, планировщик/очереди, события, валидация, сериализация, i18n, флаги, шифрование |
| Безопасность и auth | `password`, `jwt`, `cookie`, `session`, `csrf`, `auth`, `auth-storage`, `oauth2-server`, `oauth2-client`, `oidc`, `webauthn`, `two-factor`, `rate-limit`, `security` | Пароли, JWT, cookies/сессии/CSRF, guards/Gate/API-токены, OAuth2/OIDC, passkeys, 2FA, лимиты, security-заголовки |
| Прочее | `webdav`, `dev-server`, `runtime`, `testing`, `observability`, `openapi`, `webhooks` | WebDAV Class 2, dev-супервизор, production process manager, тестовые хелперы/фабрики, метрики/трассировка/health/профайлер, OpenAPI 3.1, вебхуки |

Полная таблица с namespace и ссылками на README — в [справочнике пакетов](../reference/packages.md).
У всех 60 пакетов есть собственный `README.md` с примерами и описанием публичного API; справочник
пакетов и эта страница синхронизированы с актуальным составом `packages/*`.

Сквозные возможности поверх пакетов: `renesans/observability` (health/readiness, Prometheus,
W3C tracing/OTLP, access log, `InstrumentedConnection`/`InstrumentedQueueDriver`/
`InstrumentedHttpClient`/`InstrumentedRedisClient`, dev-профайлер и debug toolbar),
`renesans/openapi` (генерация OpenAPI 3.1 из `Router`/DTO, runtime-валидация запросов/ответов),
`renesans/http` (Router с группами/именами, CORS, multipart, Problem Details, версионирование,
upgrade через middleware, maintenance mode), `renesans/events`/`scheduler`/`queue` (PSR-14,
lifecycle-события, фоновая обработка и cron), `renesans/mailer` (MIME/SMTP/DKIM, шаблоны писем и
уведомления), `renesans/webhooks` (подписи, SSRF-политика, ретраи/DLQ), `renesans/auth` (реестр
guard'ов, RBAC in-memory/БД, audit log), `renesans/features` (feature flags с Redis/БД
хранилищами), `renesans/webdav`, `renesans/testing` (in-process `TestClient`, фабрики/фейки) и
`renesans/security` (заголовки, CSP, прокси).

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
- **Только хеши секретов в хранилищах.** Пароли — Argon2id/bcrypt, OAuth2/API/remember/reset-токены —
  SHA-256, JWT проверяются криптографически и при необходимости отзываются.
- **Production-хранилища взаимозаменяемы.** Для сессий, кэша, rate-limit, OAuth2/OIDC, WebAuthn и 2FA
  есть in-memory (тесты), Redis и SQL (`renesans/auth-storage`) реализации с атомарными операциями.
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
  и TTL-кэш отзыва; поддержан 0-RTT с подключаемым replay cache и учётом в congestion/loss,
  Retry/Stateless Reset hardening, метриками `QuicMetrics` и UDP-тестом миграции 4-tuple.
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
  покрываются детерминированными fuzz/conformance-тестами.

## Дисциплина зависимостей пакетов

Манифесты `packages/*/composer.json` проверяются автоматически скриптом
[`scripts/check-package-dependencies.php`](../../scripts/check-package-dependencies.php)
(`composer deps:check`, `make deps-check`, CI job `composer-validate`):

- каждый `use Renesans\...`, FQCN и строковая ссылка на класс в `packages/<pkg>/src` должен
  ссылаться на пакет из `require` (кроме самого пакета); опциональные/динамические ссылки
  перечислены в allowlist скрипта с обоснованием и продублированы в `suggest` манифеста;
- для критичных расширений (`pcntl`, `posix`, `inotify`, `openssl`, `sodium`, `mbstring`, `dom`,
  `libxml`, `xml`, `sqlite3`, `fileinfo`) использование в `src` требует `ext-*` в `require` либо
  в `suggest` + guard (`function_exists`/`defined`/`class_exists`/`extension_loaded`);
- в графе `require` между пакетами не должно быть прямых циклов;
- новые зависимости пакетов на прикладной слой (`renesans/application`, `renesans/console`)
  запрещены: ServiceProvider/Command исторически живут внутри пакетов, поэтому существующие
  связи зафиксированы как baseline и выводятся как известные нарушения. Предложение по
  развязке — вынести провайдеры и команды в отдельный интеграционный пакет (например,
  `renesans/framework-integrations`) и оставить в библиотеках только предметные классы; это
  отдельная задача, baseline не даёт появиться новым связям.

Текущие известные нарушения слоёв (baseline): `cache`, `console`, `logger`, `migrations`,
`orm`, `queue`, `scheduler`, `testing` зависят от `application` и/или `console`.

`renesans/testing` осознанно держит `phpunit/phpunit` в `require`: assertion-хелперы и
`TestResponse`/`ResponseAssertions` используют PHPUnit API в рантайме, а не только в тестах
самого пакета.
