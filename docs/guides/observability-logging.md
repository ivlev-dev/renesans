# Логирование, health, метрики и трейсинг

Пакеты: [`renesans/logger`](https://github.com/ivlev-dev/renesans/blob/main/packages/logger/README.md) и
[`renesans/observability`](https://github.com/ivlev-dev/renesans/blob/main/packages/observability/README.md).

## PSR-3 логгер

```php
<?php

declare(strict_types=1);

use Psr\Log\LoggerInterface;
use Renesans\Logger\LineFormatter;
use Renesans\Logger\Logger;
use Renesans\Logger\StreamHandler;

$handler = new StreamHandler(
    'stderr',
    new LineFormatter('[{timestamp}] {channel}.{level}: {message}'),
    'info',
);
$logger = new Logger('app', [$handler]);

$logger->info('Пользователь {user} вошёл', ['user' => 'иван']);
$logger->debug('Не попадёт в поток из-за minLevel=info');
$logger->withChannel('http')->error('Ошибка {code}', ['code' => 500]);
$handler->close();
```

`StreamHandler` принимает ресурс, путь к файлу (ленивое открытие в `a`), `'stderr'`/`'stdout'`;
внешние `STDERR`/`STDOUT` не закрываются. `LineFormatter` поддерживает плейсхолдеры `{timestamp}`
(`Y-m-d H:i:s`), `{level}`, `{channel}`, `{message}`, `{context}` (JSON). Интерполяция `{key}`
выполняется за один проход; массивы/объекты сериализуются в JSON с защитой от рекурсии и
повторным использованием общих подграфов (каждый объект обходится один раз — графы с общими
ссылками не дают экспоненциального обхода/OOM).
CR/LF и управляющие ASCII-символы (0x00–0x1F, 0x7F) в channel/level/message/подставленных
значениях экранируются, поэтому пользовательские данные не могут подделать дополнительные строки
лога или вставить терминальные escape-последовательности.
Секреты в контексте (`password`, `token`, `authorization`, `cookie`, `api_key`, `private_key`,
`jwt`, `bearer` и т.п.) рекурсивно заменяются на `[REDACTED]` без учёта регистра. Исключения
обработчиков не перехватываются; запись после `close()` даёт `LoggerException`.

Конфигурация сервис-провайдера [`LoggerServiceProvider`](https://github.com/ivlev-dev/renesans/blob/main/packages/application-bindings/src/Logger/LoggerServiceProvider.php)
(из `renesans/application-bindings`, namespace `Renesans\Bindings\Logger`):

```php
use Renesans\Application\Application;
use Renesans\Config\Config;
use Renesans\Config\Env;
use Renesans\Bindings\Logger\LoggerServiceProvider;

$app = new Application(__DIR__, new Config([
    'logging' => [
        'channel' => 'app',
        'level' => 'info',
        'format' => '[{timestamp}] {channel}.{level}: {message}',
        'handlers' => [
            ['stream' => 'stderr', 'level' => 'debug'],
            ['stream' => __DIR__ . '/var/log/app.log', 'level' => 'error'],
        ],
    ],
]), new Env());

$app->register(new LoggerServiceProvider());
$app->boot();
$logger = $app->get(LoggerInterface::class);
```

Провайдер регистрирует singleton `Logger` и алиас `Psr\Log\LoggerInterface`; при
`Application::shutdown()` созданные им обработчики закрываются. Некорректная конфигурация —
`LoggerException`.

## Health / readiness

```php
use Renesans\Observability\Health\HealthCheckInterface;
use Renesans\Observability\Health\HealthCheckResult;
use Renesans\Observability\Health\HealthRegistry;
use Renesans\Observability\Health\LivenessHandler;
use Renesans\Observability\Health\ReadinessHandler;

$health = new HealthRegistry();
$health->register(new class implements HealthCheckInterface {
    public function name(): string { return 'database'; }
    public function check(): HealthCheckResult
    {
        return HealthCheckResult::ok('connected', ['driver' => 'pgsql'], 0.004);
        // или HealthCheckResult::fail('database unreachable')
        // или HealthCheckResult::degraded(...)
    }
});

$router->get('/health/live', new LivenessHandler());
$router->get('/health/ready', new ReadinessHandler($health));
```

`ReadinessHandler` отдаёт `200` для `ok`/`degraded` и `503` для `fail`, `Content-Type:
application/json`, тело `{"status":"...","checks":{"name":{"status":"..."}}}`. По умолчанию
сообщения и детали скрыты; включить: `includeMessages: true, includeDetails: true`. Исключение
проверки превращается в `fail` с сообщением `Health check failed` (текст исключения не
раскрывается). В `skeleton` есть `GET /health` (БД + файловое хранилище, `app`/`environment`/
`request_id`), `/health/live` и `/health/ready`.

## Метрики Prometheus

```php
use Renesans\Observability\Metrics\MetricsHandler;
use Renesans\Observability\Metrics\MetricsMiddleware;
use Renesans\Observability\Metrics\MetricsMiddlewareOptions;
use Renesans\Observability\Metrics\MetricsRegistry;

$metrics = new MetricsRegistry();
$requests = $metrics->counter('http_requests_total', 'Total HTTP requests');
$requests->withLabels(['method' => 'GET', 'status' => '200'])->inc();

$gauge = $metrics->gauge('queue_size', 'Queue size');
$gauge->set(10.0);

$histogram = $metrics->histogram('download_seconds', 'Download duration', [0.1, 0.5, 1.0]);
$histogram->observe(0.42);

$router->get('/metrics', new MetricsHandler($metrics));
$middleware = new MetricsMiddleware($metrics, new MetricsMiddlewareOptions(
    excludePaths: ['/health', '/health/live', '/health/ready', '/metrics'],
));
```

`MetricsRegistry::render()` отдаёт Prometheus 0.0.4 (`# HELP`, `# TYPE`, экранирование).
`MetricsMiddleware` пишет `http_requests_total{method,route,status}` и
`http_request_duration_seconds{method,route}`; `route` берётся из атрибута `_route` роутера, иначе
из `normalizePath`/`unmatchedRoute`; `PathNormalizer` заменяет числа/UUID/hex/токены на `{id}`.
Кардинальность ограничена: `Counter`/`Gauge`/`Histogram` принимают `maxSeries` (по умолчанию
10 000; новые серии сверх лимита сворачиваются в wildcard-метки `*`), а
`MetricsMiddlewareOptions` — `maxRouteCardinality` (512), `maxRouteLength` (256) и
`overflowRoute` (`*`), куда попадают неизвестные/слишком длинные route-метки (защита от OOM при
сканировании случайных путей). Набор имён меток фиксируется при первом `withLabels()`, конфликт
типов/имён даёт `InvalidArgumentException`. `MetricsHandler`/`PrometheusHandler` отдают `200` и
`text/plain; version=0.0.4; charset=utf-8`.

## Трейсинг и OTLP

```php
use Renesans\Observability\Tracing\TraceContextPropagator;
use Renesans\Observability\Tracing\TracingMiddleware;
use Renesans\Observability\Tracing\TracerProvider;

$tracer = (new TracerProvider())->getTracer('my-service', '1.0.0');
$propagator = new TraceContextPropagator();
$server->use(new TracingMiddleware($tracer, $propagator));
```

- `TraceContext` парсит/формирует W3C `traceparent` (версия `00`, lowercase hex, ненулевые id) и
  `tracestate`; невалидный `traceparent` → `null`, невалидный `tracestate` отбрасывается.
- `TracerProvider(sampler:, clock:, processors:)`, сэмплеры `AlwaysOnSampler`, `AlwaysOffSampler`,
  `TraceIdRatioBasedSampler(ratio)`. `Span` — `setAttribute()`, `addEvent()`, `setStatus()`,
  `recordException()`, `end()`; `Tracer::inSpan()` гарантированно завершает спан в `finally`.
- `TracingMiddleware` создаёт `SERVER`-спан с атрибутами `http.method`, `http.url`, `http.route`,
  `http.status_code`, кладёт `Span`/`SpanContext` в атрибуты запроса, статус `error` для `>= 500`
  и исключений, а сэмплированным ответам добавляет `traceparent`/`tracestate`.
- `OtlpExporter` отправляет OTLP/HTTP JSON на `POST <endpoint>/v1/traces` через PSR-18; ошибки не
  бросаются — `export()` возвращает `false`, причина в `getLastError()`, статус в
  `getLastStatusCode()`. `OtlpSpanExporter` — батчевый `SpanProcessorInterface` (`batchSize`,
  `maxQueueSize`, `forceFlush()`, `shutdown()`).

## Access log и порядок middleware

```php
use Renesans\Observability\AccessLog\AccessLogFormat;
use Renesans\Observability\AccessLog\AccessLogMiddleware;
use Renesans\Observability\AccessLog\AccessLogOptions;

$server->use(new TracingMiddleware($tracer, $propagator));
$server->use(new AccessLogMiddleware($logger, new AccessLogOptions(
    format: AccessLogFormat::Json, // или Logfmt
    excludePaths: ['/health', '/health/live', '/health/ready', '/metrics'],
    trustedProxies: ['10.0.0.0/8'],
)));
$server->use(new MetricsMiddleware($metrics));
$server->setHandler($router);
```

Access log пишет `timestamp`, `method`, `path`, `status`, `duration_ms`, `bytes`, `remote_addr`,
`client_ip`, `request_id`, `trace_id`, `span_id`. Клиентский IP учитывает только доверенные
прокси из `trustedProxies` (IP/CIDR, IPv4/IPv6), цепочка `X-Forwarded-For` разбирается справа
налево. Исключения обработчика дают запись `500`, ошибки логгера подавляются и не ломают ответ.
Рекомендуемый порядок: `TracingMiddleware → AccessLogMiddleware → MetricsMiddleware →
SecurityHeadersMiddleware/Auth/RateLimit → Router`.

## Ограничения

- Нет экспорта метрик push/pull-агентом и собственного HTTP-сервера `/metrics`: отдавайте
  `MetricsHandler` маршрутом приложения и закрывайте доступ. В `observability` есть
  `EndpointAccessMiddleware`/`EndpointAccessPolicy` (bearer/basic constant-time, IP/CIDR allowlist,
  `trusted_proxies`, `public_paths`/`public` opt-in); `ObservabilityServiceProvider` по умолчанию
  применяет fail-closed политику к `/metrics`, `/health`, `/health/live`, `/health/ready` —
  настройте `observability.endpoints` или дополнительно закройте маршрут на прокси.
- Гистограммы фиксируют только настроенные бакеты; метрики живут в памяти процесса, для
  нескольких воркеров агрегируйте на уровне Prometheus или используйте внешний store.
- Трейсинг — минимальный OpenTelemetry-совместимый (span/события/атрибуты/OTLP JSON), без
  автоматической инструментации БД/HTTP-клиента и без OTLP/gRPC.
- Access log не читает тело ответа: `bytes` берётся из `getSize()`, если известен.
- Health-чек с тяжёлым запросом выполняется на каждый `/health/ready`; не дублируйте его в
  критичном трафике и ограничивайте частоту на прокси.
- Метрики ограничены по кардинальности (`maxSeries`/`maxRouteCardinality`/`maxRouteLength`,
  overflow-метки wildcard `*`), но `PathNormalizer` не заменяет произвольные slug-сегменты —
  для сложных URL задайте `normalizePath` или используйте атрибут `_route`.
- `Logger` не буферизует и не имеет async/rotate-обработчиков; ротацию файлов выполняйте снаружи
  (logrotate/copytruncate/stderr в контейнере).

## Тесты

```bash
docker compose exec -T php ./vendor/bin/phpunit --testsuite Logger
docker compose exec -T php ./vendor/bin/phpunit --testsuite Observability
docker compose exec -T php ./vendor/bin/phpstan analyse --memory-limit=1G packages/logger packages/observability
```

## Инструментация БД, очередей, HTTP-клиента и Redis

Пакет `renesans/observability`, пространство имён `Renesans\Observability\Instrumentation`:

- **`InstrumentedConnection`** (`ConnectionInterface`-декоратор): span `db.query`
  (`SpanKind::Client`, `db.system`, `db.operation`, нормализованный `db.statement` без
  параметров/литералов), метрики `db_queries_total{system,operation,status}`,
  `db_query_duration_seconds`, `db_errors_total`; ошибки пишутся в span/метрики и пробрасываются.
  `transaction()` передаёт callback декорированную обёртку.
- **`InstrumentedQueueDriver`** (`QueueDriverInterface` + `FailedJobRetryInterface`): span
  `queue.process`, метрики `queue_jobs_total{job,queue,status,attempt}`,
  `queue_job_duration_seconds`, `queue_jobs_failed_total`, `queue_job_lag_seconds`, `queue_size`;
  payload/ошибки не попадают в метки (только класс ошибки), поведение retry/backoff/visibility/
  dead-letter не меняется.
- **`InstrumentedHttpClient`** (PSR-18): client span `HTTP <METHOD>`, внедрение W3C
  `traceparent`/`tracestate` в исходящие запросы через `TraceContextPropagator`, метрики
  `http_client_requests_total{method,host,status}`,
  `http_client_request_duration_seconds{method,host}`, `http_client_errors_total{method,host}`;
  `http.url` без query/userinfo/fragment.
- **`InstrumentedRedisClient`** + `RedisClient::setCommandWrapper(?callable)`: span
  `redis.command` (`db.system=redis`, `db.operation`, `db.redis.database`), метрики
  `redis_commands_total{command,status}`, `redis_command_duration_seconds{command}`,
  `redis_errors_total{command}`; ключи/значения/аргументы не записываются, RESP3/pipeline/pubsub
  не меняются. `pipeline`/`multi`/`subscribe` учитываются как операции `PIPELINE`/`MULTI`/`SUBSCRIBE`.
- Включаются опционально через `observability.instrumentation.<database|queue|http_client|redis>`
  (`enabled`, `class`, `connection`/`driver`/`client`/`inner`); по умолчанию выключены, внутренние
  сервисы берутся из контейнера. Подробные примеры — в `packages/observability/README.md`.

## Профайлер и debug toolbar

- `Profiler`, `RequestProfile`, `ProfilerMiddleware`, `ProfilerHandler`, `DebugToolbarRenderer`,
  `InMemoryProfileStore`/`ProfileStoreInterface`, `ProfilerCollectorInterface` — см. отдельный
  гайд [`dev-tools.md`](dev-tools.md).
- Профайлер активен только при `debug=true` и `enabled=true`; в production middleware —
  no-op, тела JSON/streaming/сжатых ответов не изменяются. Для сбора SQL/HTTP/queue/log в
  профиле используйте коллектор/декораторы инструментации.

## Ограничения

- Инструментация опциональна и покрывает перечисленные операции; сквозной `traceparent` через
  persisted-очередь пока не хранится в `QueueMessage` (span job создаётся с новым/переданным
  parent context).
- `queue_size` обновляется при `size()`/`clear()`, а не на каждый `push()`.
- Мультиворкерный профайлер требует своего `ProfileStoreInterface` (in-memory store живёт в
  пределах воркера).
