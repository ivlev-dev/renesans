<?php

declare(strict_types=1);

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\AbstractLogger;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\Observability\AccessLog\AccessLogFormat;
use Renesans\Observability\AccessLog\AccessLogMiddleware;
use Renesans\Observability\AccessLog\AccessLogOptions;
use Renesans\Observability\Health\HealthCheckInterface;
use Renesans\Observability\Health\HealthCheckResult;
use Renesans\Observability\Health\HealthRegistry;
use Renesans\Observability\Health\ReadinessHandler;
use Renesans\Observability\Metrics\MetricsMiddleware;
use Renesans\Observability\Metrics\MetricsMiddlewareOptions;
use Renesans\Observability\Metrics\MetricsRegistry;
use Renesans\Observability\Metrics\PathNormalizer;
use Renesans\Observability\Otlp\OtlpExporter;
use Renesans\Observability\Otlp\OtlpExporterOptions;
use Renesans\Observability\Tracing\AlwaysOnSampler;
use Renesans\Observability\Tracing\Span;
use Renesans\Observability\Tracing\SpanContext;
use Renesans\Observability\Tracing\SpanKind;
use Renesans\Observability\Tracing\SpanProcessorInterface;
use Renesans\Observability\Tracing\Tracer;
use Renesans\Observability\Tracing\TracerProvider;
use Renesans\Observability\Tracing\TracingMiddleware;

ini_set('display_errors', '0');
error_reporting(E_ALL);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 3) . '/vendor/autoload.php';

$quick = in_array('--quick', $argv, true);
$budget = $quick ? 0.12 : 0.4;
$warmup = 100;

$emit = static function (array $record): void {
    echo json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
};

$runBench = static function (string $name, string $package, string $notes, callable $operation) use ($budget, $warmup, $emit): void {
    try {
        for ($i = 0; $i < $warmup; $i++) {
            $operation();
        }

        $ops = 0;
        $elapsedNs = 0;
        $chunk = 32;

        while ($elapsedNs < (int) ($budget * 1_000_000_000)) {
            $start = hrtime(true);

            for ($i = 0; $i < $chunk; $i++) {
                $operation();
            }

            $elapsedNs += hrtime(true) - $start;
            $ops += $chunk;
            $chunk = min($chunk * 2, 8192);
        }

        $seconds = $elapsedNs / 1_000_000_000;
        $emit([
            'benchmark' => $name,
            'package' => $package,
            'ops' => $ops,
            'seconds' => $seconds,
            'ops_per_sec' => $seconds > 0.0 ? $ops / $seconds : 0.0,
            'rtt_avg_ms' => null,
            'rtt_p99_ms' => null,
            'memory_peak_bytes' => memory_get_peak_usage(true),
            'notes' => $notes,
        ]);
    } catch (Throwable $error) {
        $emit([
            'benchmark' => $name,
            'package' => $package,
            'skipped' => true,
            'reason' => $error::class . ': ' . $error->getMessage(),
            'notes' => $notes,
        ]);
    }
};

$noopLogger = new class extends AbstractLogger {
    public function log($level, string|\Stringable $message, array $context = []): void
    {
    }
};

$noopProcessor = new class implements SpanProcessorInterface {
    public function onEnd(Span $span): void
    {
    }

    public function forceFlush(): bool
    {
        return true;
    }

    public function shutdown(): void
    {
    }
};

$okHandler = new class implements RequestHandlerInterface {
    private ?Response $response = null;

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return $this->response ??= new Response(200, ['Content-Type' => 'application/json'], '{"ok":true}');
    }
};

$metricsRegistry = new MetricsRegistry();
$requestsCounter = $metricsRegistry->counter('http_requests_total', 'Total number of HTTP requests');
$queueGauge = $metricsRegistry->gauge('queue_size', 'Queue size');
$latencyHistogram = $metricsRegistry->histogram('request_duration_seconds', 'Request duration', [0.01, 0.05, 0.1, 0.5]);

$runBench('metrics_counter_inc_with_labels', 'observability', 'Counter::withLabels(3 labels) + inc', static function () use ($requestsCounter): void {
    $requestsCounter->withLabels(['method' => 'GET', 'route' => '/users/{id}', 'status' => '200'])->inc();
});

$runBench('metrics_gauge_set_inc', 'observability', 'Gauge::withLabels(2 labels) set + inc', static function () use ($queueGauge): void {
    $labeled = $queueGauge->withLabels(['queue' => 'default', 'worker' => 'a']);
    $labeled->set(10.0);
    $labeled->inc();
});

$runBench('metrics_histogram_observe_small_buckets', 'observability', 'Histogram::observe with 4 buckets and 2 labels', static function () use ($latencyHistogram): void {
    $latencyHistogram->withLabels(['method' => 'GET', 'route' => '/users/{id}'])->observe(0.042);
});

$renderRegistry = new MetricsRegistry();
$renderCounter = $renderRegistry->counter('http_requests_total', 'Total number of HTTP requests');

for ($i = 0; $i < 100; $i++) {
    $renderCounter->withLabels([
        'method' => $i % 2 === 0 ? 'GET' : 'POST',
        'route' => '/route/' . ($i % 25),
        'status' => $i % 5 === 0 ? '500' : '200',
    ])->inc((float) ($i + 1));
}

$renderHistogram = $renderRegistry->histogram('http_request_duration_seconds', 'HTTP request duration in seconds', [0.01, 0.05, 0.25, 1.0]);

for ($i = 0; $i < 20; $i++) {
    $renderHistogram->withLabels(['method' => 'GET', 'route' => '/route/' . $i])->observe(0.03 + $i / 1000);
}

$runBench('metrics_render_prometheus_100_series', 'observability', 'MetricsRegistry::render with 100 counter series + 20 histogram series', static function () use ($renderRegistry): void {
    $renderRegistry->render();
});

$metricsMiddleware = new MetricsMiddleware(
    new MetricsRegistry(),
    new MetricsMiddlewareOptions(normalizePath: PathNormalizer::normalize(...)),
);
$metricsRequest = (new ServerRequest('GET', '/users/42/orders'))->withAttribute('_route', '/users/{id}/orders');

$runBench('metrics_middleware_process', 'observability', 'MetricsMiddleware::process PSR-15 with route attribute', static function () use ($metricsMiddleware, $metricsRequest, $okHandler): void {
    $metricsMiddleware->process($metricsRequest, $okHandler);
});

$tracerProvider = new TracerProvider(new AlwaysOnSampler(), null, [$noopProcessor]);
$tracer = $tracerProvider->getTracer('benchmark', '1.0');

$runBench('tracer_span_start_attributes_events_end', 'observability', 'Tracer::startSpan + setAttributes + addEvent x2 + end', static function () use ($tracer): void {
    $span = $tracer->startSpan('operation', SpanKind::Internal, null, [
        'service.name' => 'api',
        'http.method' => 'GET',
    ]);
    $span->setAttribute('http.status_code', 200);
    $span->addEvent('cache.miss', ['key' => 'user']);
    $span->addEvent('db.query', ['table' => 'users']);
    $span->end();
});

$runBench('tracer_in_span', 'observability', 'Tracer::inSpan callback with attributes', static function () use ($tracer): void {
    $tracer->inSpan('work', static function (Span $span): void {
        $span->setAttribute('step', 'one');
    }, SpanKind::Server);
});

$tracingMiddleware = new TracingMiddleware($tracer);
$tracedRequest = (new ServerRequest('GET', 'http://example.test/users/42?x=1', [
    'traceparent' => '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
    'tracestate' => 'rojo=1',
]))->withAttribute('_route', '/users/{id}');

$runBench('tracing_middleware_process', 'observability', 'TracingMiddleware::process PSR-15 extract/start/inject/end', static function () use ($tracingMiddleware, $tracedRequest, $okHandler): void {
    $tracingMiddleware->process($tracedRequest, $okHandler);
});

$accessJsonMiddleware = new AccessLogMiddleware($noopLogger, new AccessLogOptions(
    trustedProxies: ['10.0.0.0/8'],
));
$accessLogfmtMiddleware = new AccessLogMiddleware($noopLogger, new AccessLogOptions(
    format: AccessLogFormat::Logfmt,
    trustedProxies: ['10.0.0.0/8'],
));
$accessRequest = (new ServerRequest('GET', '/items?secret=1', [
    'X-Forwarded-For' => '198.51.100.7, 10.2.3.4',
], null, '1.1', ['REMOTE_ADDR' => '10.1.2.3']))
    ->withAttribute('request_id', 'req-1')
    ->withAttribute(Span::class, new Span(
        'GET /items',
        SpanKind::Server,
        new SpanContext('4bf92f3577b34da6a3ce929d0e0e4736', '00f067aa0ba902b7', SpanContext::TRACE_FLAG_SAMPLED),
        null,
        10.0,
    ));

$runBench('access_log_middleware_json', 'observability', 'AccessLogMiddleware::process JSON with trace span + trusted proxy', static function () use ($accessJsonMiddleware, $accessRequest, $okHandler): void {
    $accessJsonMiddleware->process($accessRequest, $okHandler);
});

$runBench('access_log_middleware_logfmt', 'observability', 'AccessLogMiddleware::process logfmt with trace span + trusted proxy', static function () use ($accessLogfmtMiddleware, $accessRequest, $okHandler): void {
    $accessLogfmtMiddleware->process($accessRequest, $okHandler);
});

$otlpExporter = new OtlpExporter(null, new OtlpExporterOptions(
    endpoint: 'http://collector:4318',
    serviceName: 'api',
    resourceAttributes: ['deployment.environment' => 'prod', 'service.version' => '1.0.0'],
    scopeVersion: '0.1.0',
));
$otlpSpans = [];

for ($i = 0; $i < 100; $i++) {
    $context = new SpanContext(
        str_pad(dechex(0x4bf92f + $i), 32, '0', STR_PAD_LEFT),
        str_pad(dechex(0x00f067 + $i), 16, '0', STR_PAD_LEFT),
        SpanContext::TRACE_FLAG_SAMPLED,
    );
    $parent = new SpanContext(
        $context->traceId,
        '1111111111111111',
        SpanContext::TRACE_FLAG_SAMPLED,
    );
    $span = new Span('GET /users/{id}', SpanKind::Server, $context, $parent, 1700000000.5 + $i);
    $span->setAttributes([
        'http.method' => 'GET',
        'http.route' => '/users/{id}',
        'http.status_code' => 200,
        'user.id' => $i,
        'sampled' => true,
        'duration.ratio' => 0.25,
    ]);
    $span->addEvent('cache.miss', ['key' => 'user']);
    $span->end(1700000000.75 + $i);
    $otlpSpans[] = $span;
}

$runBench('otlp_build_payload_100_spans', 'observability', 'OtlpExporter::buildPayload with 100 spans, attributes and events', static function () use ($otlpExporter, $otlpSpans): void {
    $otlpExporter->buildPayload($otlpSpans);
});

$runBench('otlp_to_json_100_spans', 'observability', 'OtlpExporter::toJson with 100 spans, attributes and events', static function () use ($otlpExporter, $otlpSpans): void {
    $otlpExporter->toJson($otlpSpans);
});

$healthRegistry = new HealthRegistry();
$healthRegistry->register(new class implements HealthCheckInterface {
    public function name(): string
    {
        return 'database';
    }

    public function check(): HealthCheckResult
    {
        return HealthCheckResult::ok('connected', ['driver' => 'pgsql'], 0.004);
    }
});
$healthRegistry->register(new class implements HealthCheckInterface {
    public function name(): string
    {
        return 'cache';
    }

    public function check(): HealthCheckResult
    {
        return HealthCheckResult::ok();
    }
});
$healthRegistry->register(new class implements HealthCheckInterface {
    public function name(): string
    {
        return 'queue';
    }

    public function check(): HealthCheckResult
    {
        return HealthCheckResult::degraded('slow', ['lag' => 12], 0.02);
    }
});
$readinessHandler = new ReadinessHandler($healthRegistry);
$healthRequest = new ServerRequest('GET', '/health/ready');

$runBench('health_registry_run_all', 'observability', 'HealthRegistry::runAll with 3 checks + toArray', static function () use ($healthRegistry): void {
    $healthRegistry->runAll()->toArray();
});

$runBench('health_readiness_handler', 'observability', 'ReadinessHandler::handle runAll + JSON encode + Response', static function () use ($readinessHandler, $healthRequest): void {
    $readinessHandler->handle($healthRequest);
});
