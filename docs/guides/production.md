# Production deployment, релиз и масштабирование

Пакеты: [`renesans/runtime`](https://github.com/ivlev-dev/renesans/blob/main/packages/runtime/README.md),
[`renesans/application`](https://github.com/ivlev-dev/renesans/blob/main/packages/application/README.md),
[`renesans/http`](https://github.com/ivlev-dev/renesans/blob/main/packages/http/README.md) (метапакет),
[`renesans/http-core`](https://github.com/ivlev-dev/renesans/blob/main/packages/http-core/README.md),
[`renesans/http-server`](https://github.com/ivlev-dev/renesans/blob/main/packages/http-server/README.md),
[`renesans/server`](https://github.com/ivlev-dev/renesans/blob/main/packages/server/README.md),
[`renesans/auth-storage`](https://github.com/ivlev-dev/renesans/blob/main/packages/auth-storage/README.md),
[`renesans/observability`](https://github.com/ivlev-dev/renesans/blob/main/packages/observability/README.md),
[`renesans/mailer`](https://github.com/ivlev-dev/renesans/blob/main/packages/mailer/README.md),
[`renesans/queue`](https://github.com/ivlev-dev/renesans/blob/main/packages/queue/README.md),
[`renesans/scheduler`](https://github.com/ivlev-dev/renesans/blob/main/packages/scheduler/README.md),
[`renesans/filesystem`](https://github.com/ivlev-dev/renesans/blob/main/packages/filesystem/README.md),
[`renesans/encryption`](https://github.com/ivlev-dev/renesans/blob/main/packages/encryption/README.md),
[`renesans/security`](https://github.com/ivlev-dev/renesans/blob/main/packages/security/README.md).

## Сборка и релиз

1. Зафиксируйте зависимости (`composer.lock`) и соберите образ на базе `docker/php/Dockerfile`
   (PHP 8.6 CLI NTS + расширения) или собственный production-образ.
2. В production отключите dev-режим: не используйте `serve`/inotify, запускайте точку входа
   напрямую или через `renesans/runtime`.
3. Конфигурация задаётся окружением (`.env`/переменные контейнера); секреты не коммитьте
   (см. раздел «Секреты и окружение»). `Application` загружает `.env` без перезаписи уже заданных
   переменных окружения, затем `config/*.php`.
4. Убедитесь, что каталоги для логов, кэша и сессий доступны пользователю процесса; для
   многопроцессных/многоконтейнерных развёртываний используйте Redis/БД-хранилища сессий,
   auth-токенов, rate-limit и кэша.
5. Выполняйте миграции отдельным шагом релиза (`php bin/console migrate --dry-run`, затем `migrate`).
6. После запуска проверьте `/health`/readiness и метрики; при ошибке откатывайте образ и при
   необходимости миграции (`migrate:rollback`).

## Секреты и окружение

- Источник секретов в production — секрет-менеджер или переменные/смонтированные файлы оркестратора
  (`Docker secrets`, Kubernetes Secrets, `EnvSecrets`/`JsonFileSecrets` из `renesans/encryption`).
  `.env` допустим только для локальной разработки и не должен попадать в образ, репозиторий или
  логи; файл уже указан в `.gitignore`.
- `.env.example` в репозитории содержит только пустые обязательные переменные и инструкцию
  генерации. В `docker-compose.yml` пароли `POSTGRES_PASSWORD`, `MYSQL_PASSWORD`,
  `MYSQL_ROOT_PASSWORD`, `MONGO_PASSWORD` и `REDIS_PASSWORD` заданы через `${VAR:?}`: запуск без
  них невозможен, дефолтных/одинаковых паролей нет. Для локального dev сгенерируйте уникальные
  значения `openssl rand -hex 32` (команда — в [`installation.md`](installation.md)), для production
  используйте разные секреты для каждого сервиса и окружения и ротацию.
- `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://...`, `SESSION_SECURE=true`; не
  запускайте production-процесс с dev-`.env` или примером `skeleton/.env.example`. Приложение
  API-only (MIT, без шаблонизатора): статику и шаблоны не добавляйте в runtime, отдавайте через
  edge/веб-сервер, а наружу публикуйте только TLS-эндпоинт (reverse proxy/балансировщик или
  `TlsOptions` с `SIGHUP`/`SIGUSR1`-перезагрузкой сертификатов).
- Redis: обязательный `requirepass` (`REDIS_PASSWORD`), доступ только из приватной сети без
  публикации портов; healthcheck использует `REDISCLI_AUTH`, приложение получает пароль через
  `REDIS_PASSWORD`/конфиг соединения. `renesans/redis` по умолчанию включает TLS 1.2+/1.3 с
  проверкой цепочки/имени для удалённых хостов и оставляет plaintext только для loopback (явный
  `tls: false` — dev opt-out); для внешнего Redis укажите CA/mTLS (`tlsCaFile`/`tlsCert`/`tlsKey`),
  ACL (`AUTH username password`) и не отключайте `tlsVerifyPeer`/`tlsVerifyPeerName`. Для
  PostgreSQL/MySQL `sslmode` по умолчанию `verify-full` для удалённых хостов (loopback — `disable`);
  передайте `sslrootcert`/`sslcert`/`sslkey` для приватного CA/mTLS; явный `sslmode=disable`/
  `allowInsecure=true` — только dev. MongoDB по умолчанию включает TLS для удалённых хостов и
  поддерживает `tlsCAFile`/`tlsCertificateKeyFile`; используйте TLS + SCRAM-SHA-256 для
  внешних/облачных кластеров. Qdrant/Manticore/S3 требуют HTTPS (plaintext http — явный
  `allowInsecureHttp: true` только для localhost/dev).
- Секреты не логируйте и не передавайте в командную строку контейнеров, где они видны в
  `docker inspect`/`ps`; не допускайте `MAIL_MAILER=log` в production (он пишет тела писем и токены).

## Healthchecks, readiness и оркестрация

В `docker-compose.yml` healthcheck есть у всех сервисов: `postgres` (`pg_isready`), `mysql`
(`mysqladmin ping`), `mongo` (`mongosh` ping с аутентификацией), `redis` (`redis-cli ping` с
`REDISCLI_AUTH`), `qdrant` (TCP `6333`) и `manticore` (TCP `9306`/`9308`). Сервис `php` зависит от
них через `depends_on: condition: service_healthy`; для локального стека и CI используйте
`docker compose up -d --wait --wait-timeout 240`, затем `docker compose ps` — все сервисы должны быть
`healthy`.

TCP-healthcheck Qdrant/Manticore подтверждает только доступность порта, а не готовность индексов.
В production настройте liveness `/health/live` и readiness `/health/ready` (`ReadinessHandler`
регистрирует проверки БД, кэша и очередей и возвращает `503` при `fail`), не направляйте трафик на
инстанс до успешного readiness, применяйте миграции отдельным шагом до старта/раскатки новой
версии и перезагружайте воркеры через `SIGHUP`/`SIGUSR1` без простоя.

## Многопроцессный HTTP-сервер

`Runtime` — мастер-процесс на `pcntl`/`posix`: форкает воркеры, следит за готовностью через IPC,
перезапускает упавшие с экспоненциальным backoff, контролирует RSS и поддерживает rolling reload.

```php
<?php

declare(strict_types=1);

use Renesans\EventLoop\EventLoop;
use Renesans\Http\HttpServer;
use Renesans\Http\HttpServerOptions;
use Renesans\Http\Message\Response;
use Renesans\Logger\Logger;
use Renesans\Application\Runtime\HttpServerWorker;
use Renesans\Bindings\Logger\LoggerServiceProvider;
use Renesans\Runtime\Runtime;
use Renesans\Runtime\RuntimeOptions;
use Renesans\Server\ServerOptions;

$logger = new Logger('runtime', []);
$runtime = new Runtime(
    static function (int $workerId): HttpServerWorker {
        $loop = new EventLoop();
        $server = new HttpServer(
            '0.0.0.0:8080',
            new ServerOptions(reusePort: true),
            $loop,
            new HttpServerOptions(keepAliveTimeout: 15.0),
        );
        $server->setHandler(static fn (): Response => new Response(
            200,
            ['Content-Type' => 'application/json'],
            '{"status":"ok"}',
        ));

        return new HttpServerWorker($server, $loop, 10.0);
    },
    new RuntimeOptions(
        workers: 4,
        gracefulTimeout: 10.0,
        maxRestarts: 5,
        restartBackoff: 0.5,
        maxRestartBackoff: 10.0,
        memoryLimitMb: 256,
        memoryCheckInterval: 5.0,
        startupTimeout: 10.0,
        reloadTimeout: 30.0,
        maxReloadAttempts: 3,
    ),
    $logger,
);

exit($runtime->run());
```

Фабрика `Runtime` должна вернуть `Renesans\Runtime\WorkerInterface`; адаптеры
`Renesans\Application\Runtime\HttpServerWorker`/`TcpServerWorker` живут в `renesans/application`
(сам `renesans/runtime` не зависит от HTTP/TCP-серверов). Если фабрика возвращает `HttpServer`/
`TcpServer`, передайте 4-м аргументом конструктора `Runtime` callable `$workerAdapter`, который
оборачивает результат в `WorkerInterface`.

Каждый воркер создаёт собственный сервер с `ServerOptions(reusePort: true)`; Linux распределяет
входящие соединения по `SO_REUSEPORT`. Это работает для HTTP, WebSocket и TCP без общего
accept-процесса. Вместо фабрики можно передать команду воркера (строку или argv); воркер получает
`RENESANS_WORKER_ID` и `RENESANS_WORKER_GENERATION`. `Runtime` требует `ext-pcntl`/`posix`;
`Application`/`HttpKernel` без `ext-pcntl` работают без обработчиков сигналов.

### Сигналы

| Сигнал | Действие |
|--------|----------|
| `SIGTERM`, `SIGINT` | Graceful stop всех воркеров, ожидание до `gracefulTimeout`, затем `SIGKILL`, код возврата `0` |
| `SIGHUP` | Rolling reload: новые воркеры поднимаются и получают трафик, старые мягко завершаются |
| `SIGUSR1` | Перезагрузка TLS-сертификатов на месте без рестарта воркеров |

Повторный `SIGHUP` во время reload ставится в очередь. Повторный сигнал остановки в адаптерах
работает как форс-стоп. Rolling reload ограничен `reloadTimeout` (по умолчанию `30.0` с) и
`maxReloadAttempts` (по умолчанию `3`): при исчерпании дедлайна или попыток reload прерывается с
записью ошибки, а старые воркеры продолжают обслуживать слоты, где новое поколение не поднялось;
если новый воркер не может занять порт, старый мягко останавливается, чтобы освободить слот, и
запуск повторяется. `startupTimeout` нового поколения во время reload сначала освобождает слот,
а затем даёт новому дополнительное окно в пределах `reloadTimeout`.

### Перезапуски и лимиты

- Падение воркера: экспоненциальный backoff `restartBackoff * 2^n` с ограничением `maxRestartBackoff`.
- После `maxRestarts` мастер останавливает остальных и выходит с кодом `1`. По умолчанию
  `maxRestarts = 5`; неограниченные рестарты отключены — `null` отклоняется `RuntimeOptions`.
- Если воркер проработал дольше `restartResetSeconds`, счётчик рестартов слота сбрасывается.
- При превышении `memoryLimitMb` (RSS из `/proc/<pid>/status`) воркер мягко перезапускается без
  штрафного backoff.
- Зависший на старте воркер убивается по `startupTimeout`.
- В `ServerOptions` по умолчанию `allowInfiniteTimeouts: false`: полностью отключить все
  read/write/idle-таймауты можно только явным `allowInfiniteTimeouts: true`; переполнение буфера
  чтения закрывает соединение (`LimitExceededException`), а ошибки accept `EMFILE`/`ENFILE`
  обрабатываются экспоненциальным backoff без CPU-spin.

## TLS без рестарта

`TlsOptions` задаёт `localCert`, `localKey`, `passphrase`, `alpnProtocols` (`['h2', 'http/1.1']`),
`verifyPeer`, `ciphers`, `handshakeTimeout`. Сертификат можно обновить без разрыва соединений:

- `HttpServer::reloadTlsCertificates()` / `reload()` перечитывает файлы и обновляет SSL-контекст
  listen-сокета;
- `HttpKernel` перечитывает сертификаты по `SIGHUP`/`SIGUSR1` и поддерживает `http.shutdown_timeout`
  (по умолчанию `5.0`);
- `Runtime` по `SIGUSR1` рассылает сигнал готовым воркерам, адаптеры вызывают reload.

При ошибке чтения/валидации файлов бросается `ServerException`, старый контекст остаётся активным.

## Graceful shutdown приложения

`HttpKernel::run()` подписывается на `SIGTERM`/`SIGINT`, останавливает сервер с таймаутом,
отменяет watcher сигналов и вызывает `Application::shutdown()` в `finally`. `Application::shutdown()`
выполняет shutdown-колбэки в обратном порядке регистрации и закрывает DI-контейнер (освобождая
disposable-сервисы, пулы БД/Redis, логгеры).

## Наблюдаемость: health, метрики, трейсинг и access log

`renesans/observability` не требует внешних расширений и SDK: Prometheus-метрики и
OpenTelemetry-совместимый трейсинг с W3C `traceparent`/`tracestate` и OTLP/HTTP-экспортом
реализованы на чистом PHP поверх PSR-18.

```php
<?php

declare(strict_types=1);

use Renesans\Observability\AccessLog\AccessLogMiddleware;
use Renesans\Observability\AccessLog\AccessLogOptions;
use Renesans\Observability\Health\HealthRegistry;
use Renesans\Observability\Health\LivenessHandler;
use Renesans\Observability\Health\ReadinessHandler;
use Renesans\Observability\Metrics\MetricsHandler;
use Renesans\Observability\Metrics\MetricsMiddleware;
use Renesans\Observability\Metrics\MetricsRegistry;
use Renesans\Observability\Tracing\TraceContextPropagator;
use Renesans\Observability\Tracing\TracingMiddleware;
use Renesans\Observability\Tracing\TracerProvider;

$health = new HealthRegistry();
$health->register($databaseHealthCheck);
$health->register($cacheHealthCheck);

$metrics = new MetricsRegistry();
$tracer = (new TracerProvider())->getTracer('my-service', '1.0.0');
$propagator = new TraceContextPropagator();

$router->get('/health/live', new LivenessHandler());
$router->get('/health/ready', new ReadinessHandler($health));
$router->get('/metrics', new MetricsHandler($metrics));

$server->use(new TracingMiddleware($tracer, $propagator));
$server->use(new AccessLogMiddleware($logger, new AccessLogOptions(trustedProxies: ['10.0.0.0/8'])));
$server->use(new MetricsMiddleware($metrics));
```

`ReadinessHandler` возвращает `503` при статусе `fail` (и `200` для `ok`/`degraded`), скрывая
детали проверок по умолчанию; `MetricsRegistry` поддерживает counter/gauge/histogram и метки,
`MetricsMiddleware` считает `http_requests_total{method,route,status}` и
`http_request_duration_seconds{method,route}`, нормализуя пути и исключая health/metrics.
`TracingMiddleware` создаёт `SERVER`-спан с атрибутами `http.method`/`http.url`/`http.route`/
`http.status_code`, прокидывает `Span`/`SpanContext` в атрибуты запроса и возвращает `traceparent`
в ответе; `OtlpExporter` с `OtlpSpanExporter` батчево отправляет спаны на `<endpoint>/v1/traces`.
`AccessLogMiddleware` пишет JSON или logfmt с `request_id`, `client_ip` (с учётом trusted proxies),
`trace_id`/`span_id`, `duration_ms` и статусом. Рекомендуемый порядок middleware снаружи внутрь:
`Tracing -> AccessLog -> Metrics -> SecurityHeaders/Auth/RateLimit -> Router`. Health- и
metrics-маршруты удобно зарегистрировать обычными маршрутами `Router` и исключить из метрик и
access log (это поведение по умолчанию).

## Почта в production

`renesans/mailer` формирует MIME (текст/HTML, вложения, RFC 2047/2231), подписывает письма DKIM и
отправляет асинхронно по SMTP:

```php
<?php

declare(strict_types=1);

use Renesans\Mailer\Address;
use Renesans\Mailer\Dkim\DkimCanonicalization;
use Renesans\Mailer\Dkim\DkimOptions;
use Renesans\Mailer\Dkim\DkimSigner;
use Renesans\Mailer\Mailer;
use Renesans\Mailer\Transport\SmtpEncryption;
use Renesans\Mailer\Transport\SmtpOptions;
use Renesans\Mailer\Transport\SmtpTransport;

$transport = new SmtpTransport(new SmtpOptions(
    host: 'smtp.example.com',
    port: 587,
    encryption: SmtpEncryption::StartTls,
    username: 'user@example.com',
    password: $smtpPassword,
    timeout: 10.0,
    heloDomain: 'example.com',
));
$dkim = new DkimSigner(new DkimOptions(
    domain: 'example.com',
    selector: 'mail',
    privateKey: '/run/secrets/dkim-private.pem',
    headerCanonicalization: DkimCanonicalization::Relaxed,
    bodyCanonicalization: DkimCanonicalization::Relaxed,
));
$mailer = new Mailer($transport, new Address('noreply@example.com', 'Example'), $dkim);

$mailer->message()
    ->to('user@example.com')
    ->subject('Заказ оформлен')
    ->text('Ваш заказ оформлен.')
    ->html('<p>Ваш заказ оформлен.</p>')
    ->send();
```

Поддерживаются `SmtpEncryption::None`/`StartTls`/`Tls`, `AUTH PLAIN`/`LOGIN`/`Auto`, проверка
сертификата (`verifyPeer`/`verifyPeerName`/`caFile`/`allowSelfSigned`), лимиты
`maxResponseLineBytes`/`maxMessageBytes`. `AUTH` по незашифрованному соединению запрещён по
умолчанию (`SmtpException` на этапе `AUTH`); явный opt-in `allowInsecureAuth: true` — только
для локальной отладки. Ошибки приходят как `TransportException`/`SmtpException` с
этапом (`getStage()`) и кодом ответа. Автоматического retry на 4xx нет — повторяйте отправку через
`renesans/queue` или прикладной обработчик. В тестах и dev-окружении используйте `MemoryTransport`
(или `FakeMailer` из `renesans/testing`), `LogTransport` и `NullTransport`; `Bcc` не попадает в
MIME-заголовки и логи `LogTransport`.

## Фоновые задачи: события, очереди и планировщик

- [`renesans/events`](https://github.com/ivlev-dev/renesans/blob/main/packages/events/README.md) — `EventDispatcher::listen()`/`listenOnce()`/
  `subscribe()`, приоритеты, wildcard `user.*`, `NamedEvent`, остановка распространения
  `StoppableEventInterface`, строковые слушатели через `CallableResolver` и async-доставка на
  корутинах.
- [`renesans/queue`](https://github.com/ivlev-dev/renesans/blob/main/packages/queue/README.md) — `QueueManager`/`Queue`, драйверы
  `InMemoryQueueDriver`, `RedisQueueDriver` (Lua-операции), `DatabaseQueueDriver` + `QueueSchema`
  (SQLite/PostgreSQL/MySQL). `Worker` резервирует задачу с visibility timeout, повторяет с
  экспоненциальным backoff (`retryBackoff * multiplier^(attempts-1)`), после исчерпания
  `maxAttempts` пишет dead-letter, продлевает lease/visibility timeout долгой задачи через
  `QueueLeaseRenewalInterface` и поддерживает `requestStop()`, `maxJobs`, `maxTime`,
  `memoryLimitBytes`, `stopWhenEmpty`. Payload сериализуется только в JSON, без `unserialize`.
  `Renesans\Bindings\Queue\QueueServiceProvider` регистрирует сервисы/воркер из конфигурации, а
  команды `queue:work` (graceful `SIGTERM`/`SIGINT` при наличии `ext-pcntl`), `queue:failed`,
  `queue:retry`, `queue:flush` — управляют фоновыми воркерами и failed-задачами.
- [`renesans/scheduler`](https://github.com/ivlev-dev/renesans/blob/main/packages/scheduler/README.md) — `CronExpression` (5 полей, таймзона
  и DST), `Scheduler::runDue()` с атомарным `claimRun()` и блокировками `withoutOverlapping`;
  `RedisSchedulerStore` использует Lua для занятия минуты и `SET NX EX` для блокировки.
  Выполнение задачи ограничено `taskTimeoutSeconds` (по умолчанию `300.0` с; `null` — явное
  отключение): зависший `Future` прерывается и помечается `Failed`, блокировка освобождается, а
  тики демона продолжают работать. `Renesans\Bindings\Scheduler\SchedulerServiceProvider`
  регистрирует планировщик и задачи из `scheduler.tasks`, команды `schedule:run`, `schedule:list`,
  `schedule:work` (демон спит до следующей due-минуты и корректно завершается по
  `SIGINT`/`SIGTERM` при наличии `ext-pcntl`);
  альтернатива — системный cron с `runDue()`.

Воркеры очередей, Redis-хранилища планировщика и асинхронные обработчики должны работать внутри
корутин/`EventLoop` и корректно завершаться по сигналу (через `requestStop()`/`stop()`). Готовые
примеры systemd/supervisor и CLI — в [`queue-scheduler.md`](queue-scheduler.md).

## Файлы, шифрование и секреты

- [`renesans/filesystem`](https://github.com/ivlev-dev/renesans/blob/main/packages/filesystem/README.md) — единый `FilesystemInterface`:
  `LocalFilesystem` (атомарная запись, проверка symlink/root, signed URL через `UrlSigner`) и
  `S3Filesystem` для AWS S3/MinIO (path-style, префикс, AWS SigV4, presigned GET до 7 дней,
  `UploadManager` с лимитами/типами/безопасными именами). Для приватных бакетов отдавайте
  пользователю `temporaryUrl()`, а не публичный URL.
- [`renesans/encryption`](https://github.com/ivlev-dev/renesans/blob/main/packages/encryption/README.md) — AEAD XChaCha20-Poly1305 с
  envelope `v1:<kid>:<nonce>:<ciphertext>:<tag>`, AAD и `KeyRing` с ротацией/reencrypt; удаление
  старого ключа возможно только после перешифрования данных. Секреты — `EnvSecrets`,
  `CompositeSecrets`, `CachedSecrets`, `JsonFileSecrets` (значения `enc:` расшифровываются
  `Encrypter`), значения не логируются и не коммитятся в репозиторий.

## Чек-лист production

- `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL` с `https://`, dev-`.env` не используется;
- `.env` не коммитится; секреты уникальны для сервисов/окружений, хранятся в секрет-менеджере и
  не попадают в образ/логи; дефолтные пароли `renesans` и пустой Redis запрещены;
- Redis с `requirepass` (`REDIS_PASSWORD`), БД с сильными паролями и минимальными правами, порты
  БД/Redis/Qdrant/Manticore не опубликованы наружу; трафик к внешним хранилищам шифруется (TLS);
- наружу опубликован только TLS-эндпоинт (TLS 1.2+/1.3, HSTS), включены security headers
  (`SecurityHeadersMiddleware`: CSP/nonce, HSTS, Permissions-Policy) и корректные `trustedProxies`;
- приложение MIT/API-only: без шаблонизатора, статика/шаблоны — на edge; healthchecks всех
  зависимостей `healthy`, `/health/live` и `/health/ready` отвечают `200` до приёма трафика;
- `SessionOptions::default()` (`secure: true`, `httpOnly: true`, `SameSite=Lax`) и подписанные cookie;
- пароли — Argon2id (`PasswordHasher` по умолчанию), 2FA/passkeys для критичных аккаунтов;
- JWT — асимметричные алгоритмы/`KeySet`, короткий TTL, pinned `alg`/`typ`, revocation при
  необходимости;
- OAuth2 — confidential-клиенты, PKCE для public (`S256` по умолчанию, `plain` только явно),
  атомарная ротация refresh-токенов (`RefreshTokenStoreInterface::consumeByHash`), явный
  allowlist `introspectionClients` (по умолчанию интроспекция запрещена — 403), SQL/Redis-хранилища,
  при необходимости device grant/PAR/DPoP/JAR/JARM; OIDC — HTTPS-only issuer/endpoints,
  `allowedEndpointHosts`, JWKS cooldown (`refreshCooldownSeconds=30` против kid-storm),
  non-redirecting/IP-pinning клиент с `AddressFilteringHttpClientInterface` + policy-aware
  discovery-кешем, `allowUnsafeRedirectingClient` — не для production;
  `DatabaseTokenStore` — обязательные callbacks шифрования токенов at rest (v2, fail-closed); см.
  [OAuth2/OIDC](../guides/oauth2-oidc.md));
- rate limiting на login/API через `RedisRateLimitStore` или `DatabaseRateLimitStore` (SQL-адаптер
  `renesans/auth-storage-rate-limit`); неявный `memory` store в production запрещён
  (fail-closed) — задайте общий store или явный opt-in `rate_limit.allow_implicit_memory`;
- 2FA TOTP replay-защита — общий `RedisTimeStepStore`/`DatabaseTimeStepStore` (без него
  `TwoFactorManager::create()` бросает `InsecureTimeStepStoreException`;
  `allowInMemoryReplayProtection: true` — только тесты/один процесс);
- Redis/БД для сессий, кэша, auth-хранилищ (`auth-storage-*`), очередей и блокировок
  планировщика при нескольких воркерах; для существующих БД после обновления выполните
  идемпотентные `AuthSchema::upgrade()` (создаёт `auth_remember_token_consumed`, новые колонки и
  индексы; дубли по умолчанию сохраняются с warning) и `QueueSchema::upgrade()`/`create()`
  (колонка `metadata`); `RedisStore`/`cache.prefix` сменили формат/дефолт namespace — очистите
  старые ключи/файлы, `Cookie::$secure=true` и `CookieSigner` v2 учитывайте при rolling-деплое;
- 2FA: `APP_KEY` (≥32 символа) для шифрования TOTP-секретов at rest и как `recoveryPepper`; без
  него 2FA fail-closed (`DatabaseTwoFactorStore`/`RedisTwoFactorStore` требуют callbacks), старые
  base64-секреты требуют re-enrollment или одноразовой миграции, recovery-коды — HMAC `r1$`
  (legacy Argon2 читается), throttle `verify*()`/`confirmEnrollment()` бросает
  `TooManyAttemptsException` (для нескольких воркеров — общий `ThrottleStoreInterface`);
- CORS: не комбинируйте `allowedOrigins: ['*']` с `allowCredentials: true` (fail-fast);
  WebSocket Hub держите fail-closed (`allowAnonymous: false` по умолчанию);
- webhooks: HTTPS, `SafeWebhookUrlPolicy` (общая `NetworkPolicy\IpAddressPolicy`) без
  `allowPrivate` (даже при `allow_private: true` metadata/link-local/special-range блокируются
  всегда), IP pinning (`addressFilter`), safe PSR-18 клиент
  (`SafeWebhookHttpClientInterface`/`HttpClient`), ротация секретов, replay store, неблокирующие
  ретраи (`delay` в корутине/отложенный `nextAttemptAt`), транзитные DNS-ошибки ретраятся,
  мониторинг DLQ; `allowLegacySignatures`/`allowUnsafeRedirectingClient` — только временно/dev;
- кэши `ConfigCache`/`ReflectionCache`/OpenAPI — `0700`/`0600` на хосте/volume, без общего
  доступа; `ConfigCache` хранит JSON (`format: 2`), не исполняет кэш как PHP, отклоняет symlink и
  игнорирует старые PHP-кэши (пересоберите `config:cache`); для `ConfigCache` установите
  `ext-posix` (без него кэш fail-closed; небезопасный opt-in
  `allowInsecureMissingPosixFallback(true)` — только для не-POSIX/разработки); `SwaggerUiHandler` использует
  зафиксированный `swagger-ui-dist@5.36.0` с SRI; Qdrant/Manticore/S3 — HTTPS (без
  `allowInsecureHttp`);
- `SecurityHeadersMiddleware` (CSP/nonce, HSTS, Permissions-Policy), `TrustedProxies`/`ClientIpResolver`
  и корректные `trustedProxies` для rate-limit/access log; при нескольких семействах proxy-заголовков
  задайте явный `ClientIpResolver::HEADER_X_FORWARDED`/`HEADER_FORWARDED` (дефолт `HEADER_STRICT`
  не доверяет заголовкам при конфликте); CSRF на изменяющих запросах (`SessionGuard` ротирует
  токен при login/logout);
- почта через SMTP с TLS/AUTH и DKIM, секреты — из `EnvSecrets`/`JsonFileSecrets`, не из репозитория;
- QUIC/WebTransport: `QuicServer` с Retry/rate-limit/лимитами и `maxIdleTimeout=30s` по умолчанию;
  TLS-клиент проверяет сертификат по системным CA с обязательным `serverName` (без явного
  `insecure: true`), действуют лимиты входящих стримов, idle timeout/PTO limit и coalesced
  датаграммы; 0-RTT в multi-worker только с общим replay-cache
  (`ServerTicketStore::forMultiWorker()`/`requireSharedReplayCache`), не полагайтесь на
  in-memory default; `CertificateValidator` с `allowInsecureRevocationUrls=false` и SAN-only
  проверкой;
- миграции применяются до старта новой версии, проверка `/health/live` и `/health/ready`;
- зависимости и образы обновляются регулярно: `composer audit` в CI, Dependabot (`.github/dependabot.yml`)
  для Composer, GitHub Actions и Docker-образов; CI также выполняет `scripts/check-code-hygiene.php`
  (обоснованные `catch`/`@`, временных allowlist нет, `eval` только по allowlist,
  `unserialize` с `allowed_classes`);
- мониторинг RSS воркеров (`memoryLimitMb`), метрик Prometheus, трейсинга/OTLP и логов ошибок;
- тесты приложения через `renesans/testing` без сети; пороги бенчмарков (`thresholds.json` v2 с
  обязательными `min_ops_per_sec`/`quick_min_ops_per_sec`, `check-thresholds.php` с метаданными
  отчётов/`--require-services`) проверяются в CI job `thresholds-check` на свежих quick-отчётах.

См. также [`packages/runtime/README.md`](https://github.com/ivlev-dev/renesans/blob/main/packages/runtime/README.md),
[`packages/runtime/examples/README.md`](https://github.com/ivlev-dev/renesans/blob/main/packages/runtime/examples/README.md),
[`packages/observability/README.md`](https://github.com/ivlev-dev/renesans/blob/main/packages/observability/README.md).
