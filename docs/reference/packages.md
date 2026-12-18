# Справочник пакетов

Актуальный список пакетов по `packages/*/README.md` (все версии `0.1.0`). Каждый пакет подключён в
корневом `composer.json` через path-репозиторий `packages/*`.

| Пакет | Namespace | Назначение | Документация |
|-------|-----------|------------|--------------|
| `renesans/application` | `Renesans\Application` | Каркас приложения: загрузка `.env`/конфигов, DI, провайдеры, `boot`/`shutdown`, `HttpKernel` с graceful shutdown | [README](../../packages/application/README.md) |
| `renesans/auth` | `Renesans\Auth` | AuthManager, пользователи, PasswordAuthenticator, Session/JWT/API guards, remember-me, Gate/политики, middleware, password reset, email verification, passkeys | [README](../../packages/auth/README.md) |
| `renesans/auth-storage` | `Renesans\AuthStorage` | SQL-схема и хранилища для OAuth2/OIDC/WebAuthn/2FA/rate-limit/auth-токенов (SQLite, PostgreSQL, MySQL) | [README](../../packages/auth-storage/README.md) |
| `renesans/cache` | `Renesans\Cache` | PSR-6 и PSR-16 кэш: Memory/File/Redis stores, `CacheServiceProvider` | [README](../../packages/cache/README.md) |
| `renesans/config` | `Renesans\Config` | Конфигурация с dot-нотацией, `Env`, парсер `.env` (`Dotenv`) | [README](../../packages/config/README.md) |
| `renesans/console` | `Renesans\Console` | Команды, аргументы/опции, ANSI-вывод, таблицы, прогресс-бар, интерактивный ввод, `ConsoleKernel` | [README](../../packages/console/README.md) |
| `renesans/cookie` | `Renesans\Cookie` | `Cookie`, formatter/parser, `CookieJar`, `CookieMiddleware`, HMAC-подпись `CookieSigner` с ротацией | [README](../../packages/cookie/README.md) |
| `renesans/coroutine` | `Renesans\Coroutine` | Fiber-корутины: `async`/`go`/`await`, `Future`/`Deferred`, каналы, мьютексы, `TaskGroup`, отмена | [README](../../packages/coroutine/README.md) |
| `renesans/csrf` | `Renesans\Csrf` | PSR-15 CSRF-middleware на сессионном токене, `CsrfTokenManager`, исключения путей | [README](../../packages/csrf/README.md) |
| `renesans/database` | `Renesans\Database` | DBAL-ядро, `ConnectionPool`, `Result`, компилятор параметров, исключения | [README](../../packages/database/README.md) |
| `renesans/database-mysql` | `Renesans\Database\Mysql` | Асинхронный драйвер MySQL (handshake v10, prepared statements, транзакции) | [README](../../packages/database-mysql/README.md) |
| `renesans/database-postgres` | `Renesans\Database\Postgres` | Асинхронный драйвер PostgreSQL (wire protocol v3, SCRAM/MD5, extended query) | [README](../../packages/database-postgres/README.md) |
| `renesans/database-sqlite` | `Renesans\Database\Sqlite` | Асинхронный SQLite-драйвер через worker-процесс на `ext-sqlite3`, без PDO | [README](../../packages/database-sqlite/README.md) |
| `renesans/dev-server` | `Renesans\DevServer` | Dev-супервизор с рекурсивным inotify, debounce, автоперезапуском и graceful stop | [README](../../packages/dev-server/README.md) |
| `renesans/di` | `Renesans\DI` | Корутино-безопасный PSR-11 контейнер: автовайринг, lifetime, async-фабрики, атрибуты, disposal | [README](../../packages/di/README.md) |
| `renesans/dns` | `Renesans\Dns` | DNS wire-кодек и корутиновый UDP/TCP-клиент с EDNS0 и TCP-fallback | [README](../../packages/dns/README.md) |
| `renesans/encryption` | `Renesans\Encryption` | AEAD-шифрование XChaCha20-Poly1305, `KeyRing` с ротацией по `kid`, секреты | [README](../../packages/encryption/README.md) |
| `renesans/event-loop` | `Renesans\EventLoop` | Event loop на нативном Polling API PHP 8.6: таймеры, потоки, сигналы, `queue`/`defer` | [README](../../packages/event-loop/README.md) |
| `renesans/events` | `Renesans\Events` | Диспетчер событий в стиле PSR-14: приоритеты, wildcard, подписчики, async-доставка | [README](../../packages/events/README.md) |
| `renesans/features` | `Renesans\Features` | Feature flags: allow/deny-списки, детерминированный rollout, варианты, хранилища | [README](../../packages/features/README.md) |
| `renesans/filesystem` | `Renesans\Filesystem` | Файловые абстракции, локальный и S3/MinIO драйверы, подписанные URL, загрузки | [README](../../packages/filesystem/README.md) |
| `renesans/http` | `Renesans\Http` | HTTP/1.1 и HTTP/2 сервер: PSR-15, Router, статика, сжатие, response cache, TLS/ALPN, streaming, push | [README](../../packages/http/README.md) |
| `renesans/http-client` | `Renesans\Http\Client` | PSR-18 HTTP/1.1 и HTTP/2-клиент: ALPN, h2c, push, пул, редиректы, сжатие, streaming | [README](../../packages/http-client/README.md) |
| `renesans/http-message` | `Renesans\Http\Message` | Реализация PSR-7 и PSR-17 (`Request`, `ServerRequest`, `Response`, `Uri`, `Stream`, `UploadedFile`) | [README](../../packages/http-message/README.md) |
| `renesans/http2` | `Renesans\Http2` | HTTP/2 wire-кодек: фреймы, `FrameParser`, HPACK/Huffman, служебные кадры, валидация заголовков | [README](../../packages/http2/README.md) |
| `renesans/jwt` | `Renesans\Jwt` | JWT/JWS (RFC 7515/7519): HS/RS/ES/EdDSA, `KeySet`, JWKS, claims, revocation | [README](../../packages/jwt/README.md) |
| `renesans/logger` | `Renesans\Logger` | PSR-3 логгер: каналы, интерполяция, formatter, stream handlers, `LoggerServiceProvider` | [README](../../packages/logger/README.md) |
| `renesans/mailer` | `Renesans\Mailer` | MIME-письма, асинхронный SMTP с TLS/AUTH, DKIM, тестовые транспорты | [README](../../packages/mailer/README.md) |
| `renesans/manticore` | `Renesans\Manticore` | Клиент Manticore Search HTTP API поверх `renesans/http-client` | [README](../../packages/manticore/README.md) |
| `renesans/migrations` | `Renesans\Migrations` | Миграции БД: журнал, блокировки, rollback, dry-run, ORM schema diff, команды | [README](../../packages/migrations/README.md) |
| `renesans/mongodb` | `Renesans\MongoDb` | Асинхронный MongoDB-драйвер без ext-mongodb: BSON, OP_MSG, SCRAM, CRUD, курсоры | [README](../../packages/mongodb/README.md) |
| `renesans/mongodb-odm` | `Renesans\MongoDb\Odm` | ODM: атрибуты `Document`/`Id`/`Field`/`Reference`, `DocumentManager`, identity map, flush | [README](../../packages/mongodb-odm/README.md) |
| `renesans/oauth2-client` | `Renesans\OAuth2\Client` | PSR-18 OAuth2-клиент: authorization code + PKCE/state, refresh, client credentials, revoke/introspect | [README](../../packages/oauth2-client/README.md) |
| `renesans/oauth2-server` | `Renesans\OAuth2\Server` | OAuth2 authorization server: code+PKCE, refresh rotation, client credentials, revocation, introspection, Bearer middleware, discovery | [README](../../packages/oauth2-server/README.md) |
| `renesans/observability` | `Renesans\Observability` | Health/readiness, метрики Prometheus, OpenTelemetry-совместимый трейсинг и OTLP/HTTP, access log | [README](../../packages/observability/README.md) |
| `renesans/oidc` | `Renesans\Oidc` | OpenID Connect: relying party (`OidcClient`) и provider (`OidcProvider`, discovery, JWKS, UserInfo, ID Token) | [README](../../packages/oidc/README.md) |
| `renesans/openapi` | `Renesans\OpenApi` | Генерация OpenAPI 3.1 из маршрутов, DTO, атрибутов сериализации/валидации; Swagger UI | [README](../../packages/openapi/README.md) |
| `renesans/orm` | `Renesans\Orm` | DataMapper ORM: атрибуты/XML, `EntityManager`, UnitOfWork, связи, `QueryBuilder`, `SchemaTool` | [README](../../packages/orm/README.md) |
| `renesans/password` | `Renesans\Password` | Argon2id/bcrypt хеширование, `PasswordPolicy`, rehash, dummy-проверка | [README](../../packages/password/README.md) |
| `renesans/qdrant` | `Renesans\Qdrant` | Клиент Qdrant поверх `renesans/http-client`: коллекции, точки, поиск, scroll, payload | [README](../../packages/qdrant/README.md) |
| `renesans/queue` | `Renesans\Queue` | Очереди задач: InMemory/Redis/Database драйверы, воркеры, повторы, backoff, dead-letter | [README](../../packages/queue/README.md) |
| `renesans/rate-limit` | `Renesans\RateLimit` | Fixed/Sliding/TokenBucket, InMemory/Redis/SQL хранилища, PSR-15 middleware, резолверы ключей | [README](../../packages/rate-limit/README.md) |
| `renesans/redis` | `Renesans\Redis` | Корутиновый RESP3-клиент: пул, pipeline, MULTI/EXEC, pub/sub, Lua | [README](../../packages/redis/README.md) |
| `renesans/reflection` | `Renesans\Reflection` | `ReflectionCache` и метаданные классов/методов/свойств/параметров/атрибутов | [README](../../packages/reflection/README.md) |
| `renesans/runtime` | `Renesans\Runtime` | Production process manager: воркеры, graceful shutdown, rolling reload, memory limit, TLS reload | [README](../../packages/runtime/README.md) |
| `renesans/scheduler` | `Renesans\Scheduler` | Планировщик с cron-выражениями (5 полей), защитой от повторов, блокировками, InMemory/Redis хранилищами | [README](../../packages/scheduler/README.md) |
| `renesans/security` | `Renesans\Security` | Security headers, CSP/Permissions Policy, trusted proxies, fuzz/conformance-хелперы | [README](../../packages/security/README.md) |
| `renesans/serializer` | `Renesans\Serializer` | Типизированная сериализация JSON/XML, атрибуты, `RequestMapper`, потоковые декодеры | [README](../../packages/serializer/README.md) |
| `renesans/server` | `Renesans\Server` | Корутиновый TCP/TLS-сервер: `TcpServer`, `Connection`, `ServerOptions`, `TlsOptions`, ALPN | [README](../../packages/server/README.md) |
| `renesans/session` | `Renesans\Session` | Сессии: `SessionManager`/`Session`, TTL/idle/absolute, flash, CSRF-токен, InMemory/File/Redis stores | [README](../../packages/session/README.md) |
| `renesans/state-machine` | `Renesans\StateMachine` | Графовая событийная машина состояний с корутиновыми guard/action, очередью событий, экспортом в Mermaid/DOT | [README](../../packages/state-machine/README.md) |
| `renesans/translation` | `Renesans\Translation` | Переводы: каталоги, fallback, плейсхолдеры, склонения, `LocaleNegotiator` | [README](../../packages/translation/README.md) |
| `renesans/two-factor` | `Renesans\TwoFactor` | TOTP/HOTP, Base32, provisioning URI, recovery-коды, replay-защита, challenge-flow входа с AuthManager | [README](../../packages/two-factor/README.md) |
| `renesans/validation` | `Renesans\Validation` | Валидация по атрибутам: `Required`, `Length`, `Range`, `Email`, `Regex`, `Each`, `Valid`, группы, кастомные ограничения | [README](../../packages/validation/README.md) |
| `renesans/webauthn` | `Renesans\WebAuthn` | WebAuthn/FIDO2/passkeys: CBOR/COSE, регистрация и аутентификация, attestation, stores, clone detection | [README](../../packages/webauthn/README.md) |
| `renesans/webdav` | `Renesans\WebDav` | WebDAV Class 2 сервер: `DavServer`, PSR-15, методы RFC 4918, подключаемые backend/property/lock хранилища | [README](../../packages/webdav/README.md) |
| `renesans/websocket` | `Renesans\WebSocket` | WebSocket-сервер и клиент RFC 6455: handshake, фрагментация, ping/pong, close-коды, subprotocols | [README](../../packages/websocket/README.md) |
| `renesans/testing` | `Renesans\Testing` | Тестовые хелперы и фейки: `TestClient`/`TestResponse`, `AuthTestKit`, `SessionTestHelper`, `MailerTester`/`FakeMailer`, `FakeHttpClient`, `TestClock`, `JwtTestHelper`, `ResponseAssertions` | [README](../../packages/testing/README.md) |

## Правила использования

- Подключайте пакеты через Composer (`composer require renesans/<name>`); в монорепозитории
  path-репозитории уже настроены.
- Все пакеты используют `declare(strict_types=1)`, PSR-12 и PHPStan level 8.
- Публичные API описаны в `packages/<name>/README.md`; примеры и граничные случаи — в
  `packages/<name>/tests/`.
- У всех 58 пакетов есть собственный `README.md`; изменения публичного API синхронизируйте с
  README пакета и этим справочником.
