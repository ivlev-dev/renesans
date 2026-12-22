# Changelog

Все заметные изменения проекта Renesans документируются в этом файле.

Формат основан на [Keep a Changelog](https://keepachangelog.com/ru/1.1.0/),
проект следует [Semantic Versioning](https://semver.org/lang/ru/).

> Примечание: git-теги/релизы для версий пока не публиковались, поэтому ссылки на GitHub
> Releases/compare не используются. Раздел `[Unreleased]` описывает изменения после базовой линии
> пакетов `0.1.0`.

## [Unreleased]

Изменения после базовой линии `0.1.0`: 71 пакет вместо 60, развязка слоёв через
`renesans/application-bindings`, новые SQL/auth-пакеты и security hardening по умолчанию.

### Added

- Новые пакеты (итого **71**):
  - `renesans/application-bindings` — единственный интеграционный слой: 20 ServiceProvider'ов
    (`Renesans\Bindings\<Domain>\*`), `Renesans\Bindings\Console\ConsoleKernel`, `about`,
    `route:list`, `make:*` и команды migrations/orm/queue/scheduler.
  - `renesans/auth-storage-auth`, `auth-storage-oauth2-server`, `auth-storage-oauth2-client`,
    `auth-storage-oidc`, `auth-storage-webauthn`, `auth-storage-two-factor`,
    `auth-storage-rate-limit` — SQL-адаптеры с BC-алиасами старых FQCN `Renesans\AuthStorage\Database*`;
    ядро `renesans/auth-storage` оставляет `AuthSchema`, `TableNames`, `Dialect`,
    `AbstractDatabaseStore`.
  - `renesans/auth-audit` (`Renesans\Auth\Audit\*`) и `renesans/auth-passkeys`
    (`Renesans\Auth\Passkeys\*`, BC-алиасы `Renesans\Auth\Passkey*`).
  - `renesans/testing-phpunit` (`Renesans\Testing\PhpUnit\*`: `ResponseAssertions`, `MailerTester`,
    `FakeMailer`, `FakeHttpClient`); базовый `renesans/testing` больше не требует PHPUnit в runtime.
- `Renesans\Testing\ServiceAvailability` — единый readiness/skip-контракт интеграционных тестов
  (`RENESANS_TEST_REQUIRE_SERVICES`, `RENESANS_TEST_SKIP_SERVICES`, `RENESANS_REQUIRE_EXTENSIONS`,
  `CI=true`).
- Общий HTTP/2 connection-слой `Renesans\Http2\Connection\*` (`ConnectionCore`, `SettingsState`,
  `StreamRegistry`, `FlowControl`, `HeaderBlockAssembler`, `FrameValidator`, `PriorityStore`) для
  HTTP/2-сервера, клиента и WebTransport over HTTP/2.
- `scripts/check-coverage.php` — консервативный coverage-гейт CI (`--min-total=20`,
  `--min-critical=10`; критичные пакеты `http`, `quic`, `jwt`, `auth`, `security`).
- `SafeWebhookHttpClientInterface`, `WebhookReplayStoreInterface`/`InMemoryWebhookReplayStore`,
  `WebhookAddressPolicyInterface`; `WebhookConsumerVerifier` проверяет привязку `webhookId`,
  replay-защиту и legacy opt-in `allowLegacySignatures`.
- `ConfigCache` проверяет свежесть `.env`/`.env.local`, пишет `0700`/`0600`; `ReflectionCache` и
  OpenAPI-кэш — безопасные файловые кэши (`0700`/`0600`, без исполнения PHP).
- `ClientIpRateLimitKeyResolver` перенесён в `Renesans\RateLimit`; `Runtime` accepts
  `WorkerInterface` или callable `$workerAdapter`; адаптеры `HttpServerWorker`/`TcpServerWorker`
  перенесены в `Renesans\Application\Runtime`.

### Changed

- **Namespace/BC:** ServiceProvider'ы и прикладные команды перенесены из доменных пакетов в
  `Renesans\Bindings\<Domain>\*` (cache/logger/migrations/orm/queue/scheduler/csrf/events/features/
  filesystem/mailer/observability/rate-limit/security/session/webhooks/websocket; `Orm` также
  доступен как `Renesans\Bindings\Orm\Provider\OrmServiceProvider`). `ConsoleKernel` больше не в
  `renesans/console` и `renesans/console` не зависит от `renesans/application`.
- **Слои:** baseline `scripts/check-package-dependencies.php` пуст; `application-bindings` —
  единственный пакет, которому разрешено зависеть от `application`/`console`; `redis` переведён в
  `suggest` для 13 пакетов; `security` и `rate-limit` развязаны; `auth-storage` развязан с
  доменными пакетами. `application` теперь требует `renesans/runtime`.
- **Расширения:** `renesans/console` и `renesans/application` не требуют `ext-pcntl`;
  `renesans/event-loop` использует `pcntl` опционально (`suggest`); `queue:work`/`schedule:work`
  без `pcntl` работают без перехвата сигналов. `application`/`console`/`runtime`/тесты и CI
  обновлены под это.
- **QUIC/HTTP-3/WebTransport:** `QuicConnection` и `Http3Connection` декомпозированы внутренне
  (публичный API сохранён); `Http2WebTransportSession` декомпозирована и переведена на общий слой
  `renesans/http2`; `quic` внутренне декомпозирован.
- **Тесты/CI:** CI запускает `composer validate --strict`, `deps:check`, `composer audit --locked`,
  `php -l`, PHPUnit с PCOV и coverage-гейтом, PHPStan level 8 (текущее документированное исключение
  `packages/*/tests` — ~1485 ошибок в ~400 файлах), API-drift, PHP-CS-Fixer по всему проекту,
  MkDocs `build --strict` и `thresholds-check` с `run-http-client.php --h2c --quick`.
  `PasswordAlgorithm` проверяет доступность Argon2i (тесты пропускаются, если его нет; дефолт —
  Argon2id); `packages/server` корректно ждёт запись/закрытие.
- **Бенчмарки:** `run-packages.php --only=...` пишет частичный
  `packages-<only>-latest.json` и не перезаписывает полный `packages-latest.json`; `run-micro.php
  --self-test` проверяет медиану для чётных/нечётных раундов; QUIC/WebTransport quick — 3 раунда,
  full — 5; добавлены `quick_min_ops_per_sec` для `latest.json`/`servers-latest.json`,
  `allow_skipped`/`allow_missing` для `ws_echo_openswoole` и dev-server watcher-сценариев;
  документация JIT-паритета (`opcache.jit=tracing`, `jit_buffer_size=128M`).
- **Skeleton:** `APP_KEY` (≥32 символа) пробрасывается в `DatabaseTwoFactorStore` через `Encrypter`;
  без ключа 2FA fail-closed. `auth-passkeys`/`auth-storage-*` добавлены в манифесты.

### Security

- **QUIC:** frame-level enforcement по encryption level (нарушение — `PROTOCOL_VIOLATION`);
  application callbacks только после handshake/валидации 0-RTT; HTTP/3 `onRequest` только после
  ready; серверный `QuicConnection` стартует с `addressValidated=false`, anti-amplification 3×
  работает и без Retry; `QuicServer` по умолчанию `requireRetry=true`, per-IP token-bucket
  rate-limit 100 pps/burst 200, `maxConnections=1024`, `maxConnectionsPerPeer=8`, отбрасывание
  коротких/мусорных Initial, callbacks только после валидации.
- **QUIC TLS/revocation:** `FetchUrlPolicy` для CRL/OCSP/AIA — HTTPS-only и public IP по
  умолчанию, private/loopback/metadata/mapped IP и `file`/`http` только явным opt-in, редиректы
  запрещены/перепроверяются, rate-limit и IP pinning; hostname только по SAN
  (`allowCommonNameFallback` — явный legacy opt-in); неподдерживаемые critical extensions
  отклоняются; отзыв проверяется для leaf и промежуточных CA; `allowInsecureRevocationUrls`
  только явно. Для 0-RTT в multi-worker —
  `ServerTicketStore::forMultiWorker()`/`requireSharedReplayCache: true` (fail-fast на in-memory).
- **Web:** CORS `allowedOrigins=['*']` + `allowCredentials=true` бросает
  `InvalidArgumentException`; OIDC требует HTTPS для issuer/endpoints, хосты endpoint'ов — хост
  issuer или `allowedEndpointHosts`, `allowInsecureHttp` только loopback/dev; WebSocket Hub
  fail-closed (`allowAnonymous: false`). Webhooks: HMAC-SHA256 подпись привязана к `webhookId`
  (`v1=<hex>`/`webhookId.timestamp.payload`), legacy-подпись только `allowLegacySignatures: true`,
  replay store, редиректы/`3xx` отклоняются, произвольный PSR-18 клиент отклоняется без
  `SafeWebhookHttpClientInterface`/`HttpClient` (dev-флаг `allowUnsafeRedirectingClient`), IP
  pinning через `addressFilter`.
- **Данные/кэши/клиенты:** PostgreSQL/MySQL по умолчанию `verify-full` для удалённых хостов
  (`disable` для loopback/Unix; `allowInsecure`/`sslmode=disable` — явный dev opt-out); Redis и
  MongoDB включают TLS для удалённых хостов (`tls=false` — dev opt-out); JWT пиннит `alg`/`typ`
  и отклоняет `none`/несовпадение; Qdrant/Manticore/S3 требуют HTTPS по умолчанию
  (`allowInsecureHttp` — явный dev opt-in); `ConfigCache`/`ReflectionCache`/OpenAPI-кэш —
  `0700`/`0600`, без небезопасного `unserialize`/PHP-include (Reflection/OpenAPI), ConfigCache
  инвалидируется по env.
- **Auth/2FA:** TOTP-секреты шифруются at rest через `SecretCipher` callbacks/AAD в
  `DatabaseTwoFactorStore`/`RedisTwoFactorStore`, без callbacks fail-closed (`TwoFactorException`),
  plaintext/base64 не читаются (re-enrollment/миграция); password reset/email verification
  выполняют dummy-работу для неизвестного пользователя (anti-enumeration); logger экранирует
  CR/LF/control-символы; remember-me атомарно расходует токен с tombstone-таблицей
  `auth_remember_token_consumed` и отзывает токены пользователя при reuse; Swagger UI зафиксирован
  на `swagger-ui-dist@5.36.0` с SRI.
- `ServiceAvailability` и CI включают строгий режим сервисов/расширений; `packages/server` больше
  не теряет ожидание записи/закрытия.

### Fixed

- В `skeleton/composer.json` добавлены используемые пакеты auth-стека и `application-bindings`,
  `auth-audit`, `auth-passkeys`, `auth-storage-*`, `testing-phpunit`; корневой `autoload-dev`
  дополнен тестами новых пакетов.
- Синхронизированы требования к PHP в документации (CLI NTS, образ `php:8.6-cli`) и закреплены
  теги образов Qdrant/Manticore; документация обновлена под 71 пакет, namespace, security-дефолты,
  бенчмарки и CI; API Reference перегенерирован.

### Removed / Breaking changes

- Удалены старые namespace ServiceProvider'ов/команд в доменных пакетах и `ConsoleKernel` в
  `renesans/console` — используйте `Renesans\Bindings\<Domain>\*` и
  `Renesans\Bindings\Console\ConsoleKernel` из `renesans/application-bindings` (пакет нужно
  подключать отдельно).
- `Renesans\Security\ClientIpRateLimitKeyResolver` удалён — используйте
  `Renesans\RateLimit\ClientIpRateLimitKeyResolver`.
- `Renesans\Runtime\HttpServerWorker`/`TcpServerWorker` удалены — используйте
  `Renesans\Application\Runtime\*`; `Runtime` больше не принимает серверы напрямую без
  `WorkerInterface` или `$workerAdapter`.
- `Renesans\Testing\{ResponseAssertions,MailerTester,FakeMailer,FakeHttpClient}` требуют установки
  `renesans/testing-phpunit` (BC-алиасы); `Renesans\Testing` больше не тянет PHPUnit.
- `renesans/auth-storage` больше не содержит доменных `Database*Store` (установите нужный
  `auth-storage-*` адаптер; старые FQCN работают как BC-алиасы при его наличии).
- `Renesans\Auth\Passkeys\*` — новый namespace passkeys (`Renesans\Auth\Passkey*` — BC-алиасы при
  установленном `auth-passkeys`).

## [0.1.0] - 2026-12-19

Первый публичный релиз монорепозитория Renesans.

### Added

- Event loop на нативном Polling API PHP 8.6, Fiber-корутины, DI-контейнер,
  reflection-кэш, конфигурация и окружение.
- HTTP/1.1, HTTP/2, WebSocket, TLS, TCP-серверы и HTTP-клиент, DNS-клиент,
  собственный production runtime (`renesans/runtime`) без FPM/RoadRunner.
- Собственный PSR-3 логгер, консоль, PSR-6/PSR-16 кэш (memory/file/Redis),
  Redis-клиент, wire-протоколы PostgreSQL/MySQL, SQLite-драйвер, ORM,
  миграции, MongoDB/ODM, Qdrant, Manticore, WebDAV, filesystem и S3.
- Auth-стек: аутентификация и guard'ы, сессии, cookie, CSRF, JWT, пароли,
  rate limit, двухфакторная аутентификация (TOTP/HOTP), WebAuthn/passkeys,
  OAuth2 server/client, OIDC, SQL/ORM-хранилища (`auth-storage`), OpenAPI,
  валидация, сериализация, шифрование, почта, очереди, планировщик, события,
  observability, testing-хелперы, security headers и translation.
- Каркас приложения `skeleton` (API-only, без шаблонизатора) с консолью,
  миграциями SQLite, ORM-сущностью и JSON API аутентификации.
- Бенчмарки и пороговые проверки производительности (`benchmarks/thresholds.json`,
  `benchmarks/bin/check-thresholds.php`).
