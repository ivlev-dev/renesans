<?php

declare(strict_types=1);

namespace Renesans\Observability\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\Observability\Dev\Internal\ProfileRedactor;
use Renesans\Observability\Health\HealthCheckInterface;
use Renesans\Observability\Health\HealthCheckResult;
use Renesans\Observability\Health\HealthRegistry;
use Renesans\Observability\Health\LivenessHandler;
use Renesans\Observability\Health\ReadinessHandler;
use Renesans\Observability\Instrumentation\Internal\SqlNormalizer;
use Renesans\Observability\Metrics\Internal\MetricValidator;
use Renesans\Observability\Metrics\MetricsHandler;
use Renesans\Observability\Metrics\MetricsMiddleware;
use Renesans\Observability\Metrics\MetricsRegistry;
use Renesans\Observability\Otlp\OtlpExporterOptions;
use Renesans\Observability\Tests\Support\RequestHandlerSpy;

final class HardeningWaveTest extends TestCase
{
    #[Test]
    public function sqlNormalizerMasksDollarQuotedLiteralsCommentsAndLimitsOutput(): void
    {
        self::assertSame(
            'SELECT ?, ?, ? FROM users WHERE id = ?',
            SqlNormalizer::normalize("SELECT 'plain', \$\$secret value\$\$, \$tag\$tagged secret\$tag\$ FROM users -- comment\n WHERE id = 42"),
        );

        $long = 'SELECT ' . str_repeat('a', 10000);
        $normalized = SqlNormalizer::normalize($long);
        self::assertNotNull($normalized);
        self::assertLessThanOrEqual(256, strlen($normalized));
        self::assertStringEndsWith('...', $normalized);
        self::assertNull(SqlNormalizer::normalize('   '));
    }

    #[Test]
    public function metricEscapingReplacesControlCharacters(): void
    {
        self::assertStringNotContainsString("\r", MetricValidator::escapeLabelValue("line\r\nnext"));
        self::assertStringNotContainsString("\0", MetricValidator::escapeLabelValue("null\0byte"));
        self::assertStringNotContainsString("\r", MetricValidator::escapeHelp("help\rtext"));
        self::assertSame('line\\nnext', MetricValidator::escapeLabelValue("line\nnext"));
    }

    #[Test]
    public function metricsMiddlewareMapsArbitraryMethodsToBoundedOther(): void
    {
        $registry = new MetricsRegistry();
        $middleware = new MetricsMiddleware($registry);

        foreach (['BREW', 'PURGE', 'WEIRD-' . str_repeat('x', 100)] as $method) {
            $middleware->process(
                (new ServerRequest($method, '/items'))->withAttribute('_route', '/items'),
                new RequestHandlerSpy(new Response(200)),
            );
        }

        $rendered = $registry->render();
        self::assertStringContainsString('http_requests_total{method="OTHER",route="/items",status="200"} 3', $rendered);
        self::assertStringNotContainsString('BREW', $rendered);
    }

    #[Test]
    public function otlpOptionsRequireHttpsForRemoteHostsAndRedactDebugHeaders(): void
    {
        $loopback = new OtlpExporterOptions(endpoint: 'http://localhost:4318', headers: ['Authorization' => 'Bearer secret']);
        self::assertSame('http://localhost:4318', $loopback->endpoint);
        $debug = $loopback->__debugInfo();
        self::assertSame(['Authorization' => '[redacted]'], $debug['headers']);

        $optIn = new OtlpExporterOptions(endpoint: 'http://collector:4318', allowInsecureHttp: true);
        self::assertSame('http://collector:4318', $optIn->endpoint);

        foreach ([
            static fn () => new OtlpExporterOptions(endpoint: 'http://collector:4318'),
            static fn () => new OtlpExporterOptions(endpoint: 'ftp://collector:4318'),
            static fn () => new OtlpExporterOptions(endpoint: 'http://user:pass@collector:4318', allowInsecureHttp: true),
            static fn () => new OtlpExporterOptions(headers: ['bad header' => 'x']),
        ] as $case) {
            try {
                $case();
                self::fail('Invalid OTLP options must fail');
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function healthChecksTimeoutAndHandlersRejectUnsafeMethods(): void
    {
        $registry = new HealthRegistry(0.05);
        $registry->register(new class () implements HealthCheckInterface {
            public function name(): string
            {
                return 'slow';
            }

            public function check(): HealthCheckResult
            {
                usleep(100_000);

                return HealthCheckResult::ok('late');
            }
        });

        $report = $registry->runAll();
        self::assertTrue($report->isFail());
        self::assertSame('Health check timed out', $report->checks['slow']->message);

        $post = new ServerRequest('POST', '/health/ready');
        self::assertSame(405, (new ReadinessHandler($registry))->handle($post)->getStatusCode());
        self::assertSame(405, (new LivenessHandler())->handle($post)->getStatusCode());
        self::assertSame(405, (new MetricsHandler(new MetricsRegistry()))->handle($post)->getStatusCode());
    }

    #[Test]
    public function profileRedactorMasksSecretsInStringsUrlsAndPaths(): void
    {
        $masked = ProfileRedactor::maskContext([
            'message' => 'Authorization: Bearer abc.def token=secret',
            'url' => 'https://user:pass@example.test/path?access_token=abc&email=user@example.test',
            'reason' => '/reset/abcdef123456',
            'nested' => ['value' => 'x'],
        ]);

        self::assertStringNotContainsString('abc.def', (string) $masked['message']);
        self::assertStringNotContainsString('secret', (string) $masked['message']);
        self::assertSame('https://[REDACTED]@example.test/path', $masked['url']);
        self::assertSame('/reset/[REDACTED]', $masked['reason']);
    }
}
