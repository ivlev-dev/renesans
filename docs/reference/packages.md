# Справочник пакетов

Актуальный список **60** пакетов по `packages/*/README.md` (все версии `0.1.0`, лицензия MIT).
Каждый пакет подключён в корневом `composer.json` через path-репозиторий `packages/*` и
содержит `src/`, `tests/`, `README.md` и `composer.json`. Сгенерированный по исходникам
справочник публичных классов/методов/свойств/констант — в
[API Reference](api/index.md) (`php scripts/generate-api-reference.php`, `make docs-api`).

| Пакет | Namespace | Назначение | Документация |
|-------|-----------|------------|--------------|
| `renesans/application` | `Renesans\Application` | Каркас приложения: загрузка `.env`/конфигов, DI, провайдеры, `boot`/`shutdown`, `HttpKernel` (request scope, ошибки, события, полные опции сервера) | [README](../../packages/application/README.md) |
| `renesans/auth` | `Renesans\Auth` | AuthManager/GuardRegistry/кастомные guard'ы, пользователи, PasswordAuthenticator, Session/JWT/API guards, remember-me, Gate/политики, RBAC (in-memory и БД), audit log, middleware, password reset, email verification, API-токены, passkeys | [README](../../packages/auth/README.md) |
| `renesans/auth-storage` | `Renesans\AuthStorage` | SQL-схема и хранилища OAuth2/OIDC/WebAuthn/2FA/rate-limit/remember/API/password-reset/email-verification токенов (SQLite, PostgreSQL, MySQL) | [README](../../packages/auth-storage/README.md) |
| `renesans/cache` | `Renesans\Cache` | PSR-6/PSR-16 кэш: Memory/File/Redis stores, безопасная сериализация с allowlist, батчи, `TagAwareCacheItemPool`, single-flight `getOrSet()`, `CacheServiceProvider` | [README](../../packages/cache/README.md) |
| `renesans/config` | `Renesans\Config` | Конфигурация с dot-нотацией, `Env`, `Dotenv`, `ConfigCache` (`config:cache`/`config:clear`) | [README](../../packages/config/README.md) |
| `renesans/console` | `Renesans\Console` | Команды, аргументы/опции, ANSI-вывод, таблицы, прогресс-бар, интерактивный ввод, `ConsoleKernel`; `about`, `route:list`, `make:*` | [README](../../packages/console/README.md) |
| `renesans/cookie` | `Renesans\Cookie` | `Cookie`, formatter/parser, `CookieJar`, `CookieMiddleware`, HMAC-подпись `CookieSigner` с ротацией | [README](../../packages/cookie/README.md) |
| `renesans/coroutine` | `Renesans\Coroutine` | Fiber-корутины: `async`/`go`/`await`, `Future`/`Deferred`, каналы, мьютексы, `TaskGroup`, отмена | [README](../../packages/coroutine/README.md) |
| `renesans/csrf` | `Renesans\Csrf` | PSR-15 CSRF-middleware на сессионном токене, `CsrfTokenManager`, исключения путей, `CsrfServiceProvider` | [README](../../packages/csrf/README.md) |
| `renesans/database` | `Renesans\Database` | DBAL-ядро, `ConnectionPool` (per-coroutine `lastInsertId`), `Result`, компилятор параметров, исключения | [README](../../packages/database/README.md) |
| `renesans/database-mysql` | `Renesans\Database\Mysql` | Асинхронный драйвер MySQL: handshake v10, TLS (`sslmode`), prepared statements с LRU-кешем, транзакции | [README](../../packages/database-mysql/README.md) |
| `renesans/database-postgres` | `Renesans\Database\Postgres` | Асинхронный драйвер PostgreSQL: wire protocol v3, SCRAM/MD5, TLS (`sslmode=verify-*`), именованные prepared statements/LRU | [README](../../packages/database-postgres/README.md) |
| `renesans/database-sqlite` | `Renesans\Database\Sqlite` | Асинхронный SQLite-драйвер через worker-процесс на `ext-sqlite3`, без PDO | [README](../../packages/database-sqlite/README.md) |
| `renesans/dev-server` | `Renesans\DevServer` | Dev-супервизор с рекурсивным inotify, debounce, автоперезапуском и graceful stop | [README](../../packages/dev-server/README.md) |
| `renesans/di` | `Renesans\DI` | Корутино-безопасный PSR-11 контейнер: автовайринг, lifetime, async-фабрики, атрибуты, disposal, `isRegistered()` | [README](../../packages/di/README.md) |
| `renesans/dns` | `Renesans\Dns` | DNS wire-кодек и корутиновый UDP/TCP-клиент: EDNS0, TCP-fallback, TTL-кеш positive/negative, coalescing | [README](../../packages/dns/README.md) |
| `renesans/encryption` | `Renesans\Encryption` | AEAD XChaCha20-Poly1305, `KeyRing` с ротацией по `kid`, секреты (`EnvSecrets`/`JsonFileSecrets`/`CompositeSecrets`) | [README](../../packages/encryption/README.md) |
| `renesans/event-loop` | `Renesans\EventLoop` | Event loop на нативном Polling API PHP 8.6: таймеры, потоки, сигналы, `queue`/`defer`, банч-лимиты | [README](../../packages/event-loop/README.md) |
| `renesans/events` | `Renesans\Events` | PSR-14-совместимый диспетчер: приоритеты, wildcard, подписчики, async-доставка, `EventServiceProvider` | [README](../../packages/events/README.md) |
| `renesans/features` | `Renesans\Features` | Feature flags: allow/deny, rollout, варианты; хранилища Array/Memory/JsonFile/Redis/Database, аудит мутаций, `FeaturesServiceProvider` | [README](../../packages/features/README.md) |
| `renesans/filesystem` | `Renesans\Filesystem` | Файловые абстракции, Local/S3/MinIO, AWS SigV4, подписанные URL, `UploadManager`, `FilesystemServiceProvider` | [README](../../packages/filesystem/README.md) |
| `renesans/http` | `Renesans\Http` | HTTP/1.1 и HTTP/2 сервер: PSR-15, Router (группы/имена/контроллеры), CORS, multipart, Problem Details, версионирование, статика, сжатие, response cache (LRU/Redis), TLS/ALPN, streaming, push, maintenance mode, dev error renderer, upgrade через middleware | [README](../../packages/http/README.md) |
| `renesans/http-client` | `Renesans\Http\Client` | PSR-18 HTTP/1.1 и HTTP/2-клиент: ALPN/h2c/push, пул, лимиты активных соединений, idle-sweep, асинхронный DNS, редиректы, сжатие, streaming | [README](../../packages/http-client/README.md) |
| `renesans/http-message` | `Renesans\Http\Message` | Реализация PSR-7/PSR-17 (`Request`, `ServerRequest`, `Response`, `Uri`, `Stream`, `UploadedFile`), запрет CRLF/управляющих символов в reason-phrase | [README](../../packages/http-message/README.md) |
| `renesans/http2` | `Renesans\Http2` | HTTP/2 wire-кодек: инкрементальный `FrameParser`, HPACK/Huffman, служебные кадры, валидация заголовков | [README](../../packages/http2/README.md) |
| `renesans/jwt` | `Renesans\Jwt` | JWT/JWS (RFC 7515/7519): HS/RS/ES/EdDSA, `KeySet`, JWKS, обязательный `exp`, минимальная длина HMAC, revocation | [README](../../packages/jwt/README.md) |
| `renesans/logger` | `Renesans\Logger` | PSR-3 логгер: каналы, интерполяция с маскированием секретов, formatter, stream handlers, `LoggerServiceProvider` | [README](../../packages/logger/README.md) |
| `renesans/mailer` | `Renesans\Mailer` | MIME-письма, SMTP с TLS/AUTH, DKIM, тестовые транспорты, шаблоны писем (`String`/`PhpFile`), уведомления и каналы (`mail`/`memory`/`database`), `MailerServiceProvider` | [README](../../packages/mailer/README.md) |
| `renesans/manticore` | `Renesans\Manticore` | Клиент Manticore Search HTTP API поверх `renesans/http-client` | [README](../../packages/manticore/README.md) |
| `renesans/migrations` | `Renesans\Migrations` | Миграции: `migrate`, `fresh/reset/refresh/install`, rollback/status/diff/dry-run, сиды (`db:seed`/`migrate:seed`/`make:seeder`), блокировки, `MigrationServiceProvider` | [README](../../packages/migrations/README.md) |
| `renesans/mongodb` | `Renesans\MongoDb` | Асинхронный MongoDB-драйвер без ext-mongodb: BSON, OP_MSG, SCRAM-SHA-256, TLS, CRUD, курсоры | [README](../../packages/mongodb/README.md) |
| `renesans/mongodb-odm` | `Renesans\MongoDb\Odm` | ODM: атрибуты `Document`/`Id`/`Field`/`Reference`, `DocumentManager`, identity map, flush/changeset | [README](../../packages/mongodb-odm/README.md) |
| `renesans/oauth2-client` | `Renesans\OAuth2\Client` | PSR-18 OAuth2-клиент: authorization code + PKCE/state, refresh с ротацией, client credentials, revoke/introspect | [README](../../packages/oauth2-client/README.md) |
| `renesans/oauth2-server` | `Renesans\OAuth2\Server` | OAuth2 authorization server: code+PKCE (S256 по умолчанию), refresh rotation, client credentials, device grant, PAR, DPoP, DPoP/JAR/JARM, revocation, introspection, Bearer middleware, discovery | [README](../../packages/oauth2-server/README.md) |
| `renesans/observability` | `Renesans\Observability` | Health/readiness, метрики Prometheus, W3C tracing/OTLP, access log, инструментация БД/Redis/очередей/HTTP-клиента, dev-профайлер/debug toolbar, `ObservabilityServiceProvider` | [README](../../packages/observability/README.md) |
| `renesans/oidc` | `Renesans\Oidc` | OpenID Connect: relying party (`OidcClient`, discovery/JWKS/ID Token/UserInfo/refresh/end-session) и provider (`OidcProvider`), фильтрация claims по scope | [README](../../packages/oidc/README.md) |
| `renesans/openapi` | `Renesans\OpenApi` | Генерация OpenAPI 3.1 из маршрутов/DTO/атрибутов, `OpenApiValidator`, Swagger UI, runtime-валидация запросов/ответов (`OpenApiRequestValidator`/`OpenApiValidationMiddleware`) | [README](../../packages/openapi/README.md) |
| `renesans/orm` | `Renesans\Orm` | DataMapper ORM: атрибуты/XML, `#[Embedded]`, батч-загрузка N+1, multi-row INSERT, QueryBuilder SELECT/UPDATE/DELETE, критерии, пагинация, репозитории, soft delete, `OrmServiceProvider` | [README](../../packages/orm/README.md) |
| `renesans/password` | `Renesans\Password` | Argon2id/bcrypt хеширование, `PasswordPolicy`, rehash, dummy-проверка | [README](../../packages/password/README.md) |
| `renesans/qdrant` | `Renesans\Qdrant` | Клиент Qdrant поверх `renesans/http-client`: коллекции, точки, поиск, scroll, payload | [README](../../packages/qdrant/README.md) |
| `renesans/queue` | `Renesans\Queue` | Очереди: InMemory/Redis/Database драйверы, `Worker` (retry/backoff/visibility/DLQ/graceful stop), `QueueServiceProvider`, CLI `queue:work/failed/retry/flush` | [README](../../packages/queue/README.md) |
| `renesans/quic` | `Renesans\Quic` | QUIC v1 connection через UDP, TLS 1.3 1-RTT, HTTP/3 (QPACK dynamic/Huffman, GOAWAY/cancel), WebTransport-h3 draft-17 и WebTransport over HTTP/2 draft-16 (`Http2WebTransportAdapter`, `Http2WebTransportServer`, capsules на одном CONNECT stream) | [README](../../packages/quic/README.md) |
| `renesans/rate-limit` | `Renesans\RateLimit` | Fixed/Sliding/TokenBucket, InMemory (TTL/LRU/O(1)) / Redis (`EVALSHA`) / SQL хранилища, PSR-15 middleware, корректный `X-Forwarded-For`, `RateLimitServiceProvider` | [README](../../packages/rate-limit/README.md) |
| `renesans/redis` | `Renesans\Redis` | Корутиновый RESP2/RESP3-клиент: пул, pipeline, MULTI/EXEC, pub/sub, Lua, инкрементальный декодер и лимит ответа, TLS, ACL/AUTH | [README](../../packages/redis/README.md) |
| `renesans/reflection` | `Renesans\Reflection` | `ReflectionCache` и метаданные классов/методов/свойств/параметров/атрибутов, безопасный `ValueCodec` | [README](../../packages/reflection/README.md) |
| `renesans/runtime` | `Renesans\Runtime` | Production process manager: воркеры, graceful shutdown, rolling reload, memory limit, TLS reload | [README](../../packages/runtime/README.md) |
| `renesans/scheduler` | `Renesans\Scheduler` | Планировщик cron (5 полей, таймзоны/DST), `runDue()`, `work()` (сон до due-минуты), `withoutOverlapping`, InMemory/Redis stores, `SchedulerServiceProvider`, CLI `schedule:run/work/list` | [README](../../packages/scheduler/README.md) |
| `renesans/security` | `Renesans\Security` | Security headers/CSP/Permissions Policy/HSTS, `TrustedProxies`/`ClientIpResolver`, `SecurityServiceProvider`, fuzz/conformance-хелперы | [README](../../packages/security/README.md) |
| `renesans/serializer` | `Renesans\Serializer` | Типизированная сериализация JSON/XML, атрибуты, `RequestMapper`, потоковые декодеры NDJSON/JSON/XML | [README](../../packages/serializer/README.md) |
| `renesans/server` | `Renesans\Server` | Корутиновый TCP/TLS-сервер: `TcpServer`, `Connection`, `ServerOptions`, `TlsOptions`, ALPN, таймауты | [README](../../packages/server/README.md) |
| `renesans/session` | `Renesans\Session` | Сессии: `SessionManager`/`Session`, TTL/idle/absolute, flash, запись только при изменениях + `SessionStoreTouchInterface`, InMemory/File/Redis stores, `SessionServiceProvider` | [README](../../packages/session/README.md) |
| `renesans/state-machine` | `Renesans\StateMachine` | Графовая событийная FSM с корутиновыми guard/action/onEnter/onExit, очередью событий, экспортом в Mermaid/DOT | [README](../../packages/state-machine/README.md) |
| `renesans/translation` | `Renesans\Translation` | Переводы: каталоги Array/JSON/PHP/БД, fallback, плейсхолдеры, склонения, `LocaleMiddleware` с coroutine-safe локалью, `ValidationTranslator` | [README](../../packages/translation/README.md) |
| `renesans/two-factor` | `Renesans\TwoFactor` | TOTP/HOTP, Base32, provisioning URI, recovery-коды, replay-защита, challenge-flow с AuthManager, аудит | [README](../../packages/two-factor/README.md) |
| `renesans/validation` | `Renesans\Validation` | Валидация по атрибутам: `Required`/`Length`/`Range`/`Email`/`Regex`/`Each`/`Valid`/группы, `Confirmed`/`Same`/`Different`/`RequiredIf`/`Nullable`/`In`/`NotIn`, `Exists`/`Unique` через `DatabasePresenceChecker`, файловые правила, переводы, `ValidationFactory` | [README](../../packages/validation/README.md) |
| `renesans/webauthn` | `Renesans\WebAuthn` | WebAuthn/FIDO2/passkeys: CBOR/COSE, регистрация/аутентификация, attestation, stores, clone detection | [README](../../packages/webauthn/README.md) |
| `renesans/webdav` | `Renesans\WebDav` | WebDAV Class 2: `DavServer`, PSR-15, методы RFC 4918, подключаемые backend/property/lock хранилища | [README](../../packages/webdav/README.md) |
| `renesans/webhooks` | `Renesans\Webhooks` | Исходящие вебхуки: `WebhookEndpoint`/stores, HMAC-SHA256 `WebhookSigner` и `WebhookConsumerVerifier`, `SafeWebhookUrlPolicy` (SSRF), доставка с backoff/DLQ (`WebhookDeliveryStoreInterface`), очередь/job, `WebhookEventBridge`, `WebhooksServiceProvider` | [README](../../packages/webhooks/README.md) |
| `renesans/websocket` | `Renesans\WebSocket` | WebSocket-сервер/клиент RFC 6455 (`ws`/`wss`, TLS, Origin/аутентификация до `101`), hub комнат/presence/broadcast, pub/sub-мост, `WebSocketServiceProvider` | [README](../../packages/websocket/README.md) |
| `renesans/testing` | `Renesans\Testing` | Тестовые хелперы и фейки: `TestClient`/`TestResponse`, `AuthTestKit`, `SessionTestHelper`, `MailerTester`/`FakeMailer`, `FakeHttpClient`, `TestClock`, `JwtTestHelper`, `ResponseAssertions`, `Factory<T>`/`Fake`/`FactoryRegistry` | [README](../../packages/testing/README.md) |

## Правила использования

- Подключайте пакеты через Composer (`composer require renesans/<name>`); в монорепозитории
  path-репозитории уже настроены (версии `0.1.0` заданы `repositories.options.versions`).
- Все пакеты используют `declare(strict_types=1)`, ориентируются на PSR-12 (PHP-CS-Fixer:
  `.php-cs-fixer.dist.php`, `composer cs`) и проверяются PHPStan level 8.
- Публичные API описаны в `packages/<name>/README.md`; примеры и граничные случаи — в
  `packages/<name>/tests/`. Сгенерированный API Reference обновляется `make docs-api`.
- Зависимости пакетов проверяются `composer deps:check` (импорты `Renesans\...` ⊆
  `require`/`suggest`, расширения, циклы, запрет новых связей на `application`/`console`);
  существующие связи с `application`/`console` перечислены в baseline скрипта.
- Сквозные гайды — в [`docs/guides/`](../guides/http-api.md), архитектура — в
  [`docs/architecture/overview.md`](../architecture/overview.md), команды — в
  [`commands.md`](commands.md).
