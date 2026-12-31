# Changelog

Все заметные изменения проекта Renesans документируются в этом файле.

Формат основан на [Keep a Changelog](https://keepachangelog.com/ru/1.1.0/),
проект следует [Semantic Versioning](https://semver.org/lang/ru/).

> Примечание: `0.1.0` (2026-12-31) — первый публичный релиз монорепозитория; раздел
> `[Unreleased]` описывает изменения после релиза `0.1.0`. Ссылки на GitHub Releases/compare
> внутри записей пока не используются (версии публикуются git-тегами/GitHub Releases).

## [Unreleased]

## [0.1.0] - 2026-12-31

Первый публичный релиз монорепозитория Renesans (вся линия `0.1.0`): **76** пакетов
(расширение внутренней базовой линии из 60 пакетов), развязка слоёв через
`renesans/application-bindings`, разделение HTTP и auth/RBAC на пакеты, Fiber-локальный
контекст loop/корутин, новые SQL/auth-пакеты, декомпозиция крупных классов и security
hardening по умолчанию.

### Added

- Новые пакеты (итого **76**):
  - `renesans/network-policy` — общая SSRF/IP-политика `Renesans\NetworkPolicy\IpAddressPolicy`
    (только global unicast; IPv4/IPv6 special-purpose, IPv4-mapped/translated, NAT64, 6to4,
    Teredo, ULA/link-local/site-local/multicast); используется `FetchUrlPolicy` (`quic`),
    `EndpointAddressPolicy` (`oidc`) и `SafeWebhookUrlPolicy` (`webhooks`).
  - `renesans/application-bindings` — единственный интеграционный слой: 17 ServiceProvider'ов
    (всего 18 файлов `*ServiceProvider.php`, включая BC-алиас `Orm\Provider\OrmServiceProvider`)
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
  - `renesans/http-core` и `renesans/http-server` — разделение HTTP-пакета: `http-core` содержит
    прикладной слой (router, PSR-15 middleware, CORS, compression, cache, static, multipart, SSE,
    versioning, serialization, errors, events, dev/maintenance), `http-server` — транспорт и сервер
    (`HttpServer`, `HttpServerOptions`, HTTP/1.1/HTTP/2, upgrade/push/WebTransport hook); общий
    namespace `Renesans\Http\` сохранён, `renesans/http` стал метапакетом совместимости, тесты
    остались в `packages/http/tests`.
  - `renesans/auth-contracts` (`Renesans\Auth\Contracts\{UserInterface,AuthException,AuthorizationException}`
    с BC-алиасами старых FQCN) и `renesans/auth-rbac` (`Renesans\Auth\Rbac\*`, `Gate` с BC-алиасом
    `Renesans\Auth\Gate`); `renesans/auth` стал тоньше и зависит от них без циклов.
- `Renesans\Testing\ServiceAvailability` — единый readiness/skip-контракт интеграционных тестов
  (`RENESANS_TEST_REQUIRE_SERVICES`, `RENESANS_TEST_SKIP_SERVICES`, `RENESANS_REQUIRE_EXTENSIONS`,
  `CI=true`).
- `Renesans\Oidc\Client\AddressFilteringHttpClientInterface` (`withAddressFilter(Closure): ClientInterface`)
  и `PolicyAwareDiscoveryCacheInterface::getForPolicy()` — адресная фильтрация для custom OIDC-клиентов
  и policy-aware перевалидация discovery-кеша; `InMemoryDiscoveryCache`/`RedisDiscoveryCache`
  реализуют policy-aware интерфейс.
- `ConfigCache::allowInsecureMissingPosixFallback(bool)` — явный небезопасный opt-in для не-POSIX
  платформ (fallback на `getmyuid()`); по умолчанию без `ext-posix` кэш fail-closed.
- Общий HTTP/2 connection-слой `Renesans\Http2\Connection\*` (`ConnectionCore`, `SettingsState`,
  `StreamRegistry`, `FlowControl`, `HeaderBlockAssembler`, `FrameValidator`, `PriorityStore`) для
  HTTP/2-сервера, клиента и WebTransport over HTTP/2.
- `scripts/check-coverage.php` — coverage-гейт CI (`--min-total=80`, `--min-critical=70`,
  `--min-branch=40` при наличии branch-данных, `--min-file-line=1` и `--min-class-line=1`
  по Clover-классам в CI; из per-file/per-class floor исключены bootstrap-алиасы
  `packages/*/src/aliases.php` и subprocess-only entrypoint'ы (`Runtime.php`, `WorkerProcess.php`,
  `application/src/Runtime/*Worker.php`, `sqlite_worker.php`); критичные пакеты
  `http-core`, `http-server`, `http2`, `quic`, `jwt`, `auth`, `security`, `oauth2-server`, `oidc`,
  `webauthn`, `two-factor`, `redis`, `database`/`database-*`, `websocket`, `webhooks`,
  `application-bindings`, `auth-audit`, `auth-storage`/`auth-storage-*`, `testing-phpunit`).
- `scripts/check-code-hygiene.php` — проверка гигиены `packages/*/src` в CI (`static-analysis`):
  пустой `catch` только с комментарием-обоснованием, `@`-подавление только с комментарием на
  той же/предыдущей строке, языковой `eval()` запрещён вне allowlist
  (`packages/orm/src/Internal/ProxyGenerator.php`), `unserialize()` обязан указывать
  `allowed_classes` и не может разрешать `allowed_classes => true`. Временные allowlist для
  `catch`/`@` (event-loop/coroutine) удалены: нарушения устраняются обработкой ошибок и
  безопасными обёртками без `@`, allowlist остался только для `eval`.
- BC-алиасы: все перенесённые ServiceProvider'ы сохранены под старыми FQCN через
  `src/aliases.php` (`autoload.files` в `renesans/application-bindings`), а
  `Renesans\Security\ClientIpRateLimitKeyResolver` — как алиас
  `Renesans\RateLimit\ClientIpRateLimitKeyResolver` в `renesans/rate-limit`.
- `SafeWebhookHttpClientInterface`, `WebhookReplayStoreInterface`/`InMemoryWebhookReplayStore`,
  `WebhookAddressPolicyInterface`; `WebhookConsumerVerifier` проверяет привязку `webhookId`,
  replay-защиту и legacy opt-in `allowLegacySignatures`.
- `JsonFileWebhookReplayStore` — append-only NDJSON replay-store для multi-worker (`remember()`
  с истечением/лимитом `maxEntries=100000`, компакцией и миграцией legacy JSON).
- JSON-хранилища webhooks (`JsonFileWebhookStore`, `JsonFileWebhookDeliveryStore`,
  `JsonFileWebhookReplayStore`) переведены на append-only NDJSON-журнал с O(1) append на
  запись/попытку/claim/delete, инкрементальным чтением по offset/подписи, периодической
  компакцией под `.lock`, атомарной миграцией legacy JSON-формата при первом открытии и
  восстановлением оборванного хвоста журнала.
- `ConfigCache` проверяет свежесть `.env`/`.env.local`, пишет `0700`/`0600`; `ReflectionCache` и
  OpenAPI-кэш — безопасные файловые кэши (`0700`/`0600`, без исполнения PHP).
- `ClientIpRateLimitKeyResolver` перенесён в `Renesans\RateLimit`; `Runtime` accepts
  `WorkerInterface` или callable `$workerAdapter`; адаптеры `HttpServerWorker`/`TcpServerWorker`
  перенесены в `Renesans\Application\Runtime`.
- `Loop::scoped(EventLoop $loop, callable $callback, mixed ...$args): mixed` и внутренний
  `Internal\LoopContext` (Fiber-локальный стек контекстов): `Loop::get()` и прокси-методы
  возвращают цикл активного контекста/корутины; `Loop::set()`/`reset()` управляют только
  процессным fallback-циклом; `Coroutine` хранит текущую корутину в Fiber-контексте
  (`Internal\CoroutineContext`, `WeakMap`), а не в статическом поле.
- **Производительность:** ограниченный кэш HPACK Huffman и нативная таблица (повторные
  декодирования 81.9→0.43 µs, уникальные 576B 82.3→44.9 µs), индекс динамических маршрутов
  Router (11.1→5.1 µs), кэш решений CORS preflight (10.6→5.0 µs), кэш разбора CSP (5.13→0.72 µs),
  переиспользование времени/`writeAt`/`readAt` в сессиях (~6–8%), буферизация небольших
  non-seekable загрузок (59.6→30.1 µs), сокращение аллокаций `TimerQueue` (−4 MB peak).
- `Renesans\Coroutine\streamIsEof()` — недеструктивная проверка EOF для неблокирующих потоков
  через `stream_get_meta_data()` (без `feof()`/`SSL_peek()`/`SSL_pending()`), используется в
  TLS read-путях вместо `feof()`.
- Регрессионные тесты TLS EOF/`SSL_pending` с удержанием payload в OpenSSL-буфере:
  `http-client/tests/TlsEofPollTest.php`, `websocket/tests/TlsStreamEofPollTest.php`,
  `database-mysql/tests/PacketStreamTlsEofTest.php`,
  `database-postgres/tests/PostgresConnectionTlsEofTest.php` и `TlsHandshakeTest.php`,
  `quic/tests/StreamByteTransportTlsEofPollTest.php`, `mailer/tests/SmtpTransportTest.php`.
- Бенчмарки: флаг `check-thresholds.php --fail-on-noisy` (жёсткий `FAIL` по порогам даже на
  шумном хосте), пороги `max_stdev_percent`/`quick_max_rtt_p99_ms` в `thresholds.json`; поле
  `first_error` (время, класс и сообщение первой ошибки) в отчётах `run-http-client.php`,
  покомандный `min_round_max_streams_at_start`/`round_max_streams_at_start` в `run-http2.php`.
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

### Changed

- **Webhooks replay (BC):** `WebhookConsumerVerifier` больше не создаёт по умолчанию
  `InMemoryWebhookReplayStore` — без явного `replayStore` (или `allowInMemoryReplayStore: true`
  только для single-process/dev) конструктор бросает `InvalidArgumentException`; для
  multi-worker используйте `JsonFileWebhookReplayStore` (локальная/общая ФС) или Redis/БД
  store. `InMemoryWebhookReplayStore`, переданный явно, также требует
  `allowInMemoryReplayStore: true`.
- **WebDAV lock (BC/rolling):** `FileMutex::default()` использует абсолютный cwd-независимый
  путь `<sys_get_temp_dir()>/renesans-webdav-locks-<uid>/default.lock` (или
  `<RENESANS_WEBDAV_LOCK_DIR>/renesans-webdav-locks/default.lock` при абсолютном env override)
  (каталог `0700`, файл `0600`, проверка symlink/inode); явная настройка — `FileMutex($path)`,
  `LockManager(..., $mutex)` или `DavServer(..., mutex: $mutex)`. Старый cwd-зависимый путь
  требовал обновления всех воркеров одновременно либо общего `RENESANS_WEBDAV_LOCK_DIR`.
- **Webhooks JSON storage (BC):** `JsonFileWebhookDeliveryStore` теперь по умолчанию ограничен
  `maxRecords=10000` и `terminalRetentionSeconds=604800` (7 дней; terminal-записи старше
  `updatedAt - retention` очищаются при `save()`), `JsonFileWebhookStore` —
  `maxEndpoints=10000`; прежнее неограниченное поведение доступно явным `null` в конструкторе.
  Формат файлов изменён на NDJSON-журнал (`meta`/`put`/`delete`), старый JSON-конверт
  мигрирует автоматически при первом открытии/операции; при повреждённой завершённой строке
  выбрасывается `WebhookStoreException`, оборванный хвост без `\n` восстанавливается.
- **Namespace/BC:** ServiceProvider'ы и прикладные команды перенесены из доменных пакетов в
  `Renesans\Bindings\<Domain>\*` (cache/logger/migrations/orm/queue/scheduler/csrf/events/features/
  filesystem/mailer/observability/rate-limit/security/session/webhooks/websocket; `Orm` также
  доступен как `Renesans\Bindings\Orm\Provider\OrmServiceProvider`). Старые FQCN всех
  перенесённых ServiceProvider'ов работают как BC-алиасы при установленном
  `renesans/application-bindings`; команды и `ConsoleKernel` алиасов не имеют. `ConsoleKernel`
  больше не в `renesans/console` и `renesans/console` не зависит от `renesans/application`.
- **Слои:** baseline `scripts/check-package-dependencies.php` пуст; `application-bindings` —
  единственный пакет, которому разрешено зависеть от `application`/`console`; `redis` переведён в
  `suggest` для 16 пакетов; `security` и `rate-limit` развязаны; `auth-storage` развязан с
  доменными пакетами. `application` теперь требует `renesans/runtime`.
- **Расширения:** `renesans/console` и `renesans/application` не требуют `ext-pcntl`;
  `renesans/event-loop` использует `pcntl` опционально (`suggest`); `queue:work`/`schedule:work`
  без `pcntl` работают без перехвата сигналов. `application`/`console`/`runtime`/тесты и CI
  обновлены под это.
- **HTTP/авторизация/рантайм:** `renesans/http` разделён на `renesans/http-core`,
  `renesans/http-server` и метапакет `renesans/http`; `renesans/auth-rbac` и
  `renesans/auth-contracts` выделены из `renesans/auth`; текущая корутина и цикл хранятся в
  Fiber-локальном контексте (`Loop::scoped()`, `Internal\CoroutineContext`, `WeakMap`) вместо
  статического `Coroutine::$current`; `EventLoop::tick()` 257→82 строк.
- **QUIC/HTTP-3/WebTransport:** `QuicConnection` (3581→1785 строк), `Http3Connection` (2236→1777),
  `Http2WebTransportSession` (2075→1134) декомпозированы внутренне (публичный API сохранён),
  `Http2WebTransportSession` переведена на общий слой `renesans/http2`; `quic` внутренне
  декомпозирован. HTTP/3 принимает аутентифицированные 0-RTT STREAM/запросы до завершения
  handshake (`QuicConnection::isEarlyDataAuthenticated()`, буферизация потоков до SETTINGS), а
  pre-auth Initial/Handshake STREAM по-прежнему не доставляются.
- **Декомпозиция без изменения API:** `HttpServer` 1169→290, DI `Container` 1920→551,
  `HttpKernel` 1190→185, `EntityManager` 2349→1108, `UnitOfWork` 1935→708, `AppServiceProvider`
  700→163, `S3Filesystem` 1107→377, `Denormalizer` 1168→47, `SchemaGenerator` 1657→128,
  `MetadataFactory` 1470→807, `XmlMappingLoader` 958→119, `RateLimitServiceProvider` 1470→31,
  `ObservabilityServiceProvider` 1335→36, `MailerServiceProvider` 1156→72,
  `FeaturesServiceProvider` 705→59; провайдеры RateLimit/Observability/Mailer/Features вынесены
  в 28 внутренних helper-классов (`Internal\*`). Длинные методы
  `OperationGenerator::buildOperation` 365→95, `RequestObjectValidator::validate` 232→44,
  `ResponseSerializer::send` 217→110, `PacketCipher::open` 232→77; дополнительно
  декомпозированы 15 методов >150 строк/CC ≥ 40 (включая `HttpClient`, `QPackDecoder`,
  `CertificateValidator`, `JsonStreamDecoder`, `DpopProof`, `RedisOptions`); внутренние классы
  вынесены в quic/http/openapi/serializer/filesystem/orph/билдеры провайдеров, публичные FQCN
  сохранены.
- **Тесты/CI:** CI запускает `composer validate --strict`, `deps:check`, `composer audit --locked`,
  `php -l`, PHPUnit с PCOV и coverage-гейтом, PHPStan level 8 по всем путям `phpstan.neon` —
  `src`, `packages` (включая `packages/*/tests` всех 76 пакетов), `skeleton/src`, корневые `tests`
  и `benchmarks/src` (baseline отсутствует), проверку гигиены кода
  (`scripts/check-code-hygiene.php`: пустой `catch` и `@` только с обоснованием или обработкой
  ошибки, временные allowlist для event-loop/coroutine удалены, `eval` только по allowlist
  `ProxyGenerator`, `unserialize` с `allowed_classes`), API-drift, PHP-CS-Fixer `--dry-run` по
  всему проекту, MkDocs `build --strict` и `thresholds-check` с `run-http-client.php --h2c --quick`.
  Глобальный PHP-CS-Fixer отформатировал проект (`@PSR12`, включая тесты пакетов и корневые
  тесты), dry-run проходит по всем файлам. `packages/security` объявляет все тестовые зависимости
  (`renesans/application`, `application-bindings`, `config`, `cookie`, `jwt`, `rate-limit`,
  `webauthn`) в `require-dev`, поэтому тесты пакета разрешаются и запускаются автономно.
  `PasswordAlgorithm` проверяет доступность Argon2i (тесты пропускаются,
  если его нет; дефолт — Argon2id); `packages/server` корректно ждёт запись/закрытие.
- **Бенчмарки:** `run-packages.php --only=...` пишет частичный
  `packages-<only>-latest.json` и не перезаписывает полный `packages-latest.json`; `run-micro.php
  --self-test` проверяет медиану для чётных/нечётных раундов; QUIC/WebTransport quick — 3 раунда,
  full — 5; добавлены `quick_min_ops_per_sec` для `latest.json`/`servers-latest.json`,
  `allow_skipped`/`allow_missing` для `ws_echo_openswoole` и dev-server watcher-сценариев;
  документация JIT-паритета (`opcache.jit=tracing`, `jit_buffer_size=128M`).
- **Skeleton:** `APP_KEY` (≥32 символа) пробрасывается в `DatabaseTwoFactorStore` через `Encrypter`
  и в `TwoFactorOptions::$recoveryPepper`; без ключа 2FA fail-closed.
  `auth-passkeys`/`auth-storage-*` добавлены в манифесты.
- **Схемы и миграции:** `QueueSchema::upgrade(ConnectionInterface, ?Closure $onWarning)` идемпотентно
  добавляет колонку `metadata` (SQLite/PostgreSQL/MySQL), создаёт отсутствующие обычные/уникальные
  индексы и вызывается из `create()`; при дублях `(queue, unique_id)` данные сохраняются, индекс не
  создаётся, предупреждение уходит в `$onWarning`/`error_log`. `AuthSchema::upgrade(ConnectionInterface,
  bool $deduplicateUniqueIndexes = false, ?Closure $onWarning = null)` теперь создаёт отсутствующие
  таблицы (включая `auth_remember_token_consumed`), добавляет все новые колонки (`dpop_jkt`,
  `require_pushed_authorization_requests`, `jwks`, `email`, `validator_hash`) и все индексы/unique-индексы;
  дубли `user_id` по умолчанию не удаляются (индекс не создаётся + warning), явный opt-in
  `deduplicateUniqueIndexes: true` удаляет старые дубли (оставляет newest по `expires_at DESC,
  created_at DESC`, сообщает количество). До `upgrade()` OAuth2/email-хранилища fail-closed на
  legacy-строках, после — legacy-строки читаются с `null`/`false`/`[]`.
- **Шифрование/ключи:** `Key::derive(string $secret, string $salt = '', KeyDerivation $derivation =
  KeyDerivation::V2)` — `V2` (дефолт) передаёт соль в HKDF `salt`; добавлены `KeyDerivation::V1Legacy`,
  `Key::deriveLegacy()`, `KeyRing::fromLegacySecrets()`, `Encrypter::fromSecret(..., KeyDerivation)` и
  помощник миграции `KeyRingMigrator::fromSecrets()` (`decrypt`/`decryptPayload` с fallback на legacy
  и `reencrypt`/`reencryptPayload` в текущий формат). **Breaking:** старые шифротексты `KeyRing::fromSecrets()`
  (любая соль, включая `''`) и `Encrypter::fromSecret()`/`Key::derive()` с непустой солью по умолчанию
  не читаются (`DecryptionException`/`KeyNotFoundException`); `Key::derive($secret)`/`Encrypter` с пустой
  солью совместимы. `JsonFileSecrets` оборачивает все ошибки чтения/JSON/расшифровки в
  `SecretsException` (`previous` сохраняется), отклоняет symlink; `EncryptedPayload::fromString()`
  ограничивает длину входа (~22 MB).
- **2FA/recovery/TOTP:** recovery-коды переведены на HMAC-SHA256 `r1$<salt>$<hmac>` с pepper
  (`RecoveryCodeManager(..., ?string $pepper)`, `RecoveryCodeOptions::$pepper`,
  `TwoFactorOptions::$recoveryPepper`; дефолтный pepper — `renesans-recovery-code-v1`), legacy
  Argon2/bcrypt-хеши читаются через `PasswordHasher`; новые `r1$`-хеши не понимает старый код
  (rolling/откат). `TwoFactorOptions` получил throttle-опции `maxVerificationAttempts=10`,
  `verificationDecaySeconds=60`, `maxEnrollmentAttempts=10`, `enrollmentDecaySeconds=60`:
  `verify()`/`verifyTotp()`/`verifyRecoveryCode()`/`confirmEnrollment()` теперь бросают
  `TooManyAttemptsException` после лимита (раньше возвращали `false`), успешная проверка сбрасывает
  счётчик; `TwoFactorManager`/`create()` принимают опциональный `ThrottleStoreInterface`
  (`InMemoryThrottleStore` по умолчанию, `RedisThrottleStore` для нескольких воркеров).
  TOTP-секреты в `DatabaseTwoFactorStore`/`RedisTwoFactorStore` шифруются callbacks/AAD; старые
  base64/plaintext-секреты не читаются (нужен re-enrollment или одноразовая миграция с известным
  старым ключом), `APP_KEY`/callbacks должны быть стабильными.
- **Пароли:** `PasswordHasher::hash()` для bcrypt бросает `PasswordException` на пароль >72 байт;
  добавлены `PasswordPolicy::fromHasherOptions()`/`forHasher()` (bcrypt → `maxBytes: 72`),
  `PasswordResetManager` по умолчанию использует `PasswordPolicy::forHasher($hasher)`;
  `PasswordResetManager` принимает опциональные `$revokers`/`addRevoker(callable)` (вызываются после
  смены пароля).
- **API-токены/авторизация:** `ApiTokenOptions::$defaultTtl` по умолчанию `2592000` (30 дней; явный
  `null` — без TTL; ранее дефолт был `null`), `ApiToken::restrictsPermissions()` возвращает `true`
  для пустого списка. `Gate::allows()/allowsWithPermissions()`: permissions больше не короткозамыкают
  ability-callback/политику — callback/политика авторитетны, `allowsPermission()` только fallback;
  `AuthContext::hasRole()` для API-токена требует permission `role:<role>` или `*`. В `AuthContext`
  документация и поведение синхронизированы.
- **Email verification:** `EmailVerificationManager::request(string $userId, ?string $email = null)`
  сохраняет нормализованный email в токене; `verify(string $plainToken, ?string $expectedEmail = null)`
  сверяет его case-insensitive (несовпадение → `null` + audit `email_mismatch`); legacy-токены с
  `email = null` после `AuthSchema::upgrade()` читаются без проверки email.
- **Cookie/сессии/CSRF:** `Cookie::$secure` по умолчанию `true` (было `false`; для HTTP-dev явный
  `secure: false`), `partitioned: true` требует `secure: true` (`InvalidCookieException`).
  `CookieSigner` v2: `sign()`/`verify()`/`unsign()` принимают `?string $context` (v2 только с
  контекстом, v1 — без), `signCookie()` всегда выпускает v2 с контекстом `name`/`path`/`domain`/`purpose`,
  `verifyCookie()` по умолчанию принимает только v2; legacy v1 fallback включается явно
  `new CookieSigner($secrets, allowLegacyV1: true, legacyV1Until: ?int)` (только при пустом `purpose`,
  с логированием; по умолчанию выключен); raw `sign()`/`verify()` без context остаются v1.
  При rolling-деплое старые ноды не проверят v2-cookies. `SessionGuard::login()`/`logout()` теперь
  вызывают `Session::regenerateCsrfToken()` (старый `X-CSRF-Token`/`_token` после входа/выхода даёт
  `403`; клиенту нужен новый токен). Встроенные session-хранилища берут per-session lock (ожидание
  до 5 с, затем `SessionStoreException`), ротация пишет новый ID до удаления старого.
- **Сжатие/кэш/HTTP-дефолты:** `ResponseCacheOptions::$requireExplicitCacheability = true` — без
  явного `public`/`max-age`/`s-maxage` ответ не кешируется (opt-out `false`); `StaticFileHandlerOptions::$nosniff
  = true` (`X-Content-Type-Options: nosniff`, opt-out `false`); `HttpServerOptions::$maxMultipartFieldBytes
  = 1048576` (1 MiB на не-file поле multipart, превышение — `413` в HTTP/1.1 и HTTP/2);
  `ExceptionMapper` маппит framework-исключения по FQCN allowlist, не пробрасывает headers/message
  чужих исключений по short-name duck-typing и в production отдаёт generic `detail` (чужие
  исключения с `getStatusCode()` получают только числовой статус); имена route-параметров `_*`
  запрещены, top-level параметры не перезаписывают существующие атрибуты запроса.
- **OpenAPI/WebSocket/WebDAV/WebAuthn:** `OpenApiValidationOptions::$allowUndocumentedRoutes = false` —
  недокументированные маршруты в `enforce` отклоняются Problem Details (`true` отключает проверку).
  WebSocket same-origin проверяет и схему (`http`/`https`) в дополнение к хосту/порту (за
  TLS-прокси с plaintext `ws://` и `Origin: https://...` нужен явный `allowedOrigins`), добавлен
  `WebSocketOptions::$writeTimeout = 1.0` сек, ошибки/таймаут записи закрывают соединение. WebDAV:
  `LocalDavBackend` ETag из метаданных (`dev/ino/size/mtime/ctime`) вместо MD5 содержимого (старые
  ETag-кэши дают `200` вместо `304`), `DavServerOptions::$maxUploadBytes = 64 MiB` (`413`
  `PayloadTooLargeException`), `Internal\FileMutex` использует per-scope lock-файл (rolling-предупреждение),
  строгая валидация `Destination`/XML NCName/путей, `AtomicPropertyStoreInterface::update()` для
  `PROPPATCH`, temp-файлы `.renesans-*` скрыты. WebAuthn: `x5c` без `x5cValidator` отклоняется
  `UnsupportedAttestationException` (fail-closed; явный dev opt-in `WebAuthnOptions::$allowUnverifiedX5c`),
  в `skeleton` включён `userVerification=required`.
- **OAuth2/OIDC/JWT:** OAuth2Client требует HTTPS для endpoint'ов (`allowInsecureHttp` только loopback/dev),
  non-redirecting/address-filtering PSR-18 клиент (или dev `allowUnsafeRedirectingClient`), отклоняет
  `3xx`; `RedisTokenStore` refresh TTL по умолчанию 30 дней; Redis state/token stores требуют
  `encryptionKey` (fail-closed; dev opt-in `allowPlaintext`). OAuth2Server: `defaultScopes=[]`
  (least privilege при отсутствии `scope`), introspection по умолчанию только собственные токены
  (`introspectionAllowCrossClient=false`), `introspectionClients` allowlist сохранён; device
  verification требует `csrf_token` для cookie-сессий (same-origin `Origin`/`Referer`), PAR/device
  rate-limit 60/60с, `requestObjectLeeway` по умолчанию `0` (было `300`), JARM требует `typ`,
  `tokenEndpointAuthMethod` валидируется, секреты клиентов хешируются Argon2id (legacy sha256
  читается), отзыв refresh-токена отзывает семейство. OIDC UserInfo требует `sub`/совпадение при
  известном subject (`UserInfoException`); OIDC клиенты строго HTTPS/allowlist/интерфейсы. JWT:
  отклоняются `crit`, дубликаты JSON-ключей и токены >262144 байт; `InMemoryJwtRevocation`
  идентифицирует `jti` хешем issuer+audience+jti; `issue()/encode()` принимают optional `$typ`.
- **HTTP/2:** `Settings::$maxConcurrentStreams` по умолчанию `UNLIMITED` (`0xFFFFFFFF`, было `0`);
  `Settings::fromFrame()` на `SETTINGS ACK` бросает `ProtocolException` вместо возврата defaults
  (проверяйте `Settings::isAck()` до `fromFrame()`).
- **Почта/БД/TLS/платформа:** SMTP `AUTH` без STARTTLS/TLS запрещён по умолчанию
  (`SmtpOptions::$allowInsecureAuth=false`, dev opt-in `true`); PostgreSQL/MySQL по умолчанию
  `verify-full` для удалённых хостов, Redis/MongoDB включают TLS для удалённых хостов (явные
  dev opt-out `sslmode=disable`/`allowInsecure=true`/`tls=false`); MySQL `caching_sha2_password`
  full auth по plaintext требует TLS/`allow_public_key_retrieval`. `renesans/http-core` теперь
  **обязательно** требует `ext-zlib` (`composer install` без zlib падает); `ext-openssl` у
  `database-postgres`/`database-mysql`/`mongodb` переведён в `suggest` (TLS по умолчанию требует
  расширение в runtime). Новые runtime-зависимости пакетов: `auth-audit → security`,
  `cookie → jwt`, `session → coroutine`, `oauth2-client → http-client + network-policy`,
  `testing-phpunit → webhooks` и др. — граф зависимостей/офлайн-сборки обновлён.
- **Корутины/бенчмарки:** `Deferred::whenSettled()` возвращает `int` (id подписки; `0` для уже
  settled; отписка `unsubscribeHandler(int)`) вместо `void` — возврат обычно игнорируется.
  `benchmarks/thresholds.json` версии `2`: у каждого порога обязательны `min_ops_per_sec` и
  `quick_min_ops_per_sec`, добавлены `max_memory_peak_bytes`/алиасы (`max_rtt_p99_ms`);
  `check-thresholds.php --quick` стал legacy-override и игнорируется для отчётов с `config.quick`/
  `config.mode` (режим берётся из метаданных отчёта), `--require-services`/`CI_REQUIRE_BENCH_SERVICES=1`
  превращают skipped/missing в FAIL, непустые warnings/non_2xx/socket_errors и p99/rounds/JIT/mode
  нарушения дают FAIL, legacy-отчёты получают full-пороги и WARN. Новые поля/имена отчётов
  (`run_id`, `*-run-<run_id>.json`, `*.manifest.json`, `packages-<only>-latest.json`,
  `environment`/`git_commit`/`host` и метрики раундов) — старые внешние скрипты, читающие
  timestamp-файлы/JSON или рассчитывающие на старое поведение `--quick`, требуют миграции.
- **Наблюдаемость/данные:** `OtlpExporterOptions::$allowInsecureHttp=false` (plaintext OTLP на
  non-loopback запрещён), `TracingMiddleware` не включает query/userinfo в `http.url` (дашборды/
  алерты по query требуют обновления), health/metrics endpoints отвечают `405` на POST (только
  GET/HEAD); `DatabaseTokenStore` требует callbacks encryption (AEAD v2, legacy plaintext v1 читается
  при callbacks и перезаписывается в v2; без callbacks конструктор падает, Dev opt-in
  `allowPlaintext`). `ReflectionCache` формат версии 3 и OpenAPI-кэш в JSON-конверте с SHA-256
  исходника — старые кэши пересобираются автоматически.

- **Runtime command workers (BC):** фиксированный fallback готовности 0.15 с удалён. Command-воркер по умолчанию становится `Ready` только после реального подтверждения: создание файла из `RENESANS_READY_FILE` (или `ERR <текст>`), строка `READY`/`ERR <текст>` в stdout/stderr, либо появление слушающего TCP/IPv6/Unix-сокета у процесса/потомков. Неподтверждённый воркер остаётся `Starting`, по `startupTimeout` убивается и перезапускается; при reload старый воркер продолжает работать до готовности нового (или port-conflict `ERR`, по которому слот освобождается для повтора). Legacy-командам без readiness-протокола нужен явный opt-in `RuntimeOptions($commandReadyFallback: <секунды>)`: он помечает воркер `Ready` с предупреждением `command worker marked ready without confirmation`. Тестам/фикстурам с command-воркерами без сокета теперь нужен `RENESANS_READY_FILE`/opt-in.

- **Бенчмарки/CI (шумный хост и shared runner):** `check-thresholds.php` на шумном отчёте
  (`environment.noisy=true` или `load_per_cpu` не ниже порога) понижает нарушения throughput/p99/
  `max_stdev_percent` до `WARN` (флаг `--fail-on-noisy` сохраняет `FAIL` для dedicated runner'ов),
  при этом ошибки/`non_2xx`/`socket_errors`/`warnings`/память/`rounds`/JIT/режим/
  `--require-services` всегда дают `FAIL`. Quick-пороги откалиброваны под разнородные shared
  CI runner'ы (введены `quick_max_rtt_p99_ms` для SQLite/ODM/Manticore и
  `max_stdev_percent=30` для `http2_multiplex`), `run-http2.php` проверяет
  `min_round_max_streams_at_start` по каждому раунду, benchmark-коннекторы MySQL передают
  `allow_public_key_retrieval => true` только для бенчмарков (production-дефолт не изменён).

### Security

- **Device verification CSRF/Origin:** `DeviceVerificationEndpoint` больше не генерирует случайный per-process CSRF-секрет: без `deviceVerificationCsrfSecret`/`csrfSecret` или `csrfValidator` конструктор fail-closed (`InvalidArgumentException`). Для cookie-сессий `approve/deny` всегда требуют валидный `csrf_token` (или callback), строгую same-origin проверку `Origin`/`Referer`/`Sec-Fetch-Site`; отсутствие всех origin-заголовков у браузерного запроса отклоняется 403 (явный `allowOriginlessBrowserRequests: true` только для тестов/CLI). Non-browser-клиенты используют `csrf_token` из GET, `csrfValidator` или доверенный атрибут `deviceVerificationVerified=true`; документировано в README.
- **OAuth2/OIDC Redis storage:** `RedisTokenStore`, `RedisAuthorizationStateStore`, `RedisOidcAuthorizationStateStore` now fail closed by default and require an `encryptionKey` (AEAD XChaCha20Poly1305 via `renesans/encryption`, `enc:`-формат, plaintext-подмена отклоняется); явный небезопасный opt-in для обратной совместимости — `allowPlaintext: true`. Обновлены примеры/README и бенчмарки; без ключа и без opt-in конструктор бросает `InvalidArgumentException`.
- **QUIC:** frame-level enforcement по encryption level (нарушение — `PROTOCOL_VIOLATION`);
  application callbacks только после handshake/валидации 0-RTT; HTTP/3 `onRequest` только после
  ready; серверный `QuicConnection` стартует с `addressValidated=false`, anti-amplification 3×
  работает и без Retry; `QuicServer` по умолчанию `requireRetry=true`, per-IP token-bucket
  rate-limit 100 pps/burst 200, `maxConnections=1024`, `maxConnectionsPerPeer=8`, отбрасывание
  коротких/мусорных Initial, callbacks только после валидации.
- **QUIC TLS/revocation:** `FetchUrlPolicy` для CRL/OCSP/AIA — HTTPS-only и только global
  unicast по умолчанию на общем `Renesans\NetworkPolicy\IpAddressPolicy` (`renesans/network-policy`):
  блокируются IPv4-mapped `::ffff:0:0/96`/translated `::ffff:0:0:0/96`,
  NAT64 `64:ff9b::/96`/`64:ff9b:1::/48`, 6to4 `2002::/16`, Teredo `2001::/32`, ORCHID/ORCHIDv2,
  documentation `2001:db8::/32`/`3fff::/20`, AS112, SRv6, site-local `fec0::/10`, ULA/link-local/
  multicast и special-purpose IPv4 ranges (включая `192.31.196/24`, `192.88.99/24`,
  `192.175.48/24`), а также decimal/octal/hex формы IPv4; проверяются все A/AAAA-ответы DNS и
  выполняется IP pinning; private/loopback/file/http только явным opt-in, редиректы запрещены
  (`maxRedirects: 0`), rate-limit; hostname только по SAN (`allowCommonNameFallback` — явный
  legacy opt-in); неподдерживаемые critical extensions отклоняются; отзыв проверяется для leaf
  и промежуточных CA; `allowInsecureRevocationUrls` только явно. Для 0-RTT в multi-worker —
  `ServerTicketStore::forMultiWorker()`/`requireSharedReplayCache: true` (fail-fast на in-memory).
- **Web:** CORS `allowedOrigins=['*']` + `allowCredentials=true` бросает
  `InvalidArgumentException`; OIDC требует HTTPS для issuer/endpoints, хосты endpoint'ов — хост
  issuer или `allowedEndpointHosts`, `allowInsecureHttp` только loopback/dev; `renesans/oidc`
  требует `renesans/http-client`, оборачивает `HttpClient` с `followRedirects=false`/
  `maxRedirects=0` и `EndpointAddressPolicy` (`addressFilter`, только global unicast на общем
  `IpAddressPolicy`), требует от произвольного PSR-18 клиента одновременно
  `NonRedirectingHttpClientInterface` и `AddressFilteringHttpClientInterface` (ему через
  `withAddressFilter()` передаётся `EndpointAddressPolicy`; marker-only отклоняется без dev-флага
  `allowUnsafeRedirectingClient: true`), все `3xx` отклоняются; cached/injected metadata
  перевалидируется под issuer/текущие опции через `PolicyAwareDiscoveryCacheInterface::getForPolicy()`
  (сохранённые в записи `allowed_endpoint_hosts`/`allow_insecure_http` игнорируются, отравленная/
  несовпадающая запись удаляется; прямой `get()` валидирует под безопасную политику — endpoints
  только на хосте issuer, без `http://`). Повторная обёртка уже обёрнутого транспорта не ослабляет
  политику: `allowInsecureHttp` может только ужесточаться (`true` → `false`), для чего создаётся
  транспорт со строгим фильтром адресов. WebSocket Hub
  fail-closed (`allowAnonymous: false`). Webhooks: HMAC-SHA256 подпись привязана к `webhookId`
  (`v1=<hex>`/`webhookId.timestamp.payload`), legacy-подпись только `allowLegacySignatures: true`,
  replay store, редиректы/`3xx` отклоняются, произвольный PSR-18 клиент отклоняется без
  `SafeWebhookHttpClientInterface`/`HttpClient` (dev-флаг `allowUnsafeRedirectingClient`), IP
  pinning через `addressFilter`; `SafeWebhookUrlPolicy` использует общий `IpAddressPolicy`.
- **Данные/кэши/клиенты:** PostgreSQL/MySQL по умолчанию `verify-full` для удалённых хостов
  (`disable` для loopback/Unix; `allowInsecure`/`sslmode=disable` — явный dev opt-out); Redis и
  MongoDB включают TLS для удалённых хостов (`tls=false` — dev opt-out); JWT пиннит `alg`/`typ`
  и отклоняет `none`/несовпадение; Qdrant/Manticore/S3 требуют HTTPS по умолчанию
  (`allowInsecureHttp` — явный dev opt-in); `ConfigCache` хранит JSON-конверт (`format: 2`) без
  `include`/`require`/исполнения PHP, строго проверяет владельца/права `0700`/`0600`, отклоняет
  symlink и игнорирует старые PHP-кэши (требуется пересборка); проверка владельца требует
  `ext-posix` (`posix_geteuid()`), без него кэш fail-closed (`store()`/`compile()`/`load()` —
  `ConfigException`, `isFresh()` — `false`, `loadIfFresh()` — `null`), явный небезопасный opt-in
  `allowInsecureMissingPosixFallback(true)` использует `getmyuid()` + POSIX mode bits из
  `lstat()`; `ReflectionCache`/OpenAPI-кэш — `0700`/`0600`, без небезопасного
  `unserialize`/PHP-include; ConfigCache инвалидируется по env/конфигам.
- **Auth/2FA:** TOTP-секреты шифруются at rest через `SecretCipher` callbacks/AAD в
  `DatabaseTwoFactorStore`/`RedisTwoFactorStore`, без callbacks fail-closed (`TwoFactorException`),
  plaintext/base64 не читаются (re-enrollment/миграция); password reset/email verification
  выполняют одинаковую последовательность `save()` + один `deleteByTokenHash()` для известного и
  неизвестного пользователя (для неизвестного удаляется временный токен, для известного —
  несовпадающий probe-hash; timing/anti-enumeration); logger экранирует CR/LF/control-символы;
  remember-me атомарно расходует токен с tombstone-таблицей `auth_remember_token_consumed` и
  отзывает токены пользователя при reuse; Swagger UI зафиксирован на `swagger-ui-dist@5.36.0` с
  SRI.
- **Security-ревью:** закрыто 21/21 замечаний внутреннего ревью с регрессионными тестами;
  финальные остаточные пункты N-03..N-07 закрыты в sec-residual (общий `renesans/network-policy`,
  `AddressFilteringHttpClientInterface` для custom OIDC-клиентов, policy-aware discovery-кеш,
  fail-closed `ConfigCache` без `ext-posix`). Дополнительно закрыты R-01 (повторная обёртка
  OIDC-транспорта не ослабляет политику) и N-06 (тестовые зависимости `renesans/security`
  объявлены в `require-dev` для автономного запуска тестов). Это не гарантия отсутствия других
  уязвимостей (см. `SECURITY.md`).
- `ServiceAvailability` и CI включают строгий режим сервисов/расширений; `packages/server` больше
  не теряет ожидание записи/закрытия.

### Fixed

- `ConfigCache` fingerprint больше не зависит от всех `$_SERVER`/`$_ENV`/`getenv()`: отпечаток учитывает только реально запрошенные конфигурацией ключи (через трассировку `Env` и статический разбор `config/**/*.php`), значимые `APP_*`/`RENESANS_*` и прикладные префиксы, содержимое+mtime `.env`/`.env.local` и config/подключённых файлов; CLI/web с разными `HTTP_HOST`/`PATH`/`SHELL` используют один кэш, смена `APP_ENV`/релевантной переменной/файла инвалидирует, dev/prod не смешиваются; старый кэш `format: 2` без новых метаданных остаётся читаемым через `load()`, но считается stale и пересобирается; добавлены `Env::beginAccessTracking()`/`endAccessTracking()`/`accessedKeys()`/`accessedAll()`/`snapshot()`.
- SQL `DatabaseRefreshTokenStore`/`AuthSchema` сохраняют и восстанавливают `auth_time` refresh-токена (колонка `auth_time` c идемпотентным `upgrade()`); `auth_time` в ID Token при refresh сохраняется, legacy `NULL` даёт fallback `createdAt`/now.
- В `skeleton/composer.json` добавлены используемые пакеты auth-стека и `application-bindings`,
  `auth-audit`, `auth-passkeys`, `auth-storage-*`, `testing-phpunit`; корневой `autoload-dev`
  дополнен тестами новых пакетов.
- Синхронизированы требования к PHP в документации (CLI NTS, образ `php:8.6-cli`) и закреплены
  теги образов Qdrant/Manticore; документация обновлена под 76 пакетов (включая
  `renesans/network-policy`), namespace (включая
  BC-алиасы ServiceProvider'ов/`ClientIpRateLimitKeyResolver`), разделение HTTP/auth, Loop::scoped,
  security-дефолты (QUIC IPv6/IPv4 policy и HTTP/3 0-RTT, OIDC `AddressFilteringHttpClientInterface`
  и policy-aware discovery-кеш, JSON `ConfigCache` с fail-closed без `ext-posix`, timing-выравнивание
  reset/verification), гигиену кода и декомпозицию провайдеров, бенчмарки и CI; API Reference
  перегенерирован (новый пакет `network-policy`, изменённые OIDC/Config).
- **TLS non-blocking read (`feof()`/`SSL_pending`):** в read-путях TLS-клиентов `feof()` заменён
  на `Renesans\Coroutine\streamIsEof()` (`http-client/Internal/Connection`, `server/Connection`,
  `websocket` `Internal/StreamTransport`/`WebSocketClient`, `database-postgres`
  `PostgresConnection`/`Internal/TlsHandshake`, `database-mysql` `Internal/PacketStream`/
  `Internal/TlsHandshake`, `redis` `RedisConnection`/`Internal/TlsHandshake`, `mongodb`
  `Internal/Connection`/`Internal/TlsHandshake`, `mailer/Internal/SmtpConnection`, `quic`
  `WebTransport/Http2/StreamByteTransport`): `feof()` вызывает `SSL_peek()`, переносит уже
  полученную TLS-запись во внутренний буфер OpenSSL (`SSL_pending()`) и последующий
  `Io\Poll` wait мог зависнуть до таймаута; write-пути намеренно сохраняют `feof()` для
  активной проверки liveness peer'а.
- **HTTP-client HTTP/1.1:** при обрыве записи тела запроса (peer закрыл соединение/ошибка
  записи) клиент дожидается и возвращает уже полученный ранний HTTP/1.1-ответ вместо отказа;
  соединение не переиспользуется (тело не записано), `StreamClosedException` маппится в
  `TransportException`; `exchangeHttp1Head()`/`awaitHttp1Head()` разводят гонку чтения и записи.
- **Runtime reload:** запоздалый `READY` от воркера старого поколения больше не останавливает
  новый воркер в слоте (`stopRetiringInSlot()` только при `generation === $this->generation`),
  добавлен регрессионный тест `RuntimeReloadTest` с медленным reload-воркером.
- **Гонки сигналов (`SIGUSR2`/`SIGALRM`):** `HealthRegistry` (таймаут health-check) и
  `LeaseRenewer` (таймер продления lease) блокируют сигнал через `pcntl_sigprocmask` на время
  снятия/восстановления обработчика, отбрасывают отложенный сигнал и безопасно восстанавливают
  предыдущий handler/`pcntl_async_signals` — устранены гонки, когда снятие таймера перетирало
  новый/чужой обработчик.
- **Event loop:** `EventLoop::tickInternal()` учитывает непустую очередь microtasks в
  `readyImmediate`; resume-корутины, запланированные `runDueTimers()` в начале тика, больше не
  ждут следующего таймера/read-timeout (исправляло `stdev=142%` в `http2_multiplex`).
- **Тесты/бенчмарки:** `packages/server/tests/ConnectionCloseTest.php` и `ConnectionWriteTest.php`
  ограничивают TCP-буферы сокетов, чтобы тесты close/write не зависели от размера
  kernel-буферов; `run-http-client.php` фиксирует `first_error` для диагностики ошибок
  HTTP-клиентских сценариев; `run-http2.php` проверяет `min_round_max_streams_at_start` в каждом
  раунде (раньше — только максимум).

### Removed / Breaking changes

- **Device verification endpoint:** конструктор `DeviceVerificationEndpoint`/`OAuth2Server::deviceVerificationEndpoint()` теперь требует настроенный CSRF-секрет или `csrfValidator`; браузерные запросы без `Origin`/`Referer`/`Sec-Fetch-Site` требуют явного `allowOriginlessBrowserRequests: true` (тесты/CLI). Обновите конфигурацию/тесты, задав `deviceVerificationCsrfSecret` или callback.
- **OAuth2/OIDC Redis stores:** создание `RedisTokenStore`/`RedisAuthorizationStateStore`/`RedisOidcAuthorizationStateStore` без `encryptionKey` теперь требует явного `allowPlaintext: true` (BC-путь для dev/legacy, небезопасно для production).
- Команды и `ConsoleKernel` удалены из старых namespace/`renesans/console` — используйте
  `Renesans\Bindings\<Domain>\*` и `Renesans\Bindings\Console\ConsoleKernel` из
  `renesans/application-bindings` (пакет нужно подключать отдельно). Для ServiceProvider'ов
  старые FQCN сохранены как BC-алиасы через `autoload.files` в `renesans/application-bindings`.
- `Renesans\Security\ClientIpRateLimitKeyResolver` перенесён в
  `Renesans\RateLimit\ClientIpRateLimitKeyResolver`; старый FQCN сохранён как BC-алиас в
  `renesans/rate-limit`.
- `Renesans\Runtime\HttpServerWorker`/`TcpServerWorker` удалены — используйте
  `Renesans\Application\Runtime\*`; `Runtime` больше не принимает серверы напрямую без
  `WorkerInterface` или `$workerAdapter`.
- `Renesans\Testing\{ResponseAssertions,MailerTester,FakeMailer,FakeHttpClient}` требуют установки
  `renesans/testing-phpunit` (BC-алиасы); `Renesans\Testing` больше не тянет PHPUnit.
- `renesans/auth-storage` больше не содержит доменных `Database*Store` (установите нужный
  `auth-storage-*` адаптер; старые FQCN работают как BC-алиасы при его наличии).
- `Renesans\Auth\Passkeys\*` — новый namespace passkeys (`Renesans\Auth\Passkey*` — BC-алиасы при
  установленном `auth-passkeys`). `Renesans\Auth\Gate` — BC-алиас `Renesans\Auth\Rbac\Gate`;
  `Renesans\Auth\UserInterface`/`AuthException`/`AuthorizationException` — BC-алиасы
  `Renesans\Auth\Contracts\*` при установленных `auth-rbac`/`auth-contracts` (они приходят
  транзитивно с `renesans/auth`). `renesans/http` больше не содержит исходников: подключайте
  метапакет или явно `http-core`/`http-server`.
- **Breaking-предупреждения и обязательные миграции (подробности — в README/guides пакетов):**
  - **Encryption HKDF:** старые шифротексты `KeyRing::fromSecrets()` (все ключи, даже при `$salt=''`)
    и `Encrypter::fromSecret()`/`Key::derive()` с непустой солью не читаются по умолчанию; миграция —
    `KeyRingMigrator`/`Key::deriveLegacy()`/`KeyDerivation::V1Legacy` (`packages/encryption/README.md`,
    `docs/guides/encryption.md`).
  - **Auth/Queue schema:** на существующей БД выполните `AuthSchema::upgrade()`/`QueueSchema::upgrade()`
    (идемпотентно создают таблицу `auth_remember_token_consumed`, колонки `dpop_jkt`/`jwks`/`email`/
    `validator_hash`/`metadata` и индексы; дубли по умолчанию сохраняются с предупреждением, явная
    дедупликация — `deduplicateUniqueIndexes: true`). До миграции OAuth2/email-хранилища fail-closed,
    `DatabaseQueueDriver::push()` на старой таблице падает SQL-ошибкой.
  - **Cache:** `RedisStore` использует namespace `store:<hash(prefix)>:` и не читает/не удаляет старые
    ключи (нужен одноразовый `SCAN`+`DEL`/явный старый `prefix`); дефолт `cache.prefix` изменён с
    `renesans:` на `renesans:cache:` (старые файловые кэши/Redis-ключи — miss/сироты), пустой prefix
    запрещён.
  - **Cookie/CSRF:** `Cookie::$secure` по умолчанию `true` (HTTP-dev — явный `secure: false`);
    `CookieSigner::signCookie()` пишет v2-токены, которые не понимают старые ноды (rolling-деплой);
    `verifyCookie()` по умолчанию не принимает legacy v1-cookies — для миграции явно задайте
    `allowLegacyV1: true`/`legacyV1Until`; `SessionGuard::login()/logout()` ротируют CSRF-токен —
    клиенту нужен новый токен. Добавлен `SessionStoreUserInterface::destroyForUser()` +
    `SessionManager::destroyForUser()` для File/Redis/InMemory (используется password-reset
    revoker-ом в skeleton вместо file-only сканирования).
  - **2FA/password:** recovery-коды `r1$` с pepper не понимает старый код, Argon2 читается только как
    legacy; throttle бросает `TooManyAttemptsException`; bcrypt-пароль >72 байт — `PasswordException`;
    TOTP base64/plaintext-секреты требуют re-enrollment/миграцию, `APP_KEY` стабилен.
  - **Auth defaults:** `ApiTokenOptions::$defaultTtl` теперь 30 дней (`null` — явный opt-out);
    `Gate` callback/политика авторитетны (permissions — fallback), `hasRole()` API-токена требует
    `role:<role>`/`*`; `EmailVerificationManager` привязывает токен к email.
  - **Proxy/HTTP/Web:** `ClientIpResolver` по умолчанию `HEADER_STRICT` (при конфликте семейств
    заголовки не доверяются, fallback `X-Real-IP` убран — задайте `HEADER_X_FORWARDED`/`HEADER_FORWARDED`);
    `HandlerRegistry` не инстанцирует классы по имени без явного `new HandlerRegistry(true)`;
    `ResponseCacheMiddleware` требует явной cacheability (`requireExplicitCacheability: false` — opt-out);
    `StaticFileHandler` добавляет `nosniff`; `HttpServerOptions::maxMultipartFieldBytes=1 MiB` (`413`);
    `OpenApiValidationOptions::allowUndocumentedRoutes=false`; `ExceptionMapper` строгий FQCN-allowlist;
    route-параметры `_*` запрещены; WebSocket same-origin сравнивает схему + `writeTimeout=1.0`;
    WebDAV ETag метаданный, `maxUploadBytes=64 MiB`, новый scoped lock-файл; WebAuthn `x5c` без
    validator — fail-closed (`allowUnverifiedX5c` — явный dev opt-in); HTTP/2 `Settings` default
    `maxConcurrentStreams=UNLIMITED`, `fromFrame(ACK)` — `ProtocolException`.
  - **OAuth2/JWT/DB/прочее:** OAuth2 least-privilege `defaultScopes=[]`, introspection own-only,
    device CSRF, PAR/device rate-limit, `requestObjectLeeway=0`, JARM `typ`, Argon2id client secrets;
    OAuth2Client HTTPS-only/non-redirecting/address-filtering/3xx reject, Redis refresh TTL 30 дней,
    Redis stores требуют `encryptionKey`; JWT отклоняет `crit`/дубликаты/длинные токены; SMTP AUTH
    без TLS запрещён; DB/Redis/Mongo TLS по умолчанию; `http-core` требует `ext-zlib`; benchmarks
    thresholds v2 и новая семантика `--quick`/метаданных отчётов; `Deferred::whenSettled(): int`;
    `DatabaseTokenStore` encryption v2.
