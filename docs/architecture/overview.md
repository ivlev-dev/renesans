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
| Транспорт и протоколы | `server`, `http-message`, `http2`, `http`, `http-client`, `websocket`, `dns` | TCP/TLS, PSR-7/17, HTTP/2 framing/HPACK, HTTP-сервер и клиент, WebSocket, DNS |
| Хранилища | `database`, `database-postgres`, `database-mysql`, `database-sqlite`, `mongodb`, `mongodb-odm`, `redis`, `cache`, `migrations` | Пул соединений, драйверы БД, ORM/ODM, Redis-клиент, PSR-6/16, миграции |
| Прикладные сервисы | `http-client`-базированные `qdrant`, `manticore`, `mailer`, `filesystem`, `scheduler`, `queue`, `events`, `state-machine`, `validation`, `serializer`, `translation`, `features`, `encryption` | Поиск, почта, файлы, планировщик/очереди, события, валидация, сериализация, i18n, флаги, шифрование |
| Безопасность и auth | `password`, `jwt`, `cookie`, `session`, `csrf`, `auth`, `auth-storage`, `oauth2-server`, `oauth2-client`, `oidc`, `webauthn`, `two-factor`, `rate-limit`, `security` | Пароли, JWT, cookies/сессии/CSRF, guards/Gate/API-токены, OAuth2/OIDC, passkeys, 2FA, лимиты, security-заголовки |
| Прочее | `webdav`, `dev-server`, `runtime`, `testing`, `observability`, `openapi` | WebDAV Class 2, dev-супервизор, production process manager, тестовые хелперы, метрики/трассировка/health, OpenAPI |

Полная таблица с namespace и ссылками на README — в [справочнике пакетов](../reference/packages.md).
У всех 58 пакетов есть собственный `README.md` с примерами и описанием публичного API; справочник
пакетов и эта страница синхронизированы с актуальным составом `packages/*`.

Сквозные возможности поверх пакетов: `renesans/observability` (health/readiness, Prometheus,
W3C tracing/OTLP, access log), `renesans/openapi` (генерация OpenAPI 3.1 из `Router`/DTO),
`renesans/events`/`scheduler`/`queue` (фоновая обработка и cron), `renesans/mailer` (MIME/SMTP/DKIM),
`renesans/testing` (in-process `TestClient` и фейки) и `renesans/security` (заголовки, CSP, прокси).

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
  `Future`, `withScope()` освобождает ресурсы после завершения запроса/задачи.
- **Только хеши секретов в хранилищах.** Пароли — Argon2id/bcrypt, OAuth2/API/remember/reset-токены —
  SHA-256, JWT проверяются криптографически и при необходимости отзываются.
- **Production-хранилища взаимозаменяемы.** Для сессий, кэша, rate-limit, OAuth2/OIDC, WebAuthn и 2FA
  есть in-memory (тесты), Redis и SQL (`renesans/auth-storage`) реализации с атомарными операциями.
- **Наблюдаемость и пороги.** `renesans/observability` даёт health/readiness, метрики Prometheus,
  W3C tracing с OTLP/HTTP и access log; `benchmarks/thresholds.json` фиксирует минимальные значения
  ключевых бенчмарков, а CI проверяет их на сохранённых и свежих quick-отчётах.
- **Безопасность по умолчанию.** `renesans/security` добавляет CSP/nonce, HSTS и Permissions
  Policy; `TrustedProxies`/`ClientIpResolver` используются rate-limit и access log; парсеры
  покрываются детерминированными fuzz/conformance-тестами.
