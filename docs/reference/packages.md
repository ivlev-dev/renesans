# Справочник пакетов

Актуальный список **76** пакетов по `packages/*/README.md` (все версии `0.1.0`, лицензия MIT).
Каждый пакет подключён в корневом `composer.json` через path-репозиторий `packages/*` и
содержит `README.md` и `composer.json`; у 75 пакетов есть `src/`, а `renesans/http` — метапакет
совместимости без исходников (устанавливает `http-core` и `http-server`). Тесты лежат в
`packages/*/tests` (часть наборов выделенных пакетов остаётся в родительских пакетах, например
HTTP-тесты — в `packages/http/tests`). Сгенерированный
по исходникам справочник публичных классов/методов/свойств/констант — в
[API Reference](api/index.md) (`php scripts/generate-api-reference.php`, `make docs-api`);
страницы API формируются для 75 пакетов с `src/`.

| Пакет | Namespace | Назначение | Документация |
|-------|-----------|------------|--------------|
| `renesans/application` | `Renesans\Application` | Каркас приложения: `.env`/конфиги, DI, `boot`/`shutdown`, `HttpKernel` (request scope, ошибки, события, полные опции сервера), адаптеры Runtime `Renesans\Application\Runtime\HttpServerWorker`/`TcpServerWorker`; `ext-pcntl` опционален | [README](../../packages/application/README.md) |
| `renesans/application-bindings` | `Renesans\Bindings` | Единственный интеграционный слой: 20 ServiceProvider'ов (cache/logger/migrations/orm/queue/scheduler/csrf/events/features/filesystem/mailer/observability/rate-limit/security/session/webhooks/websocket), BC-алиасы старых FQCN всех перенесённых ServiceProvider'ов (`autoload.files`), `Renesans\Bindings\Console\ConsoleKernel`, `about`/`route:list`/`make:*` и команды migrations/orm/queue/scheduler | [README](../../packages/application-bindings/README.md) |
| `renesans/auth` | `Renesans\Auth` | AuthManager/GuardRegistry/кастомные guard'ы, пользователи, PasswordAuthenticator, Session/JWT/API guards, remember-me (атомарный consume/reuse detection), middleware, password reset/email verification (anti-enumeration), API-токены; Gate/RBAC, contracts, audit и passkeys вынесены в `auth-rbac`/`auth-contracts`/`auth-audit`/`auth-passkeys` и подключаются транзитивно | [README](../../packages/auth/README.md) |
| `renesans/auth-audit` | `Renesans\Auth\Audit` | Аудит аутентификации: `AuditEvent`/`AuditAction`/`AuditOutcome`/`AuditTrail`, журналы InMemory/Callable/Psr/Null, `AuditQuery`, `SensitiveDataMasker` | [README](../../packages/auth-audit/README.md) |
| `renesans/auth-contracts` | `Renesans\Auth\Contracts` | Общие контракты auth-стека без циклов: `UserInterface`, `AuthException`, `AuthorizationException`; BC-алиасы старых FQCN `Renesans\Auth\*` | [README](../../packages/auth-contracts/README.md) |
| `renesans/auth-passkeys` | `Renesans\Auth\Passkeys` | Passkey/WebAuthn-вход для auth: `PasskeyLoginService`, `PasskeyAuthenticator`, `PasskeyAuthenticationResult`, `PasskeyException`; BC-алиасы старых `Renesans\Auth\Passkey*` | [README](../../packages/auth-passkeys/README.md) |
| `renesans/auth-rbac` | `Renesans\Auth\Rbac` | Авторизация и RBAC: `Gate` (BC-алиас `Renesans\Auth\Gate`), `AccessControl`, `AccessControlRegistryInterface`/`InMemory*`/`DatabaseAccessControlRegistry`, `RbacSqlExecutorInterface`/`ConnectionAccessControlExecutor`, `PermissionMatcher`, `RbacSchema`; зависит от `auth-contracts` и `auth-audit` | [README](../../packages/auth-rbac/README.md) |
| `renesans/auth-storage` | `Renesans\AuthStorage` | Ядро SQL-хранилищ: `AuthSchema` (все таблицы, включая `auth_remember_token_consumed`), `TableNames`, `Dialect`, `AbstractDatabaseStore`; доменные адаптеры вынесены в `auth-storage-*` | [README](../../packages/auth-storage/README.md) |
| `renesans/auth-storage-auth` | `Renesans\AuthStorage\Auth` | SQL-хранилища API-токенов, remember-me (tombstone reuse detection), password reset и email verification; BC-алиасы старых FQCN | [README](../../packages/auth-storage-auth/README.md) |
| `renesans/auth-storage-oauth2-client` | `Renesans\AuthStorage\OAuth2\Client` | SQL-хранилища authorization state и токенов OAuth2-клиента | [README](../../packages/auth-storage-oauth2-client/README.md) |
| `renesans/auth-storage-oauth2-server` | `Renesans\AuthStorage\OAuth2\Server` | SQL-хранилища OAuth2 server: клиенты, коды, access/refresh-токены (family/rotation) | [README](../../packages/auth-storage-oauth2-server/README.md) |
| `renesans/auth-storage-oidc` | `Renesans\AuthStorage\Oidc` | SQL-хранилища OIDC: authorization state, discovery cache, JWKS cache | [README](../../packages/auth-storage-oidc/README.md) |
| `renesans/auth-storage-rate-limit` | `Renesans\AuthStorage\RateLimit` | SQL-хранилище rate limit (`DatabaseRateLimitStore`, CAS) | [README](../../packages/auth-storage-rate-limit/README.md) |
| `renesans/auth-storage-two-factor` | `Renesans\AuthStorage\TwoFactor` | SQL-хранилища 2FA; TOTP-секреты шифруются callbacks `encrypt`/`decrypt` (AAD), без них fail-closed | [README](../../packages/auth-storage-two-factor/README.md) |
| `renesans/auth-storage-webauthn` | `Renesans\AuthStorage\WebAuthn` | SQL-хранилища WebAuthn: challenges и credentials | [README](../../packages/auth-storage-webauthn/README.md) |
| `renesans/cache` | `Renesans\Cache` | PSR-6/PSR-16 кэш: Memory/File/Redis stores, безопасная сериализация с allowlist, батчи, `TagAwareCacheItemPool`, single-flight `getOrSet()` | [README](../../packages/cache/README.md) |
| `renesans/config` | `Renesans\Config` | Конфигурация с dot-нотацией, `Env`, `Dotenv`, безопасный `ConfigCache`: JSON (`format: 2`) без исполнения PHP, строгие `0700`/`0600`/владелец/symlink, env-freshness, без сериализации объектов; требует `ext-posix` (`posix_geteuid()`), без него fail-closed; явный небезопасный opt-in `allowInsecureMissingPosixFallback(true)` (`getmyuid()`) | [README](../../packages/config/README.md) |
| `renesans/console` | `Renesans\Console` | Команды, аргументы/опции, ANSI-вывод, таблицы, прогресс-бар, интерактивный ввод; `ConsoleKernel` и Application-команды — в `application-bindings`; без `ext-pcntl` | [README](../../packages/console/README.md) |
| `renesans/cookie` | `Renesans\Cookie` | `Cookie`, formatter/parser, `CookieJar`, `CookieMiddleware`, HMAC-подпись `CookieSigner` с ротацией | [README](../../packages/cookie/README.md) |
| `renesans/coroutine` | `Renesans\Coroutine` | Fiber-корутины: `async`/`go`/`await`, `Future`/`Deferred`, каналы, мьютексы, `TaskGroup`, отмена | [README](../../packages/coroutine/README.md) |
| `renesans/csrf` | `Renesans\Csrf` | PSR-15 CSRF-middleware на сессионном токене, `CsrfTokenManager`, исключения путей | [README](../../packages/csrf/README.md) |
| `renesans/database` | `Renesans\Database` | DBAL-ядро, `ConnectionPool` (per-coroutine `lastInsertId`), `Result`, компилятор параметров, исключения | [README](../../packages/database/README.md) |
| `renesans/database-mysql` | `Renesans\Database\Mysql` | Асинхронный драйвер MySQL: handshake v10, TLS (`verify-full` для удалённых хостов), prepared statements с LRU-кешем | [README](../../packages/database-mysql/README.md) |
| `renesans/database-postgres` | `Renesans\Database\Postgres` | Асинхронный драйвер PostgreSQL: wire protocol v3, SCRAM/MD5, TLS (`verify-full` для удалённых хостов), именованные prepared statements/LRU | [README](../../packages/database-postgres/README.md) |
| `renesans/database-sqlite` | `Renesans\Database\Sqlite` | Асинхронный SQLite-драйвер через worker-процесс на `ext-sqlite3`, без PDO | [README](../../packages/database-sqlite/README.md) |
| `renesans/dev-server` | `Renesans\DevServer` | Dev-супервизор с рекурсивным inotify, debounce, автоперезапуском и graceful stop | [README](../../packages/dev-server/README.md) |
| `renesans/di` | `Renesans\DI` | Корутино-безопасный PSR-11 контейнер: автовайринг, lifetime, async-фабрики, атрибуты, disposal, `isRegistered()` | [README](../../packages/di/README.md) |
| `renesans/dns` | `Renesans\Dns` | DNS wire-кодек и корутиновый UDP/TCP-клиент: EDNS0, TCP-fallback, TTL-кеш positive/negative, coalescing | [README](../../packages/dns/README.md) |
| `renesans/encryption` | `Renesans\Encryption` | AEAD XChaCha20-Poly1305, `KeyRing` с ротацией по `kid`, секреты (`EnvSecrets`/`JsonFileSecrets`/`CompositeSecrets`) | [README](../../packages/encryption/README.md) |
| `renesans/event-loop` | `Renesans\EventLoop` | Event loop на нативном Polling API PHP 8.6: таймеры, потоки, сигналы (при наличии `ext-pcntl`), `queue`/`defer` | [README](../../packages/event-loop/README.md) |
| `renesans/events` | `Renesans\Events` | PSR-14-совместимый диспетчер: приоритеты, wildcard, подписчики, async-доставка | [README](../../packages/events/README.md) |
| `renesans/features` | `Renesans\Features` | Feature flags: allow/deny, rollout, варианты; хранилища Array/Memory/JsonFile/Redis/Database, аудит мутаций | [README](../../packages/features/README.md) |
| `renesans/filesystem` | `Renesans\Filesystem` | Файловые абстракции, Local/S3/MinIO, AWS SigV4, подписанные URL, `UploadManager`; S3 HTTPS по умолчанию | [README](../../packages/filesystem/README.md) |
| `renesans/http` | `Renesans\Http` | Метапакет совместимости (`type: metapackage`): устанавливает `http-core` + `http-server`, сохраняя прежний публичный API и namespace `Renesans\Http\`; тесты HTTP-слоя лежат в `packages/http/tests` | [README](../../packages/http/README.md) |
| `renesans/http-client` | `Renesans\Http\Client` | PSR-18 HTTP/1.1 и HTTP/2-клиент: ALPN/h2c/push, пул, лимиты активных соединений, idle-sweep, асинхронный DNS, `addressFilter` (IP pinning), редиректы, сжатие, streaming | [README](../../packages/http-client/README.md) |
| `renesans/http-core` | `Renesans\Http` | Протокольно-независимый прикладной HTTP-слой: `Router` (группы/имена/контроллеры), PSR-15 `MiddlewareDispatcher`, CORS (запрет wildcard+credentials), multipart, Problem Details, версионирование, статика, сжатие, response cache, serialization, события, maintenance mode, dev-рендереры; без зависимости от транспорта | [README](../../packages/http-core/README.md) |
| `renesans/http-message` | `Renesans\Http\Message` | Реализация PSR-7/PSR-17 (`Request`, `ServerRequest`, `Response`, `Uri`, `Stream`, `UploadedFile`), запрет CRLF/управляющих символов в reason-phrase | [README](../../packages/http-message/README.md) |
| `renesans/http-server` | `Renesans\Http` | Транспорт и сервер: `HttpServer`, `HttpServerOptions`, HTTP/1.1/HTTP/2, h2c, TLS/ALPN, доставка PSR-15 pipeline, `UpgradeContext`/`UpgradeHandlerInterface`, `PushRequest`, server push, `onWebTransport()`, TLS reload, graceful stop; зависит от `http-core` | [README](../../packages/http-server/README.md) |
| `renesans/http2` | `Renesans\Http2` | HTTP/2 wire-кодек: инкрементальный `FrameParser`, HPACK/Huffman, служебные кадры, валидация заголовков и общий connection-слой `Renesans\Http2\Connection\*` для сервера, клиента и WebTransport | [README](../../packages/http2/README.md) |
| `renesans/jwt` | `Renesans\Jwt` | JWT/JWS (RFC 7515/7519): HS/RS/ES/EdDSA, `KeySet`, JWKS, обязательный `exp`, pinned `alg`/`typ`, минимальная длина HMAC, revocation | [README](../../packages/jwt/README.md) |
| `renesans/logger` | `Renesans\Logger` | PSR-3 логгер: каналы, интерполяция с маскированием секретов, `LineFormatter` с экранированием CRLF/control-символов, stream handlers | [README](../../packages/logger/README.md) |
| `renesans/mailer` | `Renesans\Mailer` | MIME-письма, SMTP с TLS/AUTH, DKIM, тестовые транспорты, шаблоны писем (`String`/`PhpFile`), уведомления и каналы (`mail`/`memory`/`database`) | [README](../../packages/mailer/README.md) |
| `renesans/manticore` | `Renesans\Manticore` | Клиент Manticore Search HTTP API поверх `renesans/http-client`; HTTPS по умолчанию, `allowInsecureHttp` только явно | [README](../../packages/manticore/README.md) |
| `renesans/migrations` | `Renesans\Migrations` | Миграции: `migrate`, `fresh/reset/refresh/install`, rollback/status/diff/dry-run, сиды (`db:seed`/`migrate:seed`/`make:seeder`), блокировки, `Migrator`/`SchemaWiper` | [README](../../packages/migrations/README.md) |
| `renesans/mongodb` | `Renesans\MongoDb` | Асинхронный MongoDB-драйвер без ext-mongodb: BSON, OP_MSG, SCRAM-SHA-256, TLS (по умолчанию для удалённых хостов), CRUD, курсоры | [README](../../packages/mongodb/README.md) |
| `renesans/mongodb-odm` | `Renesans\MongoDb\Odm` | ODM: атрибуты `Document`/`Id`/`Field`/`Reference`, `DocumentManager`, identity map, flush/changeset | [README](../../packages/mongodb-odm/README.md) |
| `renesans/network-policy` | `Renesans\NetworkPolicy` | Общая SSRF/IP-политика `IpAddressPolicy` (только global unicast; IPv4/IPv6 special-purpose, IPv4-mapped/translated, NAT64, 6to4, Teredo, ULA/link-local/site-local/multicast); используется `quic`, `oidc`, `webhooks` | [README](../../packages/network-policy/README.md) |
| `renesans/oauth2-client` | `Renesans\OAuth2\Client` | PSR-18 OAuth2-клиент: authorization code + PKCE/state, refresh с ротацией, client credentials, revoke/introspect | [README](../../packages/oauth2-client/README.md) |
| `renesans/oauth2-server` | `Renesans\OAuth2\Server` | OAuth2 authorization server: code+PKCE (S256 по умолчанию), refresh rotation, client credentials, device grant, PAR, DPoP, DPoP/JAR/JARM, revocation, introspection, Bearer middleware, discovery | [README](../../packages/oauth2-server/README.md) |
| `renesans/observability` | `Renesans\Observability` | Health/readiness, метрики Prometheus, W3C tracing/OTLP, access log, инструментация БД/Redis/очередей/HTTP-клиента, dev-профайлер/debug toolbar | [README](../../packages/observability/README.md) |
| `renesans/oidc` | `Renesans\Oidc` | OpenID Connect: relying party (`OidcClient`, HTTPS-only issuer/endpoints, allowlist хостов, non-redirecting/IP-pinning HTTP-транспорт `NonRedirectingHttpClientInterface` + `AddressFilteringHttpClientInterface`/`withAddressFilter()`/`EndpointAddressPolicy`, policy-aware discovery-кеш `PolicyAwareDiscoveryCacheInterface`) и provider (`OidcProvider`), фильтрация claims по scope; требует `renesans/http-client` и `renesans/network-policy` | [README](../../packages/oidc/README.md) |
| `renesans/openapi` | `Renesans\OpenApi` | Генерация OpenAPI 3.1 из маршрутов/DTO/атрибутов, `OpenApiValidator`, Swagger UI `5.36.0` с SRI, JSON-кэш документа, runtime-валидация запросов/ответов | [README](../../packages/openapi/README.md) |
| `renesans/orm` | `Renesans\Orm` | DataMapper ORM: атрибуты/XML, `#[Embedded]`, батч-загрузка N+1, multi-row INSERT, QueryBuilder SELECT/UPDATE/DELETE, критерии, пагинация, репозитории, soft delete | [README](../../packages/orm/README.md) |
| `renesans/password` | `Renesans\Password` | Argon2id/bcrypt хеширование, `PasswordPolicy`, rehash, dummy-проверка, проверка доступности алгоритмов (Argon2i пропускается, если недоступен) | [README](../../packages/password/README.md) |
| `renesans/qdrant` | `Renesans\Qdrant` | Клиент Qdrant поверх `renesans/http-client`: коллекции, точки, поиск, scroll, payload; HTTPS по умолчанию | [README](../../packages/qdrant/README.md) |
| `renesans/queue` | `Renesans\Queue` | Очереди: InMemory/Redis/Database драйверы, `Worker` (retry/backoff/visibility/DLQ/graceful stop), handlers, `QueueManager`; CLI-команды — в `application-bindings` | [README](../../packages/queue/README.md) |
| `renesans/quic` | `Renesans\Quic` | QUIC v1/tls 1.3, HTTP/3 (QPACK, GOAWAY/cancel, аутентифицированные 0-RTT потоки `isEarlyDataAuthenticated()`), WebTransport-h3 draft-17 и WebTransport over HTTP/2 draft-16; security defaults Retry/anti-amplification/rate-limit/лимиты, SSRF-политика revocation fetcher (общий `NetworkPolicy\IpAddressPolicy`: global unicast, все A/AAAA, IP pinning), 0-RTT replay-cache | [README](../../packages/quic/README.md) |
| `renesans/rate-limit` | `Renesans\RateLimit` | Fixed/Sliding/TokenBucket, InMemory/Redis (`EVALSHA`)/SQL хранилища, PSR-15 middleware, `ClientIpRateLimitKeyResolver` (доверенные прокси; BC-алиас `Renesans\Security\ClientIpRateLimitKeyResolver`) | [README](../../packages/rate-limit/README.md) |
| `renesans/redis` | `Renesans\Redis` | Корутиновый RESP2/RESP3-клиент: пул, pipeline, MULTI/EXEC, pub/sub, Lua, инкрементальный декодер, TLS по умолчанию для удалённых хостов, ACL/AUTH | [README](../../packages/redis/README.md) |
| `renesans/reflection` | `Renesans\Reflection` | `ReflectionCache` и метаданные классов/методов/свойств/параметров/атрибутов, безопасный `ValueCodec`; файловый кэш `0700`/`0600` без исполнения PHP | [README](../../packages/reflection/README.md) |
| `renesans/runtime` | `Renesans\Runtime` | Production process manager: `WorkerInterface`, воркеры, graceful shutdown, rolling reload, memory limit, TLS reload; без зависимостей на HTTP/TCP-серверы | [README](../../packages/runtime/README.md) |
| `renesans/scheduler` | `Renesans\Scheduler` | Планировщик cron (5 полей, таймзоны/DST), `runDue()`, `work()` (сон до due-минуты), `withoutOverlapping`, InMemory/Redis stores; CLI-команды — в `application-bindings` | [README](../../packages/scheduler/README.md) |
| `renesans/security` | `Renesans\Security` | Security headers/CSP/Permissions Policy/HSTS, `TrustedProxies`/`ClientIpResolver`, fuzz/conformance-хелперы; не зависит от rate-limit (dev-зависимость `renesans/rate-limit` для самостоятельных тестов) | [README](../../packages/security/README.md) |
| `renesans/serializer` | `Renesans\Serializer` | Типизированная сериализация JSON/XML, атрибуты, `RequestMapper`, потоковые декодеры NDJSON/JSON/XML | [README](../../packages/serializer/README.md) |
| `renesans/server` | `Renesans\Server` | Корутиновый TCP/TLS-сервер: `TcpServer`, `Connection`, `ServerOptions`, `TlsOptions`, ALPN, таймауты; корректное ожидание записи/закрытия | [README](../../packages/server/README.md) |
| `renesans/session` | `Renesans\Session` | Сессии: `SessionManager`/`Session`, TTL/idle/absolute, flash, запись только при изменениях + `SessionStoreTouchInterface`, InMemory/File/Redis stores | [README](../../packages/session/README.md) |
| `renesans/state-machine` | `Renesans\StateMachine` | Графовая событийная FSM с корутиновыми guard/action/onEnter/onExit, очередью событий, экспортом в Mermaid/DOT | [README](../../packages/state-machine/README.md) |
| `renesans/testing` | `Renesans\Testing` | Тестовые хелперы и фейки без PHPUnit в runtime: `TestClient`/`TestResponse`, `AuthTestKit`, `SessionTestHelper`, `TestClock`, `JwtTestHelper`, `ServiceAvailability`, `Factory<T>`/`Fake`/`FactoryRegistry` | [README](../../packages/testing/README.md) |
| `renesans/testing-phpunit` | `Renesans\Testing\PhpUnit` | PHPUnit-хелперы: `ResponseAssertions`, `MailerTester`, `FakeMailer`, `FakeHttpClient`; BC-алиасы старых имён `Renesans\Testing\*` | [README](../../packages/testing-phpunit/README.md) |
| `renesans/translation` | `Renesans\Translation` | Переводы: каталоги Array/JSON/PHP/БД, fallback, плейсхолдеры, склонения, `LocaleMiddleware` с coroutine-safe локалью, `ValidationTranslator` | [README](../../packages/translation/README.md) |
| `renesans/two-factor` | `Renesans\TwoFactor` | TOTP/HOTP, Base32, provisioning URI, recovery-коды, replay-защита, challenge-flow с AuthManager, аудит; `RedisTwoFactorStore` шифрует секреты via callbacks (fail-closed) | [README](../../packages/two-factor/README.md) |
| `renesans/validation` | `Renesans\Validation` | Валидация по атрибутам: `Required`/`Length`/`Range`/`Email`/`Regex`/`Each`/`Valid`/группы, `Confirmed`/`Same`/`Different`/`RequiredIf`/`Nullable`/`In`/`NotIn`, `Exists`/`Unique` через `DatabasePresenceChecker`, файловые правила, переводы, `ValidationFactory` | [README](../../packages/validation/README.md) |
| `renesans/webauthn` | `Renesans\WebAuthn` | WebAuthn/FIDO2/passkeys: CBOR/COSE, регистрация/аутентификация, attestation, stores, clone detection | [README](../../packages/webauthn/README.md) |
| `renesans/webdav` | `Renesans\WebDav` | WebDAV Class 2: `DavServer`, PSR-15, методы RFC 4918, подключаемые backend/property/lock хранилища | [README](../../packages/webdav/README.md) |
| `renesans/webhooks` | `Renesans\Webhooks` | Исходящие вебхуки: `WebhookEndpoint`/stores, HMAC-SHA256 подпись с привязкой `webhookId` и legacy opt-in, `WebhookConsumerVerifier` с replay store, `SafeWebhookUrlPolicy` (SSRF на общем `NetworkPolicy\IpAddressPolicy`), IP pinning/`addressFilter`, `SafeWebhookHttpClientInterface`, retries/DLQ/queue | [README](../../packages/webhooks/README.md) |
| `renesans/websocket` | `Renesans\WebSocket` | WebSocket-сервер/клиент RFC 6455 (`ws`/`wss`, TLS, Origin/аутентификация до `101`), hub комнат/presence/broadcast (fail-closed `allowAnonymous=false`), pub/sub-мост | [README](../../packages/websocket/README.md) |

## Правила использования

- Подключайте пакеты через Composer (`composer require renesans/<name>`); в монорепозитории
  path-репозитории уже настроены (версии `0.1.0` заданы `repositories.options.versions`).
  Для HTTP обычно достаточно метапакета `renesans/http`; для тестов прикладного слоя без
  сервера — `renesans/http-core`, для сервера без метапакета — `renesans/http-server`.
- Все пакеты используют `declare(strict_types=1)`, ориентируются на PSR-12 (PHP-CS-Fixer:
  `.php-cs-fixer.dist.php`, `composer cs`, проверка всего проекта) и проверяются PHPStan level 8,
  включая `packages/*/tests` (0 ошибок); гигиена исходников
  (`catch`/`@`/`eval`/`unserialize`) проверяется `php scripts/check-code-hygiene.php`
  (единственный allowlist — `eval` в `ProxyGenerator.php`).
- Публичные API описаны в `packages/<name>/README.md`; примеры и граничные случаи — в
  `packages/<name>/tests/`. Сгенерированный API Reference обновляется `make docs-api`;
  CI проверяет drift (`git status --porcelain -- docs/reference/api`).
- Зависимости пакетов проверяются `composer deps:check` (импорты `Renesans\...` ⊆
  `require`/`suggest`, расширения, циклы, слои). **Baseline слоёв пуст**:
  `renesans/application-bindings` — единственный интеграционный пакет, которому разрешено
  зависеть от `renesans/application` и `renesans/console`; доменные пакеты новых таких
  зависимостей не получают. `renesans/redis` подключён через `suggest` в 13 пакетах
  (Redis-адаптеры опциональны), `security` не зависит от `rate-limit`, а `auth-storage`
  развязан с доменными пакетами через `auth-storage-*`.
- Provider'ы, `ConsoleKernel`, прикладные команды и `about`/`route:list`/`make:*` берите из
  `renesans/application-bindings` (`Renesans\Bindings\<Domain>\...`). Пакеты `testing` и
  `console`/`application` не требуют PHPUnit/`ext-pcntl` в runtime.
- Сквозные гайды — в [`docs/guides/`](../guides/http-api.md), архитектура — в
  [`docs/architecture/overview.md`](../architecture/overview.md), команды — в
  [`commands.md`](commands.md).
