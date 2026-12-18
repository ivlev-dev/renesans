# renesans/observability

Наблюдаемость HTTP-приложения: health/readiness-эндпоинты, метрики Prometheus, минимальный OpenTelemetry-совместимый трейсинг с W3C-пропагацией и OTLP/HTTP-экспортом, структурированный access log.

Пакет не требует внешних расширений или SDK: трейсинг и OTLP-экспорт реализованы на чистом PHP, для отправки используется PSR-18 (`renesans/http-client` или любой совместимый клиент).

## Установка

```bash
composer require renesans/observability
```

Требования: PHP 8.6, `psr/http-message`, `psr/http-server-handler`, `psr/http-server-middleware`, `psr/log`, `renesans/http-client`, `renesans/http-message`, `renesans/logger`.

## Health / Readiness

```php
use Renesans\Observability\Health\HealthCheckInterface;
use Renesans\Observability\Health\HealthCheckResult;
use Renesans\Observability\Health\HealthRegistry;
use Renesans\Observability\Health\LivenessHandler;
use Renesans\Observability\Health\ReadinessHandler;

final class DatabaseHealthCheck implements HealthCheckInterface
{
    public function name(): string
    {
        return 'database';
    }

    public function check(): HealthCheckResult
    {
        try {
            $this->connection->query('SELECT 1');

            return HealthCheckResult::ok('connected', ['driver' => 'pgsql'], 0.004);
        } catch (\Throwable $error) {
            return HealthCheckResult::fail('database unreachable');
        }
    }
}

$registry = new HealthRegistry();
$registry->register(new DatabaseHealthCheck());
$registry->register($cacheCheck);

$liveness = new LivenessHandler();
$readiness = new ReadinessHandler($registry);
```

- `HealthCheckResult` — `ok()`, `degraded()`, `fail()`; поля `status` (`HealthStatus::Ok|Degraded|Fail`), `message`, `details`, `duration`; методы `isOk()`, `isDegraded()`, `isFail()`, `toArray($includeMessages, $includeDetails)`.
- `HealthRegistry` — `register(HealthCheckInterface $check): self`, `checks(): list<HealthCheckInterface>`, `runAll(): HealthReport`. Исключения из проверок перехватываются и превращаются в `fail` с сообщением `Health check failed` (текст исключения не раскрывается). Итоговый статус: `fail`, если есть хотя бы один `fail`; иначе `degraded`, если есть `degraded`; иначе `ok`.
- `LivenessHandler` (PSR-15 handler + `__invoke`) — всегда `200`, `Content-Type: application/json`, тело `{"status":"ok"}`.
- `ReadinessHandler` (PSR-15 handler + `__invoke`) — `200` для `ok`/`degraded`, `503` для `fail`, `Content-Type: application/json`, тело `{"status":"...","checks":{"name":{"status":"..."}}}`. По умолчанию сообщения и детали проверок скрыты; включить можно конструктором:

```php
$readiness = new ReadinessHandler($registry, includeMessages: true, includeDetails: true);
```

## Prometheus metrics

```php
use Renesans\Observability\Metrics\MetricsRegistry;

$registry = new MetricsRegistry();

$requests = $registry->counter('http_requests_total', 'Total number of HTTP requests');
$requests->inc();
$requests->withLabels(['method' => 'GET', 'status' => '200'])->inc();

$gauge = $registry->gauge('queue_size', 'Queue size');
$gauge->set(10.0);
$gauge->inc(2.0);
$gauge->dec(0.5);

$histogram = $registry->histogram('download_seconds', 'Download duration', [0.1, 0.5, 1.0, 5.0]);
$histogram->withLabels(['kind' => 'zip'])->observe(0.42);

$text = $registry->render();
$registry->reset();
```

Метрики также можно создавать напрямую (`new Counter(...)`, `new Gauge(...)`, `new Histogram(...)`) и регистрировать через `register(MetricInterface $metric)`. Фабрики `counter()`, `gauge()`, `histogram()` реестра идемпотентны по имени для одного типа; конфликт типа или повторная регистрация другого объекта с тем же именем бросает `InvalidArgumentException`.

- `Counter` — `inc(float $amount = 1.0): self`, `value(): float`; отрицательные и нечисловые приращения (`NAN`, `INF`) отклоняются.
- `Gauge` — `set(float $value): self`, `inc(float $amount = 1.0): self`, `dec(float $amount = 1.0): self`, `value(): float`.
- `Histogram` — `observe(float $value): self`, `sum(): float`, `count(): int`, `buckets(): list<float>`, бакеты по умолчанию `[0.005, 0.01, 0.025, 0.05, 0.1, 0.25, 0.5, 1, 2.5, 5, 10]`; рендерит `_bucket` (накопительно, с `le="+Inf"`), `_sum`, `_count`.
- Метки — `withLabels(array<string, string> $labels): self`, возвращает handle, разделяющий состояние семейства. Набор имён меток фиксируется при первом `withLabels()` (все последующие вызовы обязаны передать тот же набор). Имена меток проверяются по `[a-zA-Z_][a-zA-Z0-9_]*`, префикс `__` запрещён, значения — строки в корректном UTF-8. Для `Histogram` имя `le` зарезервировано. Смешивать безметочную и размеченную серии одного семейства нельзя.
- `MetricsRegistry::render(): string` отдаёт текст Prometheus 0.0.4: `# HELP`, `# TYPE`, экранирование HELP (`\\`, `\n`) и значений меток (`\\`, `\"`, `\n`), форматирование float и `+Inf`. `reset()` очищает серии всех метрик.

### MetricsMiddleware и экспорт

```php
use Renesans\Observability\Metrics\MetricsHandler;
use Renesans\Observability\Metrics\MetricsMiddleware;
use Renesans\Observability\Metrics\MetricsMiddlewareOptions;
use Renesans\Observability\Metrics\PathNormalizer;
use Renesans\Observability\Metrics\PrometheusHandler;

$metrics = new MetricsMiddleware($registry, new MetricsMiddlewareOptions(
    excludePaths: ['/health', '/health/live', '/health/ready', '/metrics'],
    unmatchedRoute: 'unmatched',
    normalizePath: PathNormalizer::normalize(...),
));

$handler = new MetricsHandler($registry);
// или $handler = new PrometheusHandler($registry);
```

`MetricsMiddleware` (PSR-15) измеряет запросы:

- `http_requests_total{method,route,status}` (counter);
- `http_request_duration_seconds{method,route}` (histogram, секунды).

Ответ и исключения не изменяются: при исключении фиксируется статус `500`, исключение пробрасывается дальше. `route` берётся из атрибута запроса `_route` (шаблон маршрута `Renesans\Http\Router`), иначе из `normalizePath` (если задан), иначе `unmatchedRoute`. `PathNormalizer::normalize()` заменяет числовые сегменты, UUID, hex-строки от 8 символов и длинные токены на `{id}`, чтобы не раздувать кардинальность. `excludePaths` по умолчанию исключает `/health`, `/health/live`, `/health/ready`, `/metrics` (сравнение по path и по `_route`). `MetricsHandler`/`PrometheusHandler` возвращают `200`, `Content-Type: text/plain; version=0.0.4; charset=utf-8` и `$registry->render()`.

### Пример подключения к HttpServer

```php
use Renesans\Http\HttpServer;
use Renesans\Http\Router;
use Renesans\Observability\Health\LivenessHandler;
use Renesans\Observability\Health\ReadinessHandler;
use Renesans\Observability\Metrics\MetricsMiddleware;
use Renesans\Observability\Metrics\MetricsRegistry;
use Renesans\Observability\Metrics\MetricsHandler;

$registry = new MetricsRegistry();
$router = new Router();
$router->get('/health/live', new LivenessHandler());
$router->get('/health/ready', new ReadinessHandler($healthRegistry));
$router->get('/metrics', new MetricsHandler($registry));
$router->get('/users/{id}', $usersHandler);

$server = new HttpServer('0.0.0.0:8080');
$server->use(new MetricsMiddleware($registry));
$server->setHandler($router);
$server->start();
```

В `HttpKernel` middleware подключаются через конфигурацию `http.middleware` (классы или сервисы DI); зарегистрируйте `MetricsRegistry`, `HealthRegistry`, `LivenessHandler`, `ReadinessHandler`, `MetricsHandler`, `MetricsMiddleware` в контейнере приложения.

## Tracing (W3C Trace Context, OpenTelemetry-совместимый)

### Контекст и propagate

```php
use Renesans\Observability\Tracing\SpanContext;
use Renesans\Observability\Tracing\TraceContext;
use Renesans\Observability\Tracing\TraceContextPropagator;

$context = TraceContext::parse('00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01', 'rojo=1');
// null для невалидного traceparent (версия не 00, неверная длина/регистр/hex, нулевые id, лишние части)

$header = TraceContext::format($context);       // 00-<traceId>-<spanId>-<flags>
$parent = TraceContext::parseTraceparent($header);
$state = TraceContext::parseTraceState('rojo=1, congo=2'); // нормализованная строка или null

$propagator = new TraceContextPropagator();
$incoming = $propagator->extract($serverRequest); // ?SpanContext
$headers = $propagator->inject(['X-Other' => '1'], $context);
// traceparent и tracestate добавляются/заменяются без учёта регистра остальных заголовков
```

- `SpanContext` — `traceId` (32 hex), `spanId` (16 hex), `traceFlags` (0..255), `traceState`; `isSampled()`, `withSampled()`, `withTraceFlags()`, `withTraceState()`, `traceparent()`, `SpanContext::generate()`.
- `TraceContext` — `parse()`, `parseTraceparent()`, `format()`, `formatTraceparent()`, `isValidTraceparent()`, `parseTraceState()`, `isValidTraceState()`, `generateTraceId()`, `generateSpanId()`. `traceparent` валидируется строго (версия `00`, lowercase hex, ненулевые id); невалидный `tracestate` отбрасывается, не ломая `traceparent`.
- `TraceContextPropagator` — `extract(ServerRequestInterface): ?SpanContext`, `extractFromHeaders(array): ?SpanContext`, `inject(array $headers, SpanContext): array`.

### Span, Tracer, TracerProvider

```php
use Renesans\Observability\Tracing\AlwaysOnSampler;
use Renesans\Observability\Tracing\Span;
use Renesans\Observability\Tracing\SpanKind;
use Renesans\Observability\Tracing\SpanStatus;
use Renesans\Observability\Tracing\TraceIdRatioBasedSampler;
use Renesans\Observability\Tracing\TracerProvider;

$provider = new TracerProvider(
    sampler: new TraceIdRatioBasedSampler(0.1), // AlwaysOnSampler, AlwaysOffSampler
    clock: new SystemClock(),                   // любая реализация ClockInterface::now(): float (unix-секунды)
    processors: [$spanExporter],
);

$tracer = $provider->getTracer('my-service', '1.0.0');

$span = $tracer->startSpan('work', SpanKind::Internal, $parentContext, ['key' => 'value']);
$span->setAttribute('retries', 2);
$span->addEvent('cache.miss', ['key' => 'user']);
$span->setStatus(SpanStatus::Ok);
$span->end();

$result = $tracer->inSpan('handle', function (Span $span): string {
    return 'ok';
}, SpanKind::Server, $parentContext);
```

- `Span` — `startSpan()`/`inSpan()` в `Tracer` и `TracerProvider` (делегирует трасеру по умолчанию), а также `getName()`, `updateName()`, `getKind()`, `getContext()`, `getParentContext()`, `isSampled()`, `getStartTime()`, `getEndTime()`, `durationSeconds()`, `isEnded()`, `setAttribute()`, `setAttributes()`, `getAttribute()`, `getAttributes()`, `addEvent()`, `getEvents()`, `recordException()`, `setStatus()`, `getStatus()`, `getStatusDescription()`, `end()`.
- `Span` реализует `SpanKind` (`internal`, `server`, `client`, `producer`, `consumer`), `SpanStatus` (`unset`, `ok`, `error`), события `SpanEvent` (`name`, `timestamp`, `attributes`). `recordException()` добавляет событие `exception` с `exception.type`, `exception.message`, `exception.stacktrace` и переводит статус в `error`.
- Сэмплеры: `AlwaysOnSampler`, `AlwaysOffSampler`, `TraceIdRatioBasedSampler(float $ratio)`. Для дочернего спана решение родителя (`traceFlags` sampled) сохраняется; корневой спан сэмплируется сэмплером. Несэмплированные спаны не передаются процессорам.
- `inSpan(string $name, callable $callback, ...)` вызывает `$callback(Span $span)`, возвращает результат, записывает исключение в спан и пробрасывает его, а `end()` гарантирует в `finally`.
- `TracerProvider` — `getTracer()`, `addProcessor()`, `processors()`, `forceFlush(): bool`, `shutdown(): void`, `clock()`, `getSampler()`; исключения процессоров не выходят в бизнес-путь.

### TracingMiddleware

```php
use Renesans\Observability\Tracing\TracingMiddleware;

$tracing = new TracingMiddleware($tracer, new TraceContextPropagator(), injectResponseHeader: true);
$server->use($tracing);
```

Middleware извлекает `traceparent`/`tracestate`, создаёт `SERVER`-спан с именем `METHOD route` (атрибут `_route`, иначе path), атрибутами `http.method`, `http.url`, `http.route`, `http.status_code`, прокидывает `Span` и `SpanContext` в атрибуты запроса (`Span::class`, `SpanContext::class`). Для статусов `>= 500` и исключений спан получает статус `error` (`HTTP <status>` / сообщение исключения), исключение пробрасывается. В `finally` спан завершается. Для сэмплированных спанов в ответ добавляется `traceparent` (и `tracestate`, если есть); отключается через `injectResponseHeader: false`.

### OTLP/HTTP JSON экспорт

```php
use Renesans\Http\Client\HttpClient;
use Renesans\Http\Client\HttpClientOptions;
use Renesans\Observability\Otlp\OtlpExporter;
use Renesans\Observability\Otlp\OtlpExporterOptions;
use Renesans\Observability\Otlp\OtlpSpanExporter;
use Renesans\Observability\Tracing\TracerProvider;

$client = new HttpClient(new HttpClientOptions(
    connectTimeout: 2.0,
    requestTimeout: 5.0,
));

$exporter = new OtlpExporter($client, new OtlpExporterOptions(
    endpoint: 'http://localhost:4318',      // POST <endpoint>/v1/traces
    headers: ['Authorization' => 'Bearer token'],
    timeout: 5.0,
    serviceName: 'my-service',
    resourceAttributes: ['deployment.environment' => 'production'],
    scopeName: 'my-service',
    scopeVersion: '1.0.0',
));

$batching = new OtlpSpanExporter($exporter, batchSize: 64, maxQueueSize: 2048);
$provider = new TracerProvider(processors: [$batching]);

$provider->forceFlush(); // отправить накопленные спаны
$provider->shutdown();   // forceFlush() на всех процессорах
```

- `OtlpExporter` — `export(array $spans): bool`, `buildPayload(array $spans): array`, `toJson(array $spans): string`, `getLastError(): ?string`, `getLastStatusCode(): ?int`, `getOptions()`. Тело запроса — OTLP JSON (`resourceSpans` → `resource`/`scopeSpans` → `scope`/`spans`) с hex `traceId`/`spanId`/`parentSpanId`, `kind` (1..5), `startTimeUnixNano`/`endTimeUnixNano` (строки int64), `attributes` (`stringValue`/`intValue` строкой/`doubleValue`/`boolValue`), `status` (`code`: 0/1/2, `message`), `events` (`timeUnixNano`). Время переводится в наносекунды без потери точности для секунд/дробной части float-секунд. `Content-Type: application/json`, пользовательские заголовки добавляются к запросу. Ошибки сети/HTTP/сериализации не бросаются: `export()` возвращает `false`, причина доступна в `getLastError()`, статус ответа — в `getLastStatusCode()`.
- `OtlpSpanExporter` реализует `SpanProcessorInterface`: `onEnd(Span $span)` игнорирует несэмплированные спаны, буферизует завершённые и автоматически вызывает `export()` при достижении `batchSize`; `flush()`/`forceFlush(): bool`, `shutdown(): void`, `getBufferedCount()`, `getDroppedCount()`, `getExporter()`, `getBatchSize()`. `maxQueueSize` ограничивает очередь, `batchSize <= maxQueueSize`.
- Если клиент не передан в `OtlpExporter`, создаётся `renesans/http-client` с `connectTimeout`/`requestTimeout` из `timeout`.

## Access log

```php
use Psr\Log\LogLevel;
use Renesans\Observability\AccessLog\AccessLogFormat;
use Renesans\Observability\AccessLog\AccessLogMiddleware;
use Renesans\Observability\AccessLog\AccessLogOptions;

$accessLog = new AccessLogMiddleware($logger, new AccessLogOptions(
    level: LogLevel::INFO,
    format: AccessLogFormat::Json, // или AccessLogFormat::Logfmt
    excludePaths: ['/health', '/health/live', '/health/ready', '/metrics'],
    trustedProxies: ['10.0.0.0/8', '192.168.0.0/16', '2001:db8::/32'],
));
```

Middleware (PSR-15) логирует через PSR-3 `log($level, $message, $context)` структурированные поля: `timestamp` (ISO-8601 UTC с микросекундами), `method`, `path` (без query), `status`, `duration_ms`, `bytes` (размер тела ответа по `getSize()`, если известен, тело не читается), `remote_addr`, `client_ip`, `request_id` (атрибут запроса `request_id`), `trace_id`, `span_id` (из атрибутов `Span::class`/`SpanContext::class`, иначе из входящего `traceparent`). В формате `Json` сообщение — JSON-строка полей, в `Logfmt` — `key=value` с экранированием. `context` всегда содержит те же поля.

- Клиентский IP: если `REMOTE_ADDR` не входит в `trustedProxies` (IP или CIDR, IPv4/IPv6), `X-Forwarded-For` игнорируется; если входит, цепочка `X-Forwarded-For` разбирается справа налево с пропуском доверенных адресов, выбирается первый недоверенный. Невалидные элементы игнорируются.
- Пути из `excludePaths` (по path или `_route`) не логируются, обработчик при этом вызывается.
- При исключении обработчика пишется запись со статусом `500`, исключение пробрасывается. Ошибки логгера подавляются и не ломают ответ.

## Интеграция с HttpServer и HttpKernel

Рекомендуемый порядок middleware (снаружи внутрь):

1. `TracingMiddleware` — создаёт спан и кладёт контекст в атрибуты запроса;
2. `AccessLogMiddleware` — видит span/trace-id и request_id;
3. `MetricsMiddleware` — считает запросы и длительность;
4. `Router` (или другой handler).

```php
$server->use(new TracingMiddleware($tracer));
$server->use(new AccessLogMiddleware($logger, $options));
$server->use(new MetricsMiddleware($metricsRegistry, $metricsOptions));
$server->setHandler($router);
```

В `HttpKernel` middleware задаются списком в `config/http.php` (`http.middleware`), опции сервера — в `http.options`. Создайте сервисы в DI-контейнере (или зарегистрируйте `ServiceProviderInterface`), чтобы контейнер мог разрешить middleware по классу. Health- и metrics-эндпоинты удобно регистрировать обычными маршрутами `Router` (`GET /health/live`, `GET /health/ready`, `GET /metrics`); их пути по умолчанию исключены из метрик и access log.

## Тесты

```bash
docker compose exec -T php ./vendor/bin/phpunit --testsuite Observability
docker compose exec -T php ./vendor/bin/phpstan analyse --memory-limit=1G packages/observability
```

Покрытие: health ok/degraded/fail/503/скрытие деталей/исключения; counter/gauge/histogram/метки/экранирование/бакеты/реестр; `MetricsMiddleware` route/status/исключение/исключения путей/нормализация; W3C `traceparent`/`tracestate` parse/format/validation, сэмплеры, иерархия спанов, атрибуты/события/статусы/исключения, `inSpan`, `TracingMiddleware` extract/inject/ошибки; access log JSON/logfmt, доверенные прокси и CIDR, request_id/trace_id; OTLP payload/время/батчи/ошибки HTTP через fake PSR-18.
