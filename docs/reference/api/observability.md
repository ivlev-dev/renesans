# Пакет `renesans/observability`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\Observability\AccessLog`, `Renesans\Observability\Dev`, `Renesans\Observability\Exception`, `Renesans\Observability\Health`, `Renesans\Observability\Instrumentation`, `Renesans\Observability\Metrics`, `Renesans\Observability\Otlp`, `Renesans\Observability\Security`, `Renesans\Observability\Tracing`. Публичных типов: 58.

## `Renesans\Observability\AccessLog\AccessLogFormat`

**final enum** · namespace `Renesans\Observability\AccessLog`

- Реализует: `BackedEnum`, `UnitEnum`

**Properties**

- `public readonly string $name`
- `public readonly string $value`

**Methods**

- `public static function cases(): array`
- `public static function from(string|int $value): static`
- `public static function tryFrom(string|int $value): ?static`

## `Renesans\Observability\AccessLog\AccessLogMiddleware`

**final class** · namespace `Renesans\Observability\AccessLog`

- Реализует: `Psr\Http\Server\MiddlewareInterface`

**Methods**

- `public function __construct(Psr\Log\LoggerInterface $logger, ?Renesans\Observability\AccessLog\AccessLogOptions $options = null)`
- `public function process(Psr\Http\Message\ServerRequestInterface $request, Psr\Http\Server\RequestHandlerInterface $handler): Psr\Http\Message\ResponseInterface`

## `Renesans\Observability\AccessLog\AccessLogOptions`

**final readonly class** · namespace `Renesans\Observability\AccessLog`

**Properties**

- `public readonly Renesans\Observability\AccessLog\AccessLogFormat $format`
- `public readonly array $excludePaths`
- `public readonly array $trustedProxies`
- `public readonly string $level`

**Methods**

- `public function __construct(string $level = Psr\Log\LogLevel::INFO, Renesans\Observability\AccessLog\AccessLogFormat $format = Renesans\Observability\AccessLog\AccessLogFormat::Json, array $excludePaths = [0 => '/health', 1 => '/health/live', 2 => '/health/ready', 3 => '/metrics'], array $trustedProxies = [])`

## `Renesans\Observability\AccessLog\ClientIpResolver`

**final class** · namespace `Renesans\Observability\AccessLog`

**Methods**

- `public function __construct(array $trustedProxies = [])`
- `public static function remoteAddress(Psr\Http\Message\ServerRequestInterface $request): string`
- `public function resolve(Psr\Http\Message\ServerRequestInterface $request): string`

## `Renesans\Observability\Dev\DebugToolbarRenderer`

**final class** · namespace `Renesans\Observability\Dev`

Renders the compact debug toolbar and safely injects it into HTML responses.

**Methods**

- `public function __construct(?string $cspNonce = null, int $maxBodyBytes = 2000000)`
- `public function inject(Psr\Http\Message\ResponseInterface $response, Renesans\Observability\Dev\RequestProfile $profile): Psr\Http\Message\ResponseInterface`
- `public function render(Renesans\Observability\Dev\RequestProfile $profile): string`

## `Renesans\Observability\Dev\InMemoryProfileStore`

**final class** · namespace `Renesans\Observability\Dev`

Bounded in-memory LRU store with TTL for request profiles.

- Реализует: `Renesans\Observability\Dev\ProfileStoreInterface`

**Methods**

- `public function __construct(int $maxEntries = 50, float $ttlSeconds = 300.0, ?callable $clock = null)`
- `public function clear(): void`
- `public function count(): int`
- `public function get(string $token): ?Renesans\Observability\Dev\RequestProfile`
- `public function has(string $token): bool`
- `public function save(Renesans\Observability\Dev\RequestProfile $profile): void`

## `Renesans\Observability\Dev\ProfileStoreInterface`

**interface** · namespace `Renesans\Observability\Dev`

Storage for finished request profiles.

**Methods**

- `public function clear(): void`
- `public function count(): int`
- `public function get(string $token): ?Renesans\Observability\Dev\RequestProfile`
- `public function has(string $token): bool`
- `public function save(Renesans\Observability\Dev\RequestProfile $profile): void`

## `Renesans\Observability\Dev\Profiler`

**final class** · namespace `Renesans\Observability\Dev`

Collects request profiles and exposes collector hooks used by instrumentation. Active profiles are tracked per Fiber (or in the main execution context), so concurrent coroutine-based requests do not mix their collected SQL/HTTP data.

- Реализует: `Renesans\Observability\Dev\ProfilerCollectorInterface`

**Methods**

- `public function __construct(?Renesans\Observability\Dev\ProfileStoreInterface $store = null, int $maxSectionEntries = 100, ?callable $clock = null)`
- `public function clear(): void`
- `public function getProfile(string $token): ?Renesans\Observability\Dev\RequestProfile`
- `public function getStore(): Renesans\Observability\Dev\ProfileStoreInterface`
- `public function recordEvent(string $name, float $durationMs = 0.0, array $details = []): void`
- `public function recordHttpRequest(string $method, string $url, ?int $status, float $durationMs, string $outcome = 'ok'): void`
- `public function recordLog(string $level, string $message, array $context = []): void`
- `public function recordQueueOperation(string $queue, string $jobClass, string $operation, float $durationMs, string $status = 'ok'): void`
- `public function recordSql(string $sql, float $durationMs, string $status = 'ok', ?string $driver = null): void`

## `Renesans\Observability\Dev\ProfilerCollectorInterface`

**interface** · namespace `Renesans\Observability\Dev`

Collector hook for profiler-aware instrumentation (SQL, HTTP client, queue, logs). Implementations must never throw from these methods and should be cheap when no request profile is active.

**Methods**

- `public function recordHttpRequest(string $method, string $url, ?int $status, float $durationMs, string $outcome = 'ok'): void`
- `public function recordLog(string $level, string $message, array $context = []): void`
- `public function recordQueueOperation(string $queue, string $jobClass, string $operation, float $durationMs, string $status = 'ok'): void`
- `public function recordSql(string $sql, float $durationMs, string $status = 'ok', ?string $driver = null): void`

## `Renesans\Observability\Dev\ProfilerHandler`

**final class** · namespace `Renesans\Observability\Dev`

PSR-15 endpoint returning a stored request profile as JSON. Handles /\_profiler/{token}, /\_profiler/{token}.json and a router-provided {token} attribute. In production (debug=false or enabled=false) it always responds with 404, revealing nothing about stored profiles.

- Реализует: `Psr\Http\Server\RequestHandlerInterface`

**Methods**

- `public function __construct(Renesans\Observability\Dev\Profiler $profiler, Renesans\Observability\Dev\ProfilerOptions|bool|null $options = null)`
- `public function handle(Psr\Http\Message\ServerRequestInterface $request): Psr\Http\Message\ResponseInterface`

## `Renesans\Observability\Dev\ProfilerMiddleware`

**final class** · namespace `Renesans\Observability\Dev`

Collects a RequestProfile for each request and injects a compact debug toolbar into HTML responses when the profiler is enabled in debug mode. In production (debug=false or enabled=false) the middleware is a no-op. JSON, streaming and compressed responses only receive X-Debug-Token / X-Request-Id headers; their bodies are never modified.

- Реализует: `Psr\Http\Server\MiddlewareInterface`

**Methods**

- `public function __construct(Renesans\Observability\Dev\Profiler $profiler, Renesans\Observability\Dev\ProfilerOptions|bool|null $options = null)`
- `public function process(Psr\Http\Message\ServerRequestInterface $request, Psr\Http\Server\RequestHandlerInterface $handler): Psr\Http\Message\ResponseInterface`

## `Renesans\Observability\Dev\ProfilerOptions`

**final readonly class** · namespace `Renesans\Observability\Dev`

Runtime options for profiler middleware and endpoint. The profiler is active only when both enabled and debug are true, so a production configuration (app.debug = false) remains a complete no-op.

**Properties**

- `public readonly ?string $cspNonce`
- `public readonly array $config`
- `public readonly array $middleware`
- `public readonly bool $debug`
- `public readonly bool $enabled`
- `public readonly bool $toolbar`
- `public readonly float $ttlSeconds`
- `public readonly int $maxEntries`
- `public readonly int $maxSectionEntries`
- `public readonly int $maxToolbarBodyBytes`

**Methods**

- `public function __construct(bool $enabled = true, bool $debug = false, bool $toolbar = true, int $maxEntries = 50, float $ttlSeconds = 300.0, int $maxSectionEntries = 100, int $maxToolbarBodyBytes = 2000000, array $config = [], array $middleware = [], ?string $cspNonce = null)`
- `public function isActive(): bool`

## `Renesans\Observability\Dev\RequestProfile`

**final readonly class** · namespace `Renesans\Observability\Dev`

Immutable snapshot of a single profiled HTTP request.

**Properties**

- `public readonly ?string $controller`
- `public readonly ?string $handler`
- `public readonly ?string $requestId`
- `public readonly ?string $route`
- `public readonly ?string $traceId`
- `public readonly array $config`
- `public readonly array $httpRequests`
- `public readonly array $logs`
- `public readonly array $middleware`
- `public readonly array $queueOperations`
- `public readonly array $sqlQueries`
- `public readonly array $timeline`
- `public readonly float $durationMs`
- `public readonly float $finishedAt`
- `public readonly float $httpDurationMs`
- `public readonly float $queueDurationMs`
- `public readonly float $sqlDurationMs`
- `public readonly float $startedAt`
- `public readonly int $memoryPeakBytes`
- `public readonly int $status`
- `public readonly string $method`
- `public readonly string $path`
- `public readonly string $token`

**Methods**

- `public function __construct(string $token, string $method, string $path, int $status, float $startedAt, float $finishedAt, float $durationMs, int $memoryPeakBytes, ?string $route, ?string $handler, ?string $controller, ?string $requestId, ?string $traceId, array $middleware, array $sqlQueries, float $sqlDurationMs, array $httpRequests, float $httpDurationMs, array $queueOperations, float $queueDurationMs, array $logs, array $config, array $timeline)`
- `public function errorLogCount(): int`
- `public function httpCount(): int`
- `public function queueCount(): int`
- `public function sqlCount(): int`
- `public function toArray(): array`

## `Renesans\Observability\Exception\ObservabilityException`

**class** · namespace `Renesans\Observability\Exception`

- Наследует: `RuntimeException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Observability\Health\HealthCheckInterface`

**interface** · namespace `Renesans\Observability\Health`

**Methods**

- `public function check(): Renesans\Observability\Health\HealthCheckResult`
- `public function name(): string`

## `Renesans\Observability\Health\HealthCheckResult`

**final readonly class** · namespace `Renesans\Observability\Health`

**Properties**

- `public readonly ?float $duration`
- `public readonly Renesans\Observability\Health\HealthStatus $status`
- `public readonly array $details`
- `public readonly string $message`

**Methods**

- `public function __construct(Renesans\Observability\Health\HealthStatus $status, string $message = '', array $details = [], ?float $duration = null)`
- `public static function degraded(string $message = 'degraded', array $details = [], ?float $duration = null): Renesans\Observability\Health\HealthCheckResult`
- `public static function fail(string $message = 'fail', array $details = [], ?float $duration = null): Renesans\Observability\Health\HealthCheckResult`
- `public function isDegraded(): bool`
- `public function isFail(): bool`
- `public function isOk(): bool`
- `public static function ok(string $message = 'ok', array $details = [], ?float $duration = null): Renesans\Observability\Health\HealthCheckResult`
- `public function toArray(bool $includeMessages = false, bool $includeDetails = false): array`

## `Renesans\Observability\Health\HealthRegistry`

**final class** · namespace `Renesans\Observability\Health`

**Cases / Constants**

- `public const float DEFAULT_TIMEOUT_SECONDS = 5.0`

**Methods**

- `public function __construct(?float $defaultTimeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS)`
- `public function checks(): array`
- `public function register(Renesans\Observability\Health\HealthCheckInterface $check): Renesans\Observability\Health\HealthRegistry`
- `public function runAll(?float $timeoutSeconds = null): Renesans\Observability\Health\HealthReport`

## `Renesans\Observability\Health\HealthReport`

**final readonly class** · namespace `Renesans\Observability\Health`

**Properties**

- `public readonly Renesans\Observability\Health\HealthStatus $status`
- `public readonly array $checks`

**Methods**

- `public function __construct(Renesans\Observability\Health\HealthStatus $status, array $checks)`
- `public function isDegraded(): bool`
- `public function isFail(): bool`
- `public function isOk(): bool`
- `public function toArray(bool $includeMessages = false, bool $includeDetails = false): array`

## `Renesans\Observability\Health\HealthStatus`

**final enum** · namespace `Renesans\Observability\Health`

- Реализует: `BackedEnum`, `UnitEnum`

**Properties**

- `public readonly string $name`
- `public readonly string $value`

**Methods**

- `public static function cases(): array`
- `public static function from(string|int $value): static`
- `public static function tryFrom(string|int $value): ?static`

## `Renesans\Observability\Health\LivenessHandler`

**final class** · namespace `Renesans\Observability\Health`

- Реализует: `Psr\Http\Server\RequestHandlerInterface`

**Methods**

- `public function __construct(?Renesans\Observability\Security\EndpointAccessPolicy $accessPolicy = null)`
- `public function __invoke(Psr\Http\Message\ServerRequestInterface $request): Psr\Http\Message\ResponseInterface`
- `public function handle(Psr\Http\Message\ServerRequestInterface $request): Psr\Http\Message\ResponseInterface`

## `Renesans\Observability\Health\ReadinessHandler`

**final class** · namespace `Renesans\Observability\Health`

- Реализует: `Psr\Http\Server\RequestHandlerInterface`

**Methods**

- `public function __construct(Renesans\Observability\Health\HealthRegistry $registry, bool $includeMessages = false, bool $includeDetails = false, ?Renesans\Observability\Security\EndpointAccessPolicy $accessPolicy = null)`
- `public function __invoke(Psr\Http\Message\ServerRequestInterface $request): Psr\Http\Message\ResponseInterface`
- `public function handle(Psr\Http\Message\ServerRequestInterface $request): Psr\Http\Message\ResponseInterface`

## `Renesans\Observability\Instrumentation\InstrumentedConnection`

**final class** · namespace `Renesans\Observability\Instrumentation`

- Реализует: `Renesans\Database\ConnectionInterface`

**Methods**

- `public function __construct(Renesans\Database\ConnectionInterface $connection, ?Renesans\Observability\Metrics\MetricsRegistry $metrics = null, ?Renesans\Observability\Tracing\Tracer $tracer = null, ?callable $parentContextProvider = null, ?Renesans\Observability\Dev\ProfilerCollectorInterface $collector = null)`
- `public function beginTransaction(): void`
- `public function close(): void`
- `public function commit(): void`
- `public function execute(string $sql, array $params = []): Renesans\Database\Result`
- `public function getDriverName(): string`
- `public function inTransaction(): bool`
- `public function isClosed(): bool`
- `public function lastInsertId(): ?string`
- `public function query(string $sql, array $params = []): Renesans\Database\Result`
- `public function rollBack(): void`
- `public function transaction(callable $callback): mixed`

## `Renesans\Observability\Instrumentation\InstrumentedHttpClient`

**final class** · namespace `Renesans\Observability\Instrumentation`

- Реализует: `Psr\Http\Client\ClientInterface`

**Methods**

- `public function __construct(Psr\Http\Client\ClientInterface $client, ?Renesans\Observability\Metrics\MetricsRegistry $metrics = null, ?Renesans\Observability\Tracing\Tracer $tracer = null, ?Renesans\Observability\Tracing\TraceContextPropagator $propagator = null, ?callable $parentContextProvider = null, ?Renesans\Observability\Dev\ProfilerCollectorInterface $collector = null)`
- `public function getClient(): Psr\Http\Client\ClientInterface`
- `public function sendRequest(Psr\Http\Message\RequestInterface $request): Psr\Http\Message\ResponseInterface`

## `Renesans\Observability\Instrumentation\InstrumentedQueueDriver`

**final class** · namespace `Renesans\Observability\Instrumentation`

- Реализует: `Renesans\Queue\FailedJobRetryInterface`, `Renesans\Queue\QueueDriverInterface`, `Renesans\Queue\QueueLeaseRenewalInterface`

**Methods**

- `public function __construct(Renesans\Queue\QueueDriverInterface $driver, ?Renesans\Observability\Metrics\MetricsRegistry $metrics = null, ?Renesans\Observability\Tracing\Tracer $tracer = null, ?Psr\Log\LoggerInterface $logger = null, ?callable $parentContextProvider = null, ?Renesans\Observability\Dev\ProfilerCollectorInterface $collector = null)`
- `public function ack(Renesans\Queue\QueueMessage $message): void`
- `public function clear(string $queue): void`
- `public function delete(Renesans\Queue\QueueMessage $message): void`
- `public function fail(Renesans\Queue\QueueMessage $message, int $now, ?string $errorClass = null, ?string $errorMessage = null): void`
- `public function failedJobs(string $queue, ?int $limit = null): array`
- `public function purgeFailed(string $queue): int`
- `public function push(Renesans\Queue\QueueMessage $message): string`
- `public function release(Renesans\Queue\QueueMessage $message, int $delaySeconds, int $now): void`
- `public function renew(Renesans\Queue\QueueMessage $message, int $now, int $visibilityTimeout): int`
- `public function reserve(string $queue, int $now, int $visibilityTimeout): ?Renesans\Queue\ReservedJob`
- `public function retryFailed(string $queue, ?string $id = null): int`
- `public function size(string $queue): int`

## `Renesans\Observability\Instrumentation\InstrumentedRedisClient`

**final class** · namespace `Renesans\Observability\Instrumentation`

**Methods**

- `public function __construct(Renesans\Redis\RedisClient $client, ?Renesans\Observability\Metrics\MetricsRegistry $metrics = null, ?Renesans\Observability\Tracing\Tracer $tracer = null, ?callable $parentContextProvider = null)`
- `public function client(): Renesans\Redis\RedisClient`
- `public function detach(): void`
- `public function handleCommand(string $command, callable $operation): mixed`

## `Renesans\Observability\Metrics\Counter`

**final class** · namespace `Renesans\Observability\Metrics`

- Реализует: `Renesans\Observability\Metrics\MetricInterface`

**Methods**

- `public function __construct(string $name, string $help = '', int $maxSeries = 10000)`
- `public function help(): string`
- `public function inc(float $amount = 1.0): Renesans\Observability\Metrics\Counter`
- `public function name(): string`
- `public function render(): string`
- `public function reset(): void`
- `public function value(): float`
- `public function withLabels(array $labels): Renesans\Observability\Metrics\Counter`

## `Renesans\Observability\Metrics\Gauge`

**final class** · namespace `Renesans\Observability\Metrics`

- Реализует: `Renesans\Observability\Metrics\MetricInterface`

**Methods**

- `public function __construct(string $name, string $help = '', int $maxSeries = 10000)`
- `public function dec(float $amount = 1.0): Renesans\Observability\Metrics\Gauge`
- `public function help(): string`
- `public function inc(float $amount = 1.0): Renesans\Observability\Metrics\Gauge`
- `public function name(): string`
- `public function render(): string`
- `public function reset(): void`
- `public function set(float $value): Renesans\Observability\Metrics\Gauge`
- `public function value(): float`
- `public function withLabels(array $labels): Renesans\Observability\Metrics\Gauge`

## `Renesans\Observability\Metrics\Histogram`

**final class** · namespace `Renesans\Observability\Metrics`

- Реализует: `Renesans\Observability\Metrics\MetricInterface`

**Cases / Constants**

- `public const DEFAULT_BUCKETS = [0 => 0.005, 1 => 0.01, 2 => 0.025, 3 => 0.05, 4 => 0.1, 5 => 0.25, 6 => 0.5, 7 => 1.0, 8 => 2.5, 9 => 5.0, 10 => 10.0]`

**Methods**

- `public function __construct(string $name, string $help = '', array $buckets = self::DEFAULT_BUCKETS, int $maxSeries = 10000)`
- `public function buckets(): array`
- `public function count(): int`
- `public function help(): string`
- `public function name(): string`
- `public function observe(float $value): Renesans\Observability\Metrics\Histogram`
- `public function render(): string`
- `public function reset(): void`
- `public function sum(): float`
- `public function withLabels(array $labels): Renesans\Observability\Metrics\Histogram`

## `Renesans\Observability\Metrics\MetricInterface`

**interface** · namespace `Renesans\Observability\Metrics`

**Methods**

- `public function name(): string`
- `public function render(): string`
- `public function reset(): void`

## `Renesans\Observability\Metrics\MetricsHandler`

**final class** · namespace `Renesans\Observability\Metrics`

- Реализует: `Psr\Http\Server\RequestHandlerInterface`

**Cases / Constants**

- `public const CONTENT_TYPE = 'text/plain; version=0.0.4; charset=utf-8'`

**Methods**

- `public function __construct(Renesans\Observability\Metrics\MetricsRegistry $registry, ?Renesans\Observability\Security\EndpointAccessPolicy $accessPolicy = null)`
- `public function __invoke(Psr\Http\Message\ServerRequestInterface $request): Psr\Http\Message\ResponseInterface`
- `public function handle(Psr\Http\Message\ServerRequestInterface $request): Psr\Http\Message\ResponseInterface`

## `Renesans\Observability\Metrics\MetricsMiddleware`

**final class** · namespace `Renesans\Observability\Metrics`

- Реализует: `Psr\Http\Server\MiddlewareInterface`

**Methods**

- `public function __construct(Renesans\Observability\Metrics\MetricsRegistry $registry, ?Renesans\Observability\Metrics\MetricsMiddlewareOptions $options = null)`
- `public function process(Psr\Http\Message\ServerRequestInterface $request, Psr\Http\Server\RequestHandlerInterface $handler): Psr\Http\Message\ResponseInterface`

## `Renesans\Observability\Metrics\MetricsMiddlewareOptions`

**final readonly class** · namespace `Renesans\Observability\Metrics`

**Properties**

- `public readonly array $excludePaths`
- `public readonly int $maxRouteCardinality`
- `public readonly int $maxRouteLength`
- `public readonly string $overflowRoute`
- `public readonly string $unmatchedRoute`

**Methods**

- `public function __construct(array $excludePaths = [0 => '/health', 1 => '/health/live', 2 => '/health/ready', 3 => '/metrics'], string $unmatchedRoute = 'unmatched', ?callable $normalizePath = null, string $overflowRoute = '*', int $maxRouteCardinality = 512, int $maxRouteLength = 256)`
- `public function isExcluded(string $path, ?string $route): bool`
- `public function normalizePath(string $path): ?string`

## `Renesans\Observability\Metrics\MetricsRegistry`

**final class** · namespace `Renesans\Observability\Metrics`

**Methods**

- `public function all(): array`
- `public function counter(string $name, string $help = ''): Renesans\Observability\Metrics\Counter`
- `public function gauge(string $name, string $help = ''): Renesans\Observability\Metrics\Gauge`
- `public function get(string $name): ?Renesans\Observability\Metrics\MetricInterface`
- `public function has(string $name): bool`
- `public function histogram(string $name, string $help = '', array $buckets = Renesans\Observability\Metrics\Histogram::DEFAULT_BUCKETS): Renesans\Observability\Metrics\Histogram`
- `public function register(Renesans\Observability\Metrics\MetricInterface $metric): Renesans\Observability\Metrics\MetricsRegistry`
- `public function render(): string`
- `public function reset(): void`

## `Renesans\Observability\Metrics\PathNormalizer`

**final class** · namespace `Renesans\Observability\Metrics`

**Methods**

- `public static function normalize(string $path): string`

## `Renesans\Observability\Metrics\PrometheusHandler`

**final class** · namespace `Renesans\Observability\Metrics`

- Реализует: `Psr\Http\Server\RequestHandlerInterface`

**Methods**

- `public function __construct(Renesans\Observability\Metrics\MetricsRegistry $registry, ?Renesans\Observability\Security\EndpointAccessPolicy $accessPolicy = null)`
- `public function __invoke(Psr\Http\Message\ServerRequestInterface $request): Psr\Http\Message\ResponseInterface`
- `public function handle(Psr\Http\Message\ServerRequestInterface $request): Psr\Http\Message\ResponseInterface`

## `Renesans\Observability\Otlp\OtlpExporter`

**final class** · namespace `Renesans\Observability\Otlp`

**Methods**

- `public function __construct(?Psr\Http\Client\ClientInterface $client = null, ?Renesans\Observability\Otlp\OtlpExporterOptions $options = null)`
- `public function buildPayload(array $spans): array`
- `public function export(array $spans): bool`
- `public function getLastError(): ?string`
- `public function getLastStatusCode(): ?int`
- `public function getOptions(): Renesans\Observability\Otlp\OtlpExporterOptions`
- `public function toJson(array $spans): string`

## `Renesans\Observability\Otlp\OtlpExporterOptions`

**final readonly class** · namespace `Renesans\Observability\Otlp`

**Properties**

- `public readonly ?string $scopeVersion`
- `public readonly array $headers`
- `public readonly array $resourceAttributes`
- `public readonly bool $allowInsecureHttp`
- `public readonly float $timeout`
- `public readonly string $endpoint`
- `public readonly string $scopeName`
- `public readonly string $serviceName`

**Methods**

- `public function __construct(string $endpoint = 'http://localhost:4318', array $headers = [], float $timeout = 5.0, string $serviceName = 'renesans', array $resourceAttributes = [], string $scopeName = 'renesans', ?string $scopeVersion = null, bool $allowInsecureHttp = false)`
- `public function __debugInfo(): array`
- `public function tracesEndpoint(): string`

## `Renesans\Observability\Otlp\OtlpSpanExporter`

**final class** · namespace `Renesans\Observability\Otlp`

- Реализует: `Renesans\Observability\Tracing\SpanProcessorInterface`

**Methods**

- `public function __construct(Renesans\Observability\Otlp\OtlpExporter $exporter, int $batchSize = 64, int $maxQueueSize = 2048, int $maxRetries = 3, float $retryBaseDelaySeconds = 0.05)`
- `public function flush(): bool`
- `public function forceFlush(): bool`
- `public function getBatchSize(): int`
- `public function getBufferedCount(): int`
- `public function getDroppedCount(): int`
- `public function getExporter(): Renesans\Observability\Otlp\OtlpExporter`
- `public function onEnd(Renesans\Observability\Tracing\Span $span): void`
- `public function shutdown(): void`

## `Renesans\Observability\Security\EndpointAccessMiddleware`

**final class** · namespace `Renesans\Observability\Security`

- Реализует: `Psr\Http\Server\MiddlewareInterface`

**Methods**

- `public function __construct(Renesans\Observability\Security\EndpointAccessPolicy $policy)`
- `public function getPolicy(): Renesans\Observability\Security\EndpointAccessPolicy`
- `public function process(Psr\Http\Message\ServerRequestInterface $request, Psr\Http\Server\RequestHandlerInterface $handler): Psr\Http\Message\ResponseInterface`

## `Renesans\Observability\Security\EndpointAccessOptions`

**final readonly class** · namespace `Renesans\Observability\Security`

**Cases / Constants**

- `public const array DEFAULT_PROTECTED_PATHS = [0 => '/metrics', 1 => '/health', 2 => '/health/live', 3 => '/health/ready']`

**Properties**

- `public readonly ?string $basicPassword`
- `public readonly ?string $basicUsername`
- `public readonly ?string $bearerToken`
- `public readonly array $ipAllowlist`
- `public readonly array $protectedPaths`
- `public readonly array $publicPaths`
- `public readonly array $trustedProxies`
- `public readonly bool $public`

**Methods**

- `public function __construct(bool $public = false, array $publicPaths = [], array $protectedPaths = self::DEFAULT_PROTECTED_PATHS, ?string $bearerToken = null, ?string $basicUsername = null, ?string $basicPassword = null, array $ipAllowlist = [], array $trustedProxies = [])`
- `public function __debugInfo(): array`
- `public function hasCredentials(): bool`
- `public function hasIpAllowlist(): bool`

## `Renesans\Observability\Security\EndpointAccessPolicy`

**final class** · namespace `Renesans\Observability\Security`

**Methods**

- `public function __construct(Renesans\Observability\Security\EndpointAccessOptions $options)`
- `public function allows(Psr\Http\Message\ServerRequestInterface $request, bool $pathAware = true): bool`
- `public function enforce(Psr\Http\Message\ServerRequestInterface $request, bool $pathAware = true): ?Psr\Http\Message\ResponseInterface`
- `public function isProtectedPath(string $path): bool`
- `public function options(): Renesans\Observability\Security\EndpointAccessOptions`

## `Renesans\Observability\Tracing\AlwaysOffSampler`

**final class** · namespace `Renesans\Observability\Tracing`

- Реализует: `Renesans\Observability\Tracing\SamplerInterface`

**Methods**

- `public function shouldSample(?Renesans\Observability\Tracing\SpanContext $parent, string $traceId, string $name): bool`

## `Renesans\Observability\Tracing\AlwaysOnSampler`

**final class** · namespace `Renesans\Observability\Tracing`

- Реализует: `Renesans\Observability\Tracing\SamplerInterface`

**Methods**

- `public function shouldSample(?Renesans\Observability\Tracing\SpanContext $parent, string $traceId, string $name): bool`

## `Renesans\Observability\Tracing\ClockInterface`

**interface** · namespace `Renesans\Observability\Tracing`

**Methods**

- `public function now(): float`

## `Renesans\Observability\Tracing\SamplerInterface`

**interface** · namespace `Renesans\Observability\Tracing`

**Methods**

- `public function shouldSample(?Renesans\Observability\Tracing\SpanContext $parent, string $traceId, string $name): bool`

## `Renesans\Observability\Tracing\Span`

**final class** · namespace `Renesans\Observability\Tracing`

**Methods**

- `public function __construct(string $name, Renesans\Observability\Tracing\SpanKind $kind, Renesans\Observability\Tracing\SpanContext $context, ?Renesans\Observability\Tracing\SpanContext $parentContext = null, ?float $startTime = null, ?callable $onEnd = null, ?Renesans\Observability\Tracing\ClockInterface $clock = null, array $attributes = [])`
- `public function addEvent(string $name, array $attributes = [], ?float $timestamp = null): Renesans\Observability\Tracing\Span`
- `public function durationSeconds(): ?float`
- `public function end(?float $endTime = null): void`
- `public function getAttribute(string $key): string|int|float|bool|null`
- `public function getAttributes(): array`
- `public function getContext(): Renesans\Observability\Tracing\SpanContext`
- `public function getEndTime(): ?float`
- `public function getEvents(): array`
- `public function getKind(): Renesans\Observability\Tracing\SpanKind`
- `public function getName(): string`
- `public function getParentContext(): ?Renesans\Observability\Tracing\SpanContext`
- `public function getStartTime(): float`
- `public function getStatus(): Renesans\Observability\Tracing\SpanStatus`
- `public function getStatusDescription(): ?string`
- `public function isEnded(): bool`
- `public function isSampled(): bool`
- `public function recordException(Throwable $exception, ?float $timestamp = null, array $attributes = []): Renesans\Observability\Tracing\Span`
- `public function setAttribute(string $key, string|int|float|bool $value): Renesans\Observability\Tracing\Span`
- `public function setAttributes(array $attributes): Renesans\Observability\Tracing\Span`
- `public function setStatus(Renesans\Observability\Tracing\SpanStatus $status, ?string $description = null): Renesans\Observability\Tracing\Span`
- `public function updateName(string $name): Renesans\Observability\Tracing\Span`

## `Renesans\Observability\Tracing\SpanContext`

**final readonly class** · namespace `Renesans\Observability\Tracing`

**Cases / Constants**

- `public const TRACE_FLAG_SAMPLED = 1`

**Properties**

- `public readonly ?string $traceState`
- `public readonly int $traceFlags`
- `public readonly string $spanId`
- `public readonly string $traceId`

**Methods**

- `public function __construct(string $traceId, string $spanId, int $traceFlags = 0, ?string $traceState = null)`
- `public static function generate(bool $sampled = true, ?string $traceState = null): Renesans\Observability\Tracing\SpanContext`
- `public function isSampled(): bool`
- `public function traceparent(): string`
- `public function withSampled(bool $sampled = true): Renesans\Observability\Tracing\SpanContext`
- `public function withTraceFlags(int $traceFlags): Renesans\Observability\Tracing\SpanContext`
- `public function withTraceState(?string $traceState): Renesans\Observability\Tracing\SpanContext`

## `Renesans\Observability\Tracing\SpanEvent`

**final readonly class** · namespace `Renesans\Observability\Tracing`

**Properties**

- `public readonly array $attributes`
- `public readonly float $timestamp`
- `public readonly string $name`

**Methods**

- `public function __construct(string $name, float $timestamp, array $attributes = [])`

## `Renesans\Observability\Tracing\SpanKind`

**final enum** · namespace `Renesans\Observability\Tracing`

- Реализует: `BackedEnum`, `UnitEnum`

**Properties**

- `public readonly string $name`
- `public readonly string $value`

**Methods**

- `public static function cases(): array`
- `public static function from(string|int $value): static`
- `public static function tryFrom(string|int $value): ?static`

## `Renesans\Observability\Tracing\SpanProcessorInterface`

**interface** · namespace `Renesans\Observability\Tracing`

**Methods**

- `public function forceFlush(): bool`
- `public function onEnd(Renesans\Observability\Tracing\Span $span): void`
- `public function shutdown(): void`

## `Renesans\Observability\Tracing\SpanStatus`

**final enum** · namespace `Renesans\Observability\Tracing`

- Реализует: `BackedEnum`, `UnitEnum`

**Properties**

- `public readonly string $name`
- `public readonly string $value`

**Methods**

- `public static function cases(): array`
- `public static function from(string|int $value): static`
- `public static function tryFrom(string|int $value): ?static`

## `Renesans\Observability\Tracing\SystemClock`

**final class** · namespace `Renesans\Observability\Tracing`

- Реализует: `Renesans\Observability\Tracing\ClockInterface`

**Methods**

- `public function now(): float`

## `Renesans\Observability\Tracing\TraceContext`

**final class** · namespace `Renesans\Observability\Tracing`

**Methods**

- `public static function format(Renesans\Observability\Tracing\SpanContext $context): string`
- `public static function formatTraceparent(Renesans\Observability\Tracing\SpanContext $context): string`
- `public static function generateSpanId(): string`
- `public static function generateTraceId(): string`
- `public static function isValidTraceState(string $header): bool`
- `public static function isValidTraceparent(string $traceparent): bool`
- `public static function parse(string $traceparent, ?string $traceState = null): ?Renesans\Observability\Tracing\SpanContext`
- `public static function parseTraceState(?string $header): ?string`
- `public static function parseTraceparent(string $traceparent): ?Renesans\Observability\Tracing\SpanContext`

## `Renesans\Observability\Tracing\TraceContextPropagator`

**final class** · namespace `Renesans\Observability\Tracing`

**Methods**

- `public function extract(Psr\Http\Message\ServerRequestInterface $request): ?Renesans\Observability\Tracing\SpanContext`
- `public function extractFromHeaders(array $headers): ?Renesans\Observability\Tracing\SpanContext`
- `public function inject(array $headers, Renesans\Observability\Tracing\SpanContext $context): array`

## `Renesans\Observability\Tracing\TraceIdRatioBasedSampler`

**final class** · namespace `Renesans\Observability\Tracing`

- Реализует: `Renesans\Observability\Tracing\SamplerInterface`

**Methods**

- `public function __construct(float $ratio)`
- `public function getRatio(): float`
- `public function shouldSample(?Renesans\Observability\Tracing\SpanContext $parent, string $traceId, string $name): bool`

## `Renesans\Observability\Tracing\Tracer`

**final class** · namespace `Renesans\Observability\Tracing`

**Methods**

- `public function __construct(Renesans\Observability\Tracing\TracerProvider $provider, string $name = 'renesans', ?string $version = null)`
- `public function getName(): string`
- `public function getProvider(): Renesans\Observability\Tracing\TracerProvider`
- `public function getVersion(): ?string`
- `public function inSpan(string $name, callable $callback, Renesans\Observability\Tracing\SpanKind $kind = Renesans\Observability\Tracing\SpanKind::Internal, ?Renesans\Observability\Tracing\SpanContext $parent = null, array $attributes = []): mixed`
- `public function startSpan(string $name, Renesans\Observability\Tracing\SpanKind $kind = Renesans\Observability\Tracing\SpanKind::Internal, ?Renesans\Observability\Tracing\SpanContext $parent = null, array $attributes = []): Renesans\Observability\Tracing\Span`

## `Renesans\Observability\Tracing\TracerProvider`

**final class** · namespace `Renesans\Observability\Tracing`

**Methods**

- `public function __construct(?Renesans\Observability\Tracing\SamplerInterface $sampler = null, ?Renesans\Observability\Tracing\ClockInterface $clock = null, array $processors = [], ?callable $traceIdGenerator = null, ?callable $spanIdGenerator = null)`
- `public function addProcessor(Renesans\Observability\Tracing\SpanProcessorInterface $processor): Renesans\Observability\Tracing\TracerProvider`
- `public function clock(): Renesans\Observability\Tracing\ClockInterface`
- `public function forceFlush(): bool`
- `public function generateSpanId(): string`
- `public function generateTraceId(): string`
- `public function getSampler(): Renesans\Observability\Tracing\SamplerInterface`
- `public function getTracer(string $name = 'renesans', ?string $version = null): Renesans\Observability\Tracing\Tracer`
- `public function inSpan(string $name, callable $callback, Renesans\Observability\Tracing\SpanKind $kind = Renesans\Observability\Tracing\SpanKind::Internal, ?Renesans\Observability\Tracing\SpanContext $parent = null, array $attributes = []): mixed`
- `public function notifyEnd(Renesans\Observability\Tracing\Span $span): void`
- `public function processors(): array`
- `public function shouldSample(string $traceId, string $name): bool`
- `public function shutdown(): void`
- `public function startSpan(string $name, Renesans\Observability\Tracing\SpanKind $kind = Renesans\Observability\Tracing\SpanKind::Internal, ?Renesans\Observability\Tracing\SpanContext $parent = null, array $attributes = []): Renesans\Observability\Tracing\Span`

## `Renesans\Observability\Tracing\TracingMiddleware`

**final class** · namespace `Renesans\Observability\Tracing`

- Реализует: `Psr\Http\Server\MiddlewareInterface`

**Methods**

- `public function __construct(Renesans\Observability\Tracing\Tracer $tracer, ?Renesans\Observability\Tracing\TraceContextPropagator $propagator = null, bool $injectResponseHeader = true)`
- `public function process(Psr\Http\Message\ServerRequestInterface $request, Psr\Http\Server\RequestHandlerInterface $handler): Psr\Http\Message\ResponseInterface`

