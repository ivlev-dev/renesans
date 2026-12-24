# Changelog

Все заметные изменения проекта Renesans документируются в этом файле.

Формат основан на [Keep a Changelog](https://keepachangelog.com/ru/1.1.0/),
проект следует [Semantic Versioning](https://semver.org/lang/ru/).

> Примечание: git-теги/релизы для версий пока не публиковались, поэтому ссылки на GitHub
> Releases/compare не используются. Раздел `[Unreleased]` описывает изменения после базовой линии
> пакетов `0.1.0`.

## [Unreleased]

Изменения после базовой линии `0.1.0`: 76 пакетов вместо 60, развязка слоёв через
`renesans/application-bindings`, разделение HTTP и auth/RBAC на пакеты, Fiber-локальный
контекст loop/корутин, новые SQL/auth-пакеты, декомпозиция крупных классов и security
hardening по умолчанию.

### Added

- Новые пакеты (итого **76**):
  - `renesans/network-policy` — общая SSRF/IP-политика `Renesans\NetworkPolicy\IpAddressPolicy`
    (только global unicast; IPv4/IPv6 special-purpose, IPv4-mapped/translated, NAT64, 6to4,
    Teredo, ULA/link-local/site-local/multicast); используется `FetchUrlPolicy` (`quic`),
    `EndpointAddressPolicy` (`oidc`) и `SafeWebhookUrlPolicy` (`webhooks`).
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
- `scripts/check-coverage.php` — coverage-гейт CI (`--min-total=80`, `--min-critical=70`;
  критичные пакеты `http-core`, `http-server`, `http2`, `quic`, `jwt`, `auth`, `security`,
  `application-bindings`, `auth-audit`, `auth-storage`/`auth-storage-*`, `testing-phpunit`).
- `scripts/check-code-hygiene.php` — проверка гигиены `packages/*/src` в CI (`static-analysis`):
  пустой `catch` только с комментарием-обоснованием, `@`-подавление только с комментарием на
  той же/предыдущей строке, языковой `eval()` запрещён вне allowlist
  (`packages/orm/src/Internal/ProxyGenerator.php`), `unserialize()` обязан указывать
  `allowed_classes` и не может разрешать `allowed_classes => true`. Временные allowlist для
  `catch`/`@` (event-loop/coroutine) удалены: все случаи обоснованы комментариями, allowlist
  остался только для `eval`.
- BC-алиасы: все перенесённые ServiceProvider'ы сохранены под старыми FQCN через
  `src/aliases.php` (`autoload.files` в `renesans/application-bindings`), а
  `Renesans\Security\ClientIpRateLimitKeyResolver` — как алиас
  `Renesans\RateLimit\ClientIpRateLimitKeyResolver` в `renesans/rate-limit`.
- `SafeWebhookHttpClientInterface`, `WebhookReplayStoreInterface`/`InMemoryWebhookReplayStore`,
  `WebhookAddressPolicyInterface`; `WebhookConsumerVerifier` проверяет привязку `webhookId`,
  replay-защиту и legacy opt-in `allowLegacySignatures`.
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

### Changed

- **Namespace/BC:** ServiceProvider'ы и прикладные команды перенесены из доменных пакетов в
  `Renesans\Bindings\<Domain>\*` (cache/logger/migrations/orm/queue/scheduler/csrf/events/features/
  filesystem/mailer/observability/rate-limit/security/session/webhooks/websocket; `Orm` также
  доступен как `Renesans\Bindings\Orm\Provider\OrmServiceProvider`). Старые FQCN всех
  перенесённых ServiceProvider'ов работают как BC-алиасы при установленном
  `renesans/application-bindings`; команды и `ConsoleKernel` алиасов не имеют. `ConsoleKernel`
  больше не в `renesans/console` и `renesans/console` не зависит от `renesans/application`.
- **Слои:** baseline `scripts/check-package-dependencies.php` пуст; `application-bindings` —
  единственный пакет, которому разрешено зависеть от `application`/`console`; `redis` переведён в
  `suggest` для 13 пакетов; `security` и `rate-limit` развязаны; `auth-storage` развязан с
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
  и `benchmarks/src` (0 ошибок; baseline отсутствует), проверку гигиены кода
  (`scripts/check-code-hygiene.php`: пустой `catch` и `@` только с комментарием-обоснованием,
  временные allowlist для event-loop/coroutine удалены, `eval` только по allowlist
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
- **Skeleton:** `APP_KEY` (≥32 символа) пробрасывается в `DatabaseTwoFactorStore` через `Encrypter`;
  без ключа 2FA fail-closed. `auth-passkeys`/`auth-storage-*` добавлены в манифесты.

### Security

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

### Removed / Breaking changes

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
