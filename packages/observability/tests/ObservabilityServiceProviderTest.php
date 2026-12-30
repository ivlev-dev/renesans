<?php

declare(strict_types=1);

namespace Renesans\Observability\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Renesans\Application\Application;
use Renesans\Config\Config;
use Renesans\Config\Env;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\Observability\AccessLog\AccessLogFormat;
use Renesans\Observability\AccessLog\AccessLogMiddleware;
use Renesans\Observability\AccessLog\AccessLogOptions;
use Renesans\Observability\Exception\ObservabilityException;
use Renesans\Observability\Health\HealthCheckInterface;
use Renesans\Observability\Health\HealthCheckResult;
use Renesans\Observability\Health\HealthRegistry;
use Renesans\Observability\Health\LivenessHandler;
use Renesans\Observability\Health\ReadinessHandler;
use Renesans\Observability\Metrics\MetricsHandler;
use Renesans\Observability\Metrics\MetricsMiddleware;
use Renesans\Observability\Metrics\MetricsMiddlewareOptions;
use Renesans\Observability\Metrics\MetricsRegistry;
use Renesans\Observability\Metrics\PrometheusHandler;
use Renesans\Bindings\Observability\ObservabilityServiceProvider;
use Renesans\Observability\Otlp\OtlpExporter;
use Renesans\Observability\Otlp\OtlpExporterOptions;
use Renesans\Observability\Otlp\OtlpSpanExporter;
use Renesans\Observability\Tests\Support\FakeClock;
use Renesans\Observability\Tests\Support\FakeHttpClient;
use Renesans\Observability\Tests\Support\FakeLogger;
use Renesans\Observability\Tests\Support\RecordingSpanProcessor;
use Renesans\Observability\Tests\Support\RequestHandlerSpy;
use Renesans\Observability\Tracing\AlwaysOffSampler;
use Renesans\Observability\Tracing\SamplerInterface;
use Renesans\Observability\Tracing\Span;
use Renesans\Observability\Tracing\TraceIdRatioBasedSampler;
use Renesans\Observability\Tracing\Tracer;
use Renesans\Observability\Tracing\TracerProvider;
use Renesans\Observability\Tracing\TracingMiddleware;
use Throwable;

final class ObservabilityServiceProviderTest extends TestCase
{
    /**
     * @var list<string>
     */
    private array $paths = [];

    protected function tearDown(): void
    {
        foreach ($this->paths as $path) {
            if (is_dir($path)) {
                $entries = scandir($path);

                if ($entries !== false) {
                    foreach ($entries as $entry) {
                        if ($entry === '.' || $entry === '..') {
                            continue;
                        }

                        $child = $path . '/' . $entry;

                        if (is_dir($child)) {
                            @rmdir($child);
                        } else {
                            @unlink($child);
                        }
                    }
                }

                @rmdir($path);
            }
        }

        $this->paths = [];
    }

    private function tempDirectory(): string
    {
        $path = sys_get_temp_dir() . '/renesans-observability-provider-' . bin2hex(random_bytes(8));
        mkdir($path, 0777, true);
        $this->paths[] = $path;

        return $path;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function app(array $config = []): Application
    {
        $app = new Application($this->tempDirectory(), new Config($config), new Env());
        $app->register(new ObservabilityServiceProvider());
        $app->boot();

        return $app;
    }

    #[Test]
    public function registersDefaultsWithoutConfiguration(): void
    {
        $app = $this->app(['observability' => ['endpoints' => ['public' => true]]]);

        $health = $app->get(HealthRegistry::class);
        self::assertInstanceOf(HealthRegistry::class, $health);
        self::assertSame($health, $app->get(HealthRegistry::class));
        self::assertSame([], $health->checks());

        $liveness = $app->get(LivenessHandler::class);
        self::assertInstanceOf(LivenessHandler::class, $liveness);
        $readiness = $app->get(ReadinessHandler::class);
        self::assertInstanceOf(ReadinessHandler::class, $readiness);

        $response = $readiness->handle(new ServerRequest('GET', '/health/ready'));
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('{"status":"ok","checks":[]}', (string) $response->getBody());

        $metrics = $app->get(MetricsRegistry::class);
        self::assertInstanceOf(MetricsRegistry::class, $metrics);
        self::assertSame($metrics, $app->get(MetricsRegistry::class));
        self::assertInstanceOf(MetricsHandler::class, $app->get(MetricsHandler::class));
        self::assertInstanceOf(PrometheusHandler::class, $app->get(PrometheusHandler::class));
        self::assertInstanceOf(MetricsMiddleware::class, $app->get(MetricsMiddleware::class));
        self::assertInstanceOf(MetricsMiddlewareOptions::class, $app->get(MetricsMiddlewareOptions::class));

        $provider = $app->get(TracerProvider::class);
        self::assertInstanceOf(TracerProvider::class, $provider);
        self::assertSame([], $provider->processors());
        $tracer = $app->get(Tracer::class);
        self::assertInstanceOf(Tracer::class, $tracer);
        self::assertSame('renesans', $tracer->getName());
        self::assertNull($tracer->getVersion());
        self::assertInstanceOf(TracingMiddleware::class, $app->get(TracingMiddleware::class));
        self::assertInstanceOf(OtlpExporter::class, $app->get(OtlpExporter::class));
        self::assertInstanceOf(OtlpSpanExporter::class, $app->get(OtlpSpanExporter::class));
        $otlpOptions = $app->get(OtlpExporterOptions::class);
        self::assertInstanceOf(OtlpExporterOptions::class, $otlpOptions);
        self::assertSame('http://localhost:4318', $otlpOptions->endpoint);
        self::assertSame('renesans', $otlpOptions->serviceName);

        $accessLogOptions = $app->get(AccessLogOptions::class);
        self::assertInstanceOf(AccessLogOptions::class, $accessLogOptions);
        self::assertSame('info', $accessLogOptions->level);
        self::assertSame(AccessLogFormat::Json, $accessLogOptions->format);
        self::assertInstanceOf(AccessLogMiddleware::class, $app->get(AccessLogMiddleware::class));

        $app->shutdown();
    }

    #[Test]
    public function registersConfiguredHealthMetricsTracingAndAccessLog(): void
    {
        $clock = new FakeClock(100.0);
        $processor = new RecordingSpanProcessor();
        $logger = new FakeLogger();
        $serviceCheck = new class () implements HealthCheckInterface {
            public function name(): string
            {
                return 'service';
            }

            public function check(): HealthCheckResult
            {
                return HealthCheckResult::ok('service ok', ['version' => 1], 0.01);
            }
        };
        $inlineCheck = new class () implements HealthCheckInterface {
            public function name(): string
            {
                return 'inline';
            }

            public function check(): HealthCheckResult
            {
                return HealthCheckResult::degraded('inline degraded');
            }
        };

        $path = $this->tempDirectory();
        $app = new Application($path, new Config([
            'app' => ['name' => 'Shop'],
            'observability' => [
                'endpoints' => ['public' => true],
                'health' => [
                    'checks' => ['test.health', $inlineCheck],
                    'include_messages' => true,
                    'include_details' => true,
                ],
                'metrics' => [
                    'exclude_paths' => ['/custom'],
                    'unmatched_route' => 'none',
                    'normalize_path' => false,
                ],
                'tracing' => [
                    'service_name' => 'checkout',
                    'service_version' => '2.0.0',
                    'sampler' => 'ratio',
                    'sample_rate' => 1.0,
                    'clock' => $clock,
                    'processors' => [$processor],
                    'inject_response_header' => false,
                ],
                'access_log' => [
                    'level' => 'debug',
                    'format' => 'logfmt',
                    'exclude_paths' => ['/skip'],
                    'trusted_proxies' => ['127.0.0.1'],
                    'logger' => $logger,
                ],
            ],
        ]), new Env());
        $app->getContainer()->value('test.health', $serviceCheck);
        $app->register(new ObservabilityServiceProvider());
        $app->boot();

        $registry = $app->get(HealthRegistry::class);
        self::assertInstanceOf(HealthRegistry::class, $registry);
        self::assertSame([$serviceCheck, $inlineCheck], $registry->checks());
        $readiness = $app->get(ReadinessHandler::class);
        self::assertInstanceOf(ReadinessHandler::class, $readiness);
        $body = json_decode(
            (string) $readiness->handle(new ServerRequest('GET', '/health/ready'))->getBody(),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        self::assertSame('degraded', $body['status']);
        self::assertSame('service ok', $body['checks']['service']['message']);
        self::assertSame(['version' => 1], $body['checks']['service']['details']);
        self::assertSame('inline degraded', $body['checks']['inline']['message']);

        $metricsOptions = $app->get(MetricsMiddlewareOptions::class);
        self::assertInstanceOf(MetricsMiddlewareOptions::class, $metricsOptions);
        self::assertSame(['/custom'], $metricsOptions->excludePaths);
        self::assertSame('none', $metricsOptions->unmatchedRoute);
        self::assertNull($metricsOptions->normalizePath('/users/42'));

        $middleware = $app->get(MetricsMiddleware::class);
        self::assertInstanceOf(MetricsMiddleware::class, $middleware);
        $middleware->process(new ServerRequest('GET', '/users/42'), new RequestHandlerSpy(new Response(204)));
        $metrics = $app->get(MetricsRegistry::class);
        self::assertInstanceOf(MetricsRegistry::class, $metrics);
        self::assertStringContainsString(
            'http_requests_total{method="GET",route="none",status="204"} 1',
            $metrics->render(),
        );

        $provider = $app->get(TracerProvider::class);
        self::assertInstanceOf(TracerProvider::class, $provider);
        self::assertSame([$processor], $provider->processors());
        self::assertInstanceOf(TraceIdRatioBasedSampler::class, $provider->getSampler());
        self::assertSame(1.0, $provider->getSampler()->getRatio());
        self::assertSame($clock, $provider->clock());
        $tracer = $app->get(Tracer::class);
        self::assertInstanceOf(Tracer::class, $tracer);
        self::assertSame('checkout', $tracer->getName());
        self::assertSame('2.0.0', $tracer->getVersion());

        $tracing = $app->get(TracingMiddleware::class);
        self::assertInstanceOf(TracingMiddleware::class, $tracing);
        $handled = $tracing->process(new ServerRequest('GET', '/orders/1'), new RequestHandlerSpy(new Response(200)));
        self::assertSame(200, $handled->getStatusCode());
        self::assertFalse($handled->hasHeader('traceparent'));
        self::assertCount(1, $processor->spans);
        self::assertSame(100.0, $processor->spans[0]->getStartTime());

        $accessOptions = $app->get(AccessLogOptions::class);
        self::assertInstanceOf(AccessLogOptions::class, $accessOptions);
        self::assertSame('debug', $accessOptions->level);
        self::assertSame(AccessLogFormat::Logfmt, $accessOptions->format);
        self::assertSame(['/skip'], $accessOptions->excludePaths);
        self::assertSame(['127.0.0.1'], $accessOptions->trustedProxies);
        $accessLog = $app->get(AccessLogMiddleware::class);
        self::assertInstanceOf(AccessLogMiddleware::class, $accessLog);
        $accessLog->process(new ServerRequest('GET', '/orders', [], null, '1.1', ['REMOTE_ADDR' => '127.0.0.1']), new RequestHandlerSpy(new Response(200)));
        self::assertCount(1, $logger->records);
        self::assertSame('debug', $logger->records[0]['level']);

        $app->shutdown();
    }

    #[Test]
    public function otlpExporterIsConfiguredBatchingAndFlashedOnShutdown(): void
    {
        $client = new FakeHttpClient();
        $app = new Application($this->tempDirectory(), new Config([
            'observability' => [
                'tracing' => [
                    'service_name' => 'checkout',
                    'service_version' => '2.1.0',
                    'sampler' => 'always_on',
                    'otlp' => [
                        'endpoint' => 'http://collector:4318',
                        'allow_insecure_http' => true,
                        'headers' => ['Authorization' => 'Bearer token'],
                        'resource_attributes' => ['deployment.environment' => 'test'],
                        'scope_name' => 'payments',
                        'scope_version' => '1.2.0',
                        'batch_size' => 2,
                        'max_queue_size' => 10,
                        'client' => $client,
                    ],
                ],
            ],
        ]), new Env());
        $app->register(new ObservabilityServiceProvider());
        $app->boot();

        $provider = $app->get(TracerProvider::class);
        self::assertInstanceOf(TracerProvider::class, $provider);
        self::assertCount(1, $provider->processors());
        $processor = $provider->processors()[0];
        self::assertInstanceOf(OtlpSpanExporter::class, $processor);
        self::assertSame(2, $processor->getBatchSize());

        $options = $app->get(OtlpExporterOptions::class);
        self::assertInstanceOf(OtlpExporterOptions::class, $options);
        self::assertSame('http://collector:4318', $options->endpoint);
        self::assertSame('http://collector:4318/v1/traces', $options->tracesEndpoint());
        self::assertSame(['Authorization' => 'Bearer token'], $options->headers);
        self::assertSame('checkout', $options->serviceName);
        self::assertSame(['deployment.environment' => 'test'], $options->resourceAttributes);
        self::assertSame('payments', $options->scopeName);
        self::assertSame('1.2.0', $options->scopeVersion);

        $tracer = $app->get(Tracer::class);
        self::assertInstanceOf(Tracer::class, $tracer);
        $tracer->inSpan('job', static fn (Span $span): string => 'done');
        self::assertSame(1, $processor->getBufferedCount());
        self::assertCount(0, $client->requests);

        $app->shutdown();

        self::assertSame(0, $processor->getBufferedCount());
        self::assertCount(1, $client->requests);
        $request = $client->requests[0];
        self::assertSame('POST', $request->getMethod());
        self::assertSame('http://collector:4318/v1/traces', (string) $request->getUri());
        self::assertSame('Bearer token', $request->getHeaderLine('Authorization'));
        self::assertStringContainsString('"name":"payments"', (string) $request->getBody());
        self::assertStringContainsString('"value":{"stringValue":"checkout"}', (string) $request->getBody());
    }

    #[Test]
    public function respectsPreRegisteredServicesAndConfiguredInstances(): void
    {
        $logger = new FakeLogger();
        $customMetrics = new MetricsRegistry();
        $customHealth = new HealthRegistry();
        $customHealth->register(new class () implements HealthCheckInterface {
            public function name(): string
            {
                return 'custom';
            }

            public function check(): HealthCheckResult
            {
                return HealthCheckResult::ok();
            }
        });
        $processor = new RecordingSpanProcessor();
        $customProvider = new TracerProvider(new AlwaysOffSampler(), null, [$processor]);
        $sampler = new class () implements SamplerInterface {
            public function shouldSample(
                ?\Renesans\Observability\Tracing\SpanContext $parent,
                string $traceId,
                string $name,
            ): bool {
                return true;
            }
        };

        $app = new Application($this->tempDirectory(), new Config([
            'observability' => [
                'endpoints' => ['public' => true],
                'health' => ['checks' => ['missing.check']],
                'tracing' => [
                    'clock' => new FakeClock(),
                    'sampler' => $sampler,
                ],
            ],
        ]), new Env());
        $container = $app->getContainer();
        $container->value(LoggerInterface::class, $logger);
        $container->value(MetricsRegistry::class, $customMetrics);
        $container->value(HealthRegistry::class, $customHealth);
        $container->value(TracerProvider::class, $customProvider);
        $app->register(new ObservabilityServiceProvider());
        $app->boot();

        self::assertSame($customMetrics, $app->get(MetricsRegistry::class));
        self::assertSame($customHealth, $app->get(HealthRegistry::class));
        self::assertSame($customProvider, $app->get(TracerProvider::class));
        self::assertSame($customProvider, $app->get(Tracer::class)->getProvider());
        $readiness = $app->get(ReadinessHandler::class);
        self::assertInstanceOf(ReadinessHandler::class, $readiness);
        $body = json_decode(
            (string) $readiness->handle(new ServerRequest('GET', '/health/ready'))->getBody(),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        self::assertSame(['custom' => ['status' => 'ok']], $body['checks']);

        $middleware = $app->get(AccessLogMiddleware::class);
        self::assertInstanceOf(AccessLogMiddleware::class, $middleware);
        $middleware->process(new ServerRequest('GET', '/health'), new RequestHandlerSpy(new Response(200)));
        self::assertCount(0, $logger->records);
        $middleware->process(new ServerRequest('GET', '/items'), new RequestHandlerSpy(new Response(200)));
        self::assertCount(1, $logger->records);

        $app->shutdown();
    }

    #[Test]
    public function rejectsInvalidConfiguration(): void
    {
        $cases = [
            ['observability' => 'invalid'],
            ['observability' => ['health' => 'invalid']],
            ['observability' => ['health' => ['checks' => 'invalid']]],
            ['observability' => ['health' => ['checks' => [123]]]],
            ['observability' => ['health' => ['checks' => ['missing.check']]]],
            ['observability' => ['health' => ['include_messages' => 'yes']]],
            ['observability' => ['health' => ['include_details' => 1]]],
            ['observability' => ['metrics' => 'invalid']],
            ['observability' => ['metrics' => ['exclude_paths' => '/health']]],
            ['observability' => ['metrics' => ['exclude_paths' => [123]]]],
            ['observability' => ['metrics' => ['exclude_paths' => null]]],
            ['observability' => ['metrics' => ['unmatched_route' => '']]],
            ['observability' => ['metrics' => ['normalize_path' => 'yes']]],
            ['observability' => ['tracing' => 'invalid']],
            ['observability' => ['tracing' => ['sampler' => 'unknown']]],
            ['observability' => ['tracing' => ['sampler' => 'ratio', 'sample_rate' => 1.5]]],
            ['observability' => ['tracing' => ['sampler' => ['type' => 'ratio']]]],
            ['observability' => ['tracing' => ['sampler' => 123]]],
            ['observability' => ['tracing' => ['clock' => 123]]],
            ['observability' => ['tracing' => ['processors' => 'invalid']]],
            ['observability' => ['tracing' => ['processors' => [123]]]],
            ['observability' => ['tracing' => ['otlp' => 'invalid']]],
            ['observability' => ['tracing' => ['otlp' => ['enabled' => 'yes']]]],
            ['observability' => ['tracing' => ['otlp' => ['endpoint' => '']]]],
            ['observability' => ['tracing' => ['otlp' => ['headers' => 'invalid']]]],
            ['observability' => ['tracing' => ['otlp' => ['headers' => ['X-Test' => 1]]]]],
            ['observability' => ['tracing' => ['otlp' => ['timeout' => 'invalid']]]],
            ['observability' => ['tracing' => ['otlp' => ['resource_attributes' => 'invalid']]]],
            ['observability' => ['tracing' => ['otlp' => ['batch_size' => 0]]]],
            ['observability' => ['tracing' => ['otlp' => ['batch_size' => '2']]]],
            ['observability' => ['tracing' => ['otlp' => ['max_queue_size' => 1]]]],
            ['observability' => ['tracing' => ['otlp' => ['client' => 123]]]],
            ['observability' => ['tracing' => ['service_name' => '']]],
            ['observability' => ['tracing' => ['version' => 123]]],
            ['observability' => ['access_log' => 'invalid']],
            ['observability' => ['access_log' => ['level' => 'verbose']]],
            ['observability' => ['access_log' => ['format' => 'text']]],
            ['observability' => ['access_log' => ['format' => 123]]],
            ['observability' => ['access_log' => ['exclude_paths' => [123]]]],
            ['observability' => ['access_log' => ['trusted_proxies' => [123]]]],
            ['observability' => ['access_log' => ['logger' => 123]]],
            ['observability' => ['endpoints' => 'invalid']],
            ['observability' => ['endpoints' => ['public' => 'yes']]],
            ['observability' => ['endpoints' => ['public_paths' => '/health']]],
            ['observability' => ['endpoints' => ['bearer_token' => '']]],
            ['observability' => ['endpoints' => ['basic_username' => 'admin']]],
            ['observability' => ['endpoints' => ['ip_allowlist' => ['not-an-ip']]]],
            ['observability' => ['endpoints' => ['protected_paths' => ['metrics']]]],
        ];

        foreach ($cases as $config) {
            $app = new Application($this->tempDirectory(), new Config($config), new Env());
            $app->register(new ObservabilityServiceProvider());

            try {
                $app->boot();
                $app->get(HealthRegistry::class);
                $app->get(ReadinessHandler::class);
                $app->get(MetricsMiddleware::class);
                $app->get(TracerProvider::class);
                $app->get(Tracer::class);
                $app->get(TracingMiddleware::class);
                $app->get(OtlpExporter::class);
                $app->get(OtlpSpanExporter::class);
                $app->get(AccessLogOptions::class);
                $app->get(AccessLogMiddleware::class);
                self::fail('Expected ObservabilityException for config: ' . json_encode($config));
            } catch (ObservabilityException) {
                self::addToAssertionCount(1);
            } finally {
                if (!$app->isShutdown()) {
                    try {
                        $app->shutdown();
                    } catch (Throwable) {
                    }
                }
            }
        }
    }
}
