# renesans/observability

> Пакет входит в монорепозиторий Renesans и не публикуется отдельно в Packagist: подключение — через path-репозиторий `packages/*` корневого `composer.json` (см. [README](../../README.md)) или git-тег монорепозитория `v0.1.0`.

Наблюдаемость HTTP-приложения: health/readiness-эндпоинты, метрики Prometheus, минимальный OpenTelemetry-совместимый трейсинг с W3C-пропагацией и OTLP/HTTP-экспортом, структурированный access log.

Пакет не требует внешних расширений или SDK: трейсинг и OTLP-экспорт реализованы на чистом PHP, для отправки используется PSR-18 (`renesans/http-client` или любой совместимый клиент).

## Установка

Пакет не публикуется в Packagist: подключите его через path-репозиторий к клону монорепозитория (`/path/to/renesans` замените на фактический путь). Во внешнем проекте скопируйте блок `repositories` из корневого [`composer.json`](../../composer.json) (там полная карта `options.versions` для линии `0.1.0`) и замените `url` на `/path/to/renesans/packages/*`, либо настройте репозиторий и установите пакет командами:

```bash
composer config repositories.renesans '{"type":"path","url":"/path/to/renesans/packages/*","options":{"symlink":true,"versions":{"renesans/observability":"0.1.0"}}}'
composer require renesans/observability:^0.1.0
```

Для транзитивных `renesans/*` добавьте их версии (`0.1.0`) в `options.versions`. Внутри монорепозитория пакет уже подключён.

Требования: PHP 8.6, `psr/http-message`, `psr/http-server-handler`, `psr/http-server-middleware`, `psr/log`, `renesans/http-client`, `renesans/http-message`, `renesans/logger`.

Для инструментации БД, очередей и Redis дополнительно нужны `renesans/database`, `renesans/queue` и опциональный `renesans/redis` (`suggest`). Провайдер вынесен в [`renesans/application-bindings`](../application-bindings/README.md).

## Доступ к служебным endpoint'ам (`/metrics`, `/health`, `/health/live`, `/health/ready`)

По умолчанию `ObservabilityServiceProvider` настраивает **fail-closed** доступ: зарегистрированные им `MetricsHandler`/`PrometheusHandler`/`LivenessHandler`/`ReadinessHandler` возвращают `403 {"error":"forbidden"}`, пока не задан явный механизм доступа. Это защищает метрики и health-детали от публичного раскрытия; для публичного доступа нужен явный opt-in.

Механизм реализован в `Renesans\Observability\Security`:
- `EndpointAccessOptions`, `EndpointAccessPolicy`, `EndpointAccessMiddleware` (PSR-15).
- Проверка пути (`protectedPaths`, по умолчанию `/metrics`, `/health`, `/health/live`, `/health/ready`, с подпутями), `public` (opt-in для всех), `publicPaths` (например, публичный `/health/live` при защищённом `/health/ready` и `/metrics`).
- Аутентификация: `bearerToken` (`Authorization: Bearer ...`) и/или `basicUsername`/`basicPassword` (`Authorization: Basic ...`); сравнение токена/логина/пароля constant-time через `hash_equals` от SHA-256, без утечки длины. При настроенной аутентификации отказ — `401` с `WWW-Authenticate`, без учётных данных и без allowlist — fail-closed `403`.
- Сетевой allowlist: `ipAllowlist` (точные IPv4/IPv6 и CIDR), `trustedProxies`: `X-Forwarded-For` учитывается только если `REMOTE_ADDR` входит в доверенные прокси (берётся правый недоверенный адрес).
- `EndpointAccessMiddleware` можно повесить глобально; он проверяет только защищённые пути и пропускает остальные. Хендлеры с переданной политикой защищают себя всегда (независимо от маршрута), в том числе при прямом вызове; `LivenessHandler`/`ReadinessHandler`/`MetricsHandler`/`PrometheusHandler` принимают `?EndpointAccessPolicy` последним аргументом.

Конфигурация (секция `observability.endpoints`; алиас `observability.access_control`):

```php
'observability' => [
    'endpoints' => [
        // 'public' => true, // явный opt-in: все служебные endpoint'ы публичны
        'public_paths' => ['/health/live'], // liveness публичен, readiness/metrics защищены
        'protected_paths' => ['/metrics', '/health', '/health/live', '/health/ready'],
        'bearer_token' => getenv('METRICS_TOKEN') ?: null,
        // 'basic_username' => 'monitor',
        // 'basic_password' => getenv('METRICS_PASSWORD'),
        'ip_allowlist' => ['127.0.0.1', '10.0.0.0/8'],
        // 'trusted_proxies' => ['10.0.0.1'],
    ],
],
```

Допускается алиас `token` вместо `bearer_token`. `EndpointAccessOptions::__debugInfo()` редактирует токен и пароль. Если приложение использует собственные обработчики/маршруты, не зарегистрированные провайдером, оберните их `EndpointAccessMiddleware` или передайте `EndpointAccessPolicy` в конструктор хендлера; также рекомендуется дополнительно закрыть endpoint'ы сетевой политикой/аутентификацией на прокси. Для обратной совместимости прямой `new MetricsHandler($registry)`/`new ReadinessHandler($registry)` без политики остаётся открытым — в новом коде передавайте политику или используйте middleware.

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
- `HealthRegistry` — `register(HealthCheckInterface $check): self`, `checks(): list<HealthCheckInterface>`, `runAll(?float $timeoutSeconds = null): HealthReport`. Исключения из проверок перехватываются и превращаются в `fail` с сообщением `Health check failed` (текст исключения не раскрывается). Проверки ограничены реальным таймаутом (конструктор `$defaultTimeoutSeconds`, по умолчанию 5.0 enforced и для дефолта; `null` отключает): при доступном pcntl устанавливается централизованный обработчик `SIGALRM` (с сохранением/восстановлением предыдущего handler'а и async-настройки; несколько/вложенные `runAll` используют refcount), который только прерывает зависшую проверку исключением без I/O; для целых timeout ≥1с используется `pcntl_alarm`, для дробных/субсекундных — изолированный таймерный дочерний процесс с сигналом по сроку и kill/wait cleanup; без pcntl таймаут фиксируется по длительности после возврата. Зависшая проверка даёт `fail` с сообщением `Health check timed out`, не блокируя readiness-запрос дольше таймаута. `LeaseRenewer` в очереди использует отдельный `SIGUSR2` с флагом, поэтому не конфликтует с `SIGALRM` health-проверок. `ReadinessHandler`/`LivenessHandler`/`MetricsHandler` принимают только `GET`/`HEAD` (иначе `405` с `Allow`). Итоговый статус: `fail`, если есть хотя бы один `fail`; иначе `degraded`, если есть `degraded`; иначе `ok`.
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

Ответ и исключения не изменяются: при исключении фиксируется статус `500`, исключение пробрасывается дальше. `route` берётся из атрибута запроса `_route` (шаблон маршрута `Renesans\Http\Router`), иначе из `normalizePath` (если задан), иначе `unmatchedRoute`. `PathNormalizer::normalize()` заменяет числовые сегменты, UUID, hex-строки от 8 символов и длинные токены на `{id}`, чтобы не раздувать кардинальность. Кардинальность дополнительно ограничена: `Counter`/`Gauge`/`Histogram` имеют `maxSeries` (по умолчанию 10 000, серии сверх лимита сводятся к wildcard-меткам `*`), а `MetricsMiddlewareOptions` — `maxRouteCardinality` (512), `maxRouteLength` (256) и `overflowRoute` (`*`), куда попадают неизвестные/слишком длинные route-метки. `excludePaths` по умолчанию исключает `/health`, `/health/live`, `/health/ready`, `/metrics` (сравнение по path и по `_route`). `MetricsHandler`/`PrometheusHandler` возвращают `200` только для `GET`/`HEAD` (иначе `405`), `Content-Type: text/plain; version=0.0.4; charset=utf-8` и `$registry->render()`. HTTP-метод нормализуется по allowlist стандартных методов, остальные сводятся к `OTHER`; число кешированных handle'ов ограничено; управляющие символы в label/help экранируются/заменяются пробелом.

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

Middleware извлекает `traceparent`/`tracestate`, создаёт `SERVER`-спан с именем `METHOD route` (атрибут `_route`, иначе path), атрибутами `http.method`, безопасным `http.url` (схема+host+port+path без query/fragment/userinfo), `http.route`, `http.status_code`, прокидывает `Span` и `SpanContext` в атрибуты запроса (`Span::class`, `SpanContext::class`). Для статусов `>= 500` и исключений спан получает статус `error` (`HTTP <status>` / сообщение исключения), исключение пробрасывается. В `finally` спан завершается. Для сэмплированных спанов в ответ добавляется `traceparent` (и `tracestate`, если есть); отключается через `injectResponseHeader: false`.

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

- `OtlpExporter` — по умолчанию запрещает автоматические редиректы и не пропускает plaintext `http://` на не-loopback хост без явного `OtlpExporterOptions(allowInsecureHttp: true)`; имя заголовка валидируется как HTTP token, значения CR/LF запрещены, `__debugInfo()` редактирует чувствительные заголовки. `export(array $spans): bool`, `buildPayload(array $spans): array`, `toJson(array $spans): string`, `getLastError(): ?string`, `getLastStatusCode(): ?int`, `getOptions()`. Тело запроса — OTLP JSON (`resourceSpans` → `resource`/`scopeSpans` → `scope`/`spans`) с hex `traceId`/`spanId`/`parentSpanId`, `kind` (1..5), `startTimeUnixNano`/`endTimeUnixNano` (строки int64), `attributes` (`stringValue`/`intValue` строкой/`doubleValue`/`boolValue`), `status` (`code`: 0/1/2, `message`), `events` (`timeUnixNano`). Время переводится в наносекунды без потери точности для секунд/дробной части float-секунд. `Content-Type: application/json`, пользовательские заголовки добавляются к запросу. Ошибки сети/HTTP/сериализации не бросаются: `export()` возвращает `false`, причина доступна в `getLastError()`, статус ответа — в `getLastStatusCode()`. `OtlpSpanExporter` в корутине отправляет батчи в фоне, а не в горячем пути `Span::end()`, при ошибке возвращает батч в ограниченный буфер с экспоненциальной задержкой (`maxRetries`), считает переполнение/окончательные потери в `getDroppedCount()`. В `InstrumentedQueueDriver` пробрасываются `QueueLeaseRenewalInterface::renew()`, корректно завершаются pending-спаны при `delete()`/перезаписи reservation, а trace-контекст (`traceparent`/`tracestate`) сохраняется в `QueueMessage::metadata` при `push()` и восстанавливается как parent при `reserve()`. `SqlNormalizer` скрывает PostgreSQL dollar-quoted литералы и ограничивает сканирование длинных SQL; `ProfileRedactor` редактирует секреты в строках/URL/путях.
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

В `HttpKernel` middleware задаются списком в `config/http.php` (`http.middleware`), опции сервера — в `http.options`. Создайте сервисы в DI-контейнере (или зарегистрируйте `ServiceProviderInterface`), чтобы контейнер мог разрешить middleware по классу. Health- и metrics-эндпоинты удобно регистрировать обычными маршрутами `Router` (`GET /health/live`, `GET /health/ready`, `GET /metrics`); их пути по умолчанию исключены из метрик и access log. Провайдер по умолчанию применяет fail-closed доступ к этим хендлерам; настройте `observability.endpoints` (токен/basic/IP allowlist или `public_paths`/`public` opt-in) или замените/оберните хендлеры своей авторизацией.

## Инструментация БД, очередей, HTTP-клиента и Redis

Декораторы находятся в `Renesans\Observability\Instrumentation`. Все они принимают опциональные
`MetricsRegistry` и `Tracer`: без них instrumentation превращается в no-op и только проксирует вызовы.
Ошибки всегда пробрасываются исходным исключением, а метрики/спаны не содержат параметров запросов,
значений payload, query string, userinfo или ключей Redis. Второй/третий аргументы конструкторов —
`?MetricsRegistry` и `?Tracer`; для привязки к активному родительскому спану можно передать
`parentContextProvider: callable(): ?SpanContext`.

### БД — `InstrumentedConnection`

```php
use Renesans\Observability\Instrumentation\InstrumentedConnection;
use Renesans\Observability\Metrics\MetricsRegistry;
use Renesans\Observability\Tracing\Tracer;

$connection = new InstrumentedConnection(
    inner: $pdoConnection,          // Renesans\Database\ConnectionInterface
    metrics: $metricsRegistry,      // ?MetricsRegistry
    tracer: $tracer,                // ?Tracer
    parentContextProvider: static fn (): ?SpanContext => $currentSpanContext,
);
```

- Проксирует все методы `ConnectionInterface`, включая `transaction()` (callback получает
  декорированную обёртку, поэтому запросы внутри транзакции тоже инструментируются).
- Spans: `db.query` (`SpanKind::Client`) для `query`/`execute`/`beginTransaction`/`commit`/
  `rollBack`/`transaction`; атрибуты `db.system` (`postgres`/`mysql`/`sqlite`/иной драйвер),
  `db.operation` (`SELECT`/`INSERT`/`UPDATE`/`DELETE`/`BEGIN`/`COMMIT`/`ROLLBACK`/`TRANSACTION`) и
  нормализованный `db.statement` (комментарии и строковые/числовые литералы заменяются на `?`,
  длина ограничена; параметры не попадают в span).
- Метрики: `db_queries_total{system,operation,status}` (`status`=`ok`/`error`),
  `db_query_duration_seconds{system,operation}` histogram, `db_errors_total{system,operation}`.

### Очереди — `InstrumentedQueueDriver`

Декоратор реализует `QueueDriverInterface` и `FailedJobRetryInterface` и оборачивает драйвер до
передачи в `Queue`/`Worker`, поэтому retry/backoff/visibility timeout/dead-letter работают как раньше.
Обработка job измеряется от успешного `reserve()` до `ack()`/`release()`/`fail()`:

```php
use Renesans\Observability\Instrumentation\InstrumentedQueueDriver;
use Renesans\Queue\HandlerRegistry;
use Renesans\Queue\Queue;
use Renesans\Queue\Worker;

$driver = new InstrumentedQueueDriver(
    $innerDriver,        // QueueDriverInterface (memory/redis/database/...)
    $metricsRegistry,
    $tracer,
    $logger,             // ?Psr\Log\LoggerInterface — warning при ошибке job
);
$queue = new Queue($driver, $handlers, $options, null, $clock);
$queue->push('mail.send', ['to' => 'user@example.com']);
$worker = new Worker($driver, $handlers, $options, null, $clock);
$worker->run('default', 10);
```

- Spans: `queue.process` (`SpanKind::Consumer`) с атрибутами `messaging.system=renesans`,
  `messaging.operation=process`, `messaging.destination.name`, `queue.name`, `job.class`, `attempt`,
  `queue.job.status`, `queue.job.attempts` (и `queue.job.error_class` для dead-letter). Статус:
  `ok` для `done`, `error` для `released`/`dead_letter`/`failed`.
- Метрики: `queue_jobs_total{job,queue,status,attempt}` (`status`=`done`/`released`/`dead_letter`/`failed`),
  `queue_job_duration_seconds{job,queue}` histogram, `queue_jobs_failed_total{job,queue}`,
  `queue_job_lag_seconds{queue}` histogram (возраст job при reserve, если `createdAt > 0`),
  `queue_size{queue}` gauge (обновляется при `size()`/`clear()`).
- Payload и сообщения об ошибках в метрики/spans не попадают; при переданном `LoggerInterface`
  ошибки job дополнительно логируются warning-записью с `queue`/`job`/`attempt`/`status`/
  `duration`/`error_class`. `retryFailed()` делегируется драйверу, если тот реализует
  `FailedJobRetryInterface`.

### HTTP-клиент — `InstrumentedHttpClient`

Реализует PSR-18 `Psr\Http\Client\ClientInterface` и оборачивает любой клиент (в том числе
`Renesans\Http\Client\HttpClient`):

```php
use Renesans\Observability\Instrumentation\InstrumentedHttpClient;
use Renesans\Observability\Tracing\TraceContextPropagator;

$http = new InstrumentedHttpClient(
    inner: $httpClient,                 // PSR-18 ClientInterface
    metrics: $metricsRegistry,
    tracer: $tracer,
    propagator: new TraceContextPropagator(),
    parentContextProvider: static fn (): ?SpanContext => $currentSpanContext,
);
$response = $http->sendRequest($request);
```

- Создаёт клиентский span `HTTP <METHOD>` (`SpanKind::Client`) с `http.method`, безопасным `http.url`
  (без query/userinfo/fragment), `http.host`, `http.status_code`; статус `error` для 5xx и
  транспортных исключений (исключение записывается в span и пробрасывается).
- Внедряет W3C `traceparent` и `tracestate` через `TraceContextPropagator` в исходящий запрос
  (существующие trace-заголовки заменяются, остальные заголовки сохраняются).
- Метрики: `http_client_requests_total{method,host,status}` (`status`=HTTP-код или `error`),
  `http_client_request_duration_seconds{method,host}` histogram, `http_client_errors_total{method,host}`.
  В `host` попадает только hostname без порта, query и userinfo.

### Redis — `InstrumentedRedisClient`

`RedisClient` получил аддитивный опциональный hook `setCommandWrapper(?callable $wrapper): self`
(`$wrapper(string $command, callable(): mixed $operation): mixed`), который оборачивает `command()`,
`pipeline()` (`PIPELINE`), `multi()` (`MULTI`) и `subscribe()` (`SUBSCRIBE`) без изменения RESP3,
pipeline/pubsub и обработки ошибок. `InstrumentedRedisClient` — адаптер, устанавливающий этот hook:

```php
use Renesans\Observability\Instrumentation\InstrumentedRedisClient;

$instrumented = new InstrumentedRedisClient($redisClient, $metricsRegistry, $tracer);
$instrumented->client()->get('key'); // тот же RedisClient, hook уже установлен
// при необходимости: $instrumented->detach();
```

- Spans: `redis.command` (`SpanKind::Client`) с `db.system=redis`, `db.operation=<COMMAND>` и
  `db.redis.database`; только имя команды, без ключей/значений/аргументов.
- Метрики: `redis_commands_total{command,status}`, `redis_command_duration_seconds{command}`
  histogram, `redis_errors_total{command}`.
- Если нужен ручной вызов обработчика (например, для тестов/фасада), доступен
  `handleCommand(string $command, callable(): mixed $operation)`.

### Конфигурация `observability.instrumentation`

`ObservabilityServiceProvider` регистрирует декораторы только при `enabled: true` и возвращает их
как singleton-сервисы `InstrumentedConnection::class`, `InstrumentedQueueDriver::class`,
`InstrumentedHttpClient::class`, `InstrumentedRedisClient::class`. Внутренний сервис берётся из
опции (`connection`/`driver`/`client` или универсальный `inner`: инстанс либо id сервиса в
контейнере), а при отсутствии — из зарегистрированного `ConnectionInterface`, `QueueDriverInterface`
(или `QueueManager::connection()` для очередей), `ClientInterface`, `RedisClient`. Опция `class`
позволяет подменить класс декоратора (он должен иметь совместимый конструктор
`(inner, ?MetricsRegistry, ?Tracer, ...)` или быть зарегистрированным в контейнере):

```php
'observability' => [
    'instrumentation' => [
        'database' => ['enabled' => true],                    // 'connection' => 'db.default', 'class' => ...
        'queue' => ['enabled' => true],                       // 'driver' => 'queue.redis',   'class' => ...
        'http_client' => ['enabled' => true],                 // 'client' => ClientInterface::class, 'class' => ...
        'redis' => ['enabled' => true],                       // 'client' => RedisClient::class, 'class' => ...
    ],
],
```

По умолчанию все декораторы выключены. Конфигурация валидируется при загрузке провайдера/разрешении
сервиса; некорректные значения дают `ObservabilityException`.

## Сервис-провайдер (Application)

[`ObservabilityServiceProvider`](../application-bindings/src/Observability/ObservabilityServiceProvider.php) регистрирует в DI контейнере
health-, metrics-, tracing- и access-log сервисы из секции `observability`:

```php
<?php

declare(strict_types=1);

use Renesans\Application\Application;
use Renesans\Config\Config;
use Renesans\Config\Env;
use Renesans\Observability\AccessLog\AccessLogMiddleware;
use Renesans\Observability\Health\HealthRegistry;
use Renesans\Observability\Metrics\MetricsHandler;
use Renesans\Observability\Metrics\MetricsMiddleware;
use Renesans\Observability\Metrics\MetricsRegistry;
use Renesans\Bindings\Observability\ObservabilityServiceProvider;
use Renesans\Observability\Tracing\TracingMiddleware;

$app = new Application(__DIR__, new Config([
    'app' => ['name' => 'my-service'],
    'observability' => [
        'health' => [
            'checks' => [App\Health\DatabaseHealthCheck::class, 'app.cache_health'],
            'include_messages' => false,
            'include_details' => false,
        ],
        'metrics' => [
            'exclude_paths' => ['/health', '/health/live', '/health/ready', '/metrics'],
            'unmatched_route' => 'unmatched',
            'normalize_path' => true,
        ],
        'tracing' => [
            'service_name' => 'my-service',
            'service_version' => '1.0.0',
            'sampler' => 'ratio', // always_on | always_off | ratio | SamplerInterface
            'sample_rate' => 0.1,
            'inject_response_header' => true,
            // 'clock' => ClockInterface|service id,
            // 'processors' => [SpanProcessorInterface|service id],
            'otlp' => [
                'enabled' => true,
                'endpoint' => 'http://collector:4318',
                'headers' => ['Authorization' => 'Bearer token'],
                'timeout' => 5.0,
                'resource_attributes' => ['deployment.environment' => 'production'],
                'scope_name' => 'my-service',
                'scope_version' => '1.0.0',
                'batch_size' => 64,
                'max_queue_size' => 2048,
                // 'client' => PSR-18 client instance or service id,
            ],
        ],
        'access_log' => [
            'level' => 'info',
            'format' => 'json', // json | logfmt | AccessLogFormat
            'exclude_paths' => ['/health', '/health/live', '/health/ready', '/metrics'],
            'trusted_proxies' => ['10.0.0.0/8'],
            // 'logger' => LoggerInterface instance or service id,
        ],
    ],
]), new Env());

$app->register(new ObservabilityServiceProvider());
$app->boot();

$health = $app->get(HealthRegistry::class);
$metrics = $app->get(MetricsRegistry::class);
$metricsHandler = $app->get(MetricsHandler::class);
$metricsMiddleware = $app->get(MetricsMiddleware::class);
$tracingMiddleware = $app->get(TracingMiddleware::class);
$accessLog = $app->get(AccessLogMiddleware::class);
```

Провайдер ленивый: тяжёлые объекты создаются при первом разрешении сервиса. Он регистрирует
`HealthRegistry`, `LivenessHandler`, `ReadinessHandler`, `MetricsRegistry`, `MetricsHandler`,
`PrometheusHandler`, `MetricsMiddlewareOptions`, `MetricsMiddleware`, `TraceContextPropagator`,
`OtlpExporterOptions`, `OtlpExporter`, `OtlpSpanExporter`, `TracerProvider`, `Tracer`,
`TracingMiddleware`, `AccessLogOptions` и `AccessLogMiddleware`. При отсутствии секции
`observability` используются значения по умолчанию (без health-чеков, `AlwaysOnSampler`,
OTLP-процессор не подключается, JSON access log на уровне `info`).

- `health.checks` — список `HealthCheckInterface`-инстансов, имён сервисов или классов (резолвятся
  из контейнера); исключения проверок не раскрываются.
- `metrics.normalize_path` по умолчанию `true` (используется `PathNormalizer::normalize`).
- `endpoints` (`public`, `public_paths`, `protected_paths`, `bearer_token`/`token`, `basic_username`/`basic_password`, `ip_allowlist`, `trusted_proxies`) — политика доступа к `/metrics` и `/health*` (см. раздел «Доступ к служебным endpoint'ам»).
- `tracing.sampler` принимает `always_on`, `always_off`, `ratio`, `SamplerInterface` или массив
  `['type' => 'ratio', 'ratio' => ...]`; `tracing.otlp` можно задать булевым (`true`/`false`) или
  массивом опций `OtlpExporterOptions`/`OtlpSpanExporter`. При разрешении `OtlpSpanExporter`
  процессор добавляется в `TracerProvider`, а при `Application::shutdown()` вызывается
  `TracerProvider::shutdown()` с дозагрузкой буфера OTLP.
- `access_log.format` — `json` или `logfmt`; если `LoggerInterface` не зарегистрирован в контейнере,
  используется `Psr\Log\NullLogger`.

Любой готовый сервис (`HealthRegistry`, `MetricsRegistry`, `TracerProvider`, `OtlpSpanExporter`,
`AccessLogMiddleware` и т.д.) можно предварительно положить в контейнер — провайдер не перезаписывает
existing-регистрацию. Также поддерживаются переопределения через конфиг: `health.checks` инстансами,
`tracing.sampler`/`clock`/`processors`, `tracing.otlp.client`, `access_log.logger`. Некорректная
конфигурация даёт `Renesans\Observability\Exception\ObservabilityException`.

Для отдельного подключения пакету нужны `renesans/application` (и транзитивно `renesans/config`,
`renesans/di`).

## Тесты

```bash
docker compose exec -T php ./vendor/bin/phpunit --testsuite Observability
docker compose exec -T php ./vendor/bin/phpstan analyse --memory-limit=1G packages/observability
```

Покрытие: health ok/degraded/fail/503/скрытие деталей/исключения; counter/gauge/histogram/метки/экранирование/бакеты/реестр; `MetricsMiddleware` route/status/исключение/исключения путей/нормализация; W3C `traceparent`/`tracestate` parse/format/validation, сэмплеры, иерархия спанов, атрибуты/события/статусы/исключения, `inSpan`, `TracingMiddleware` extract/inject/ошибки; access log JSON/logfmt, доверенные прокси и CIDR, request_id/trace_id; OTLP payload/время/батчи/ошибки HTTP через fake PSR-18; `InstrumentedConnection`/`InstrumentedQueueDriver`/`InstrumentedHttpClient`/`InstrumentedRedisClient` — проксирование, метрики/спаны/ошибки/безопасная нормализация, W3C-заголовки, retry/dead-letter/очереди через `Worker`, отсутствие tracer/metrics, конфигурация и валидация `observability.instrumentation`.

## Профайлер и debug toolbar

Пространство имён `Renesans\Observability\Dev`:

- `Profiler`, `RequestProfile`, `ProfilerMiddleware`, `ProfilerHandler`,
  `ProfilerOptions` (`enabled`, `debug`, `toolbar`, `maxEntries`, `ttlSeconds`,
  `maxSectionEntries`, `maxToolbarBodyBytes`, `config`, `middleware`, `cspNonce`),
  `DebugToolbarRenderer`, `ProfileStoreInterface`/`InMemoryProfileStore` (LRU/TTL).
- В production (`debug=false`/`enabled=false`) middleware — no-op. В debug: `X-Debug-Token`
  (и `X-Request-Id`), внедрение toolbar в HTML-ответы (экранирование, CSP nonce, без изменения
  JSON/streaming/сжатых тел), JSON профиля через `ProfilerHandler` по `/_profiler/{token}`.
- `ProfilerCollectorInterface`/`Profiler::recordSql/recordHttpRequest/recordQueueOperation/
  recordLog/recordEvent` позволяют подключать источники событий (в т.ч. декораторы
  инструментации); профили in-memory и локальны для воркера.
