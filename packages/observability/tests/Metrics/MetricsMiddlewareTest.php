<?php

declare(strict_types=1);

namespace Renesans\Observability\Tests\Metrics;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\Observability\Metrics\MetricsHandler;
use Renesans\Observability\Metrics\MetricsMiddleware;
use Renesans\Observability\Metrics\MetricsMiddlewareOptions;
use Renesans\Observability\Metrics\MetricsRegistry;
use Renesans\Observability\Metrics\PathNormalizer;
use Renesans\Observability\Metrics\PrometheusHandler;
use Renesans\Observability\Tests\Support\RequestHandlerSpy;
use RuntimeException;

final class MetricsMiddlewareTest extends TestCase
{
    #[Test]
    public function recordsRequestUsingRouteAttributeAndPreservesResponse(): void
    {
        $registry = new MetricsRegistry();
        $middleware = new MetricsMiddleware($registry);
        $handler = new RequestHandlerSpy(new Response(201, ['X-Existing' => 'yes'], 'created'));
        $request = (new ServerRequest('get', '/users/42'))->withAttribute('_route', '/users/{id}');

        $response = $middleware->process($request, $handler);

        self::assertSame(201, $response->getStatusCode());
        self::assertSame('created', (string) $response->getBody());
        self::assertSame('yes', $response->getHeaderLine('X-Existing'));

        $rendered = $registry->render();
        self::assertStringContainsString('# HELP http_requests_total Total number of HTTP requests', $rendered);
        self::assertStringContainsString('# TYPE http_requests_total counter', $rendered);
        self::assertStringContainsString(
            'http_requests_total{method="GET",route="/users/{id}",status="201"} 1',
            $rendered,
        );
        self::assertStringContainsString('# TYPE http_request_duration_seconds histogram', $rendered);
        self::assertStringContainsString(
            'http_request_duration_seconds_count{method="GET",route="/users/{id}"} 1',
            $rendered,
        );
        self::assertStringContainsString(
            'http_request_duration_seconds_bucket{method="GET",route="/users/{id}",le="+Inf"} 1',
            $rendered,
        );
    }

    #[Test]
    public function fallsBackToUnmatchedWhenNoRouteAndNoNormalizer(): void
    {
        $registry = new MetricsRegistry();
        $middleware = new MetricsMiddleware($registry);
        $handler = new RequestHandlerSpy(new Response(404));
        $request = new ServerRequest('GET', '/users/42');

        $middleware->process($request, $handler);

        $rendered = $registry->render();
        self::assertStringContainsString(
            'http_requests_total{method="GET",route="unmatched",status="404"} 1',
            $rendered,
        );
    }

    #[Test]
    public function normalizesPathWithCustomCallable(): void
    {
        $registry = new MetricsRegistry();
        $options = new MetricsMiddlewareOptions(
            excludePaths: [],
            normalizePath: static fn (string $path): string => PathNormalizer::normalize($path),
        );
        $middleware = new MetricsMiddleware($registry, $options);
        $handler = new RequestHandlerSpy(new Response(200));
        $request = new ServerRequest('GET', '/users/42/orders/550e8400-e29b-41d4-a716-446655440000');

        $middleware->process($request, $handler);

        $rendered = $registry->render();
        self::assertStringContainsString(
            'http_requests_total{method="GET",route="/users/{id}/orders/{id}",status="200"} 1',
            $rendered,
        );
    }

    #[Test]
    public function normalizesNumericUuidHexAndLongTokens(): void
    {
        self::assertSame('/', PathNormalizer::normalize('/'));
        self::assertSame('/users/{id}/orders/{id}', PathNormalizer::normalize('/users/42/orders/550e8400-e29b-41d4-a716-446655440000'));
        self::assertSame('/or/{id}', PathNormalizer::normalize('/or/deadbeef'));
        self::assertSame('/token/{id}', PathNormalizer::normalize('/token/0123456789abcdef0123456789abcdef'));
        self::assertSame('/users/{id}/profile', PathNormalizer::normalize('/users/42/profile'));
    }

    #[Test]
    public function emptyNormalizerResultUsesUnmatchedLabel(): void
    {
        $registry = new MetricsRegistry();
        $options = new MetricsMiddlewareOptions(
            excludePaths: [],
            unmatchedRoute: 'none',
            normalizePath: static fn (string $path): string => '',
        );
        $middleware = new MetricsMiddleware($registry, $options);
        $middleware->process(new ServerRequest('GET', '/x'), new RequestHandlerSpy(new Response(200)));

        self::assertStringContainsString('route="none"', $registry->render());
    }

    #[Test]
    public function records500AndRethrowsException(): void
    {
        $registry = new MetricsRegistry();
        $middleware = new MetricsMiddleware($registry);
        $handler = new RequestHandlerSpy(null, new RuntimeException('boom'));

        try {
            $middleware->process(new ServerRequest('POST', '/orders'), $handler);
            self::fail('Exception must be rethrown');
        } catch (RuntimeException $exception) {
            self::assertSame('boom', $exception->getMessage());
        }

        $rendered = $registry->render();
        self::assertStringContainsString(
            'http_requests_total{method="POST",route="unmatched",status="500"} 1',
            $rendered,
        );
        self::assertStringContainsString(
            'http_request_duration_seconds_count{method="POST",route="unmatched"} 1',
            $rendered,
        );
    }

    #[Test]
    public function excludesHealthAndMetricsPathsByDefault(): void
    {
        $registry = new MetricsRegistry();
        $middleware = new MetricsMiddleware($registry);

        foreach (['/health', '/health/live', '/health/ready', '/metrics'] as $path) {
            $handler = new RequestHandlerSpy(new Response(200));
            $middleware->process(new ServerRequest('GET', $path), $handler);
            self::assertSame(1, $handler->calls);
        }

        $rendered = $registry->render();
        self::assertStringNotContainsString('http_requests_total{', $rendered);
        self::assertStringNotContainsString('http_request_duration_seconds_count{', $rendered);
        self::assertSame(0.0, $registry->counter('http_requests_total')->value());
    }

    #[Test]
    public function respectsCustomExcludePathsAndRouteAttribute(): void
    {
        $registry = new MetricsRegistry();
        $options = new MetricsMiddlewareOptions(excludePaths: ['/internal/ping']);
        $middleware = new MetricsMiddleware($registry, $options);

        $handler = new RequestHandlerSpy(new Response(200));
        $middleware->process(new ServerRequest('GET', '/internal/ping'), $handler);
        self::assertStringNotContainsString('http_requests_total{', $registry->render());
        self::assertSame(0.0, $registry->counter('http_requests_total')->value());

        $handler = new RequestHandlerSpy(new Response(200));
        $middleware->process(new ServerRequest('GET', '/health'), $handler);
        self::assertStringContainsString(
            'http_requests_total{method="GET",route="unmatched",status="200"} 1',
            $registry->render(),
        );
    }

    #[Test]
    public function accumulatesMultipleMethodsAndStatuses(): void
    {
        $registry = new MetricsRegistry();
        $middleware = new MetricsMiddleware($registry);

        $middleware->process(
            (new ServerRequest('GET', '/a'))->withAttribute('_route', '/a'),
            new RequestHandlerSpy(new Response(200)),
        );
        $middleware->process(
            (new ServerRequest('GET', '/a'))->withAttribute('_route', '/a'),
            new RequestHandlerSpy(new Response(200)),
        );
        $middleware->process(
            (new ServerRequest('DELETE', '/a'))->withAttribute('_route', '/a'),
            new RequestHandlerSpy(new Response(204)),
        );

        $rendered = $registry->render();
        self::assertStringContainsString('http_requests_total{method="GET",route="/a",status="200"} 2', $rendered);
        self::assertStringContainsString('http_requests_total{method="DELETE",route="/a",status="204"} 1', $rendered);
        self::assertStringContainsString('http_request_duration_seconds_count{method="GET",route="/a"} 2', $rendered);
        self::assertStringContainsString('http_request_duration_seconds_count{method="DELETE",route="/a"} 1', $rendered);
    }

    #[Test]
    public function metricsHandlerReturnsPrometheusText(): void
    {
        $registry = new MetricsRegistry();
        $registry->counter('custom_total', 'Custom')->inc();
        $handler = new MetricsHandler($registry);

        $response = $handler->handle(new ServerRequest('GET', '/metrics'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('text/plain; version=0.0.4; charset=utf-8', $response->getHeaderLine('Content-Type'));
        self::assertStringContainsString("custom_total 1\n", (string) $response->getBody());

        $prometheus = new PrometheusHandler($registry);
        $response = $prometheus(new ServerRequest('GET', '/metrics'));
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('text/plain; version=0.0.4; charset=utf-8', $response->getHeaderLine('Content-Type'));
        self::assertStringContainsString('custom_total 1', (string) $response->getBody());
    }

    #[Test]
    public function optionsValidateInputs(): void
    {
        try {
            new MetricsMiddlewareOptions(unmatchedRoute: '');
            self::fail('Empty unmatched route must fail');
        } catch (\InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        try {
            new MetricsMiddlewareOptions(excludePaths: ['']);
            self::fail('Empty excluded path must fail');
        } catch (\InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        foreach ([
            static fn (): MetricsMiddlewareOptions => new MetricsMiddlewareOptions(overflowRoute: ''),
            static fn (): MetricsMiddlewareOptions => new MetricsMiddlewareOptions(maxRouteCardinality: 0),
            static fn (): MetricsMiddlewareOptions => new MetricsMiddlewareOptions(maxRouteLength: 0),
        ] as $factory) {
            try {
                $factory();
                self::fail('Invalid metrics middleware options must fail');
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }

        $options = new MetricsMiddlewareOptions(normalizePath: static fn (string $path): int => 123);

        $this->expectException(\InvalidArgumentException::class);
        $options->normalizePath('/x');
    }

    #[Test]
    public function boundsRouteCardinalityWithOverflowLabel(): void
    {
        $registry = new MetricsRegistry();
        $options = new MetricsMiddlewareOptions(
            excludePaths: [],
            normalizePath: static fn (string $path): string => $path,
            maxRouteCardinality: 3,
        );
        $middleware = new MetricsMiddleware($registry, $options);

        foreach (['/a', '/b', '/c', '/d', '/e', '/a'] as $path) {
            $middleware->process(new ServerRequest('GET', $path), new RequestHandlerSpy(new Response(200)));
        }

        $rendered = $registry->render();
        self::assertStringContainsString('http_requests_total{method="GET",route="/a",status="200"} 2', $rendered);
        self::assertStringContainsString('http_requests_total{method="GET",route="/b",status="200"} 1', $rendered);
        self::assertStringContainsString('http_requests_total{method="GET",route="*",status="200"} 3', $rendered);
        self::assertStringNotContainsString('route="/c"', $rendered);
        self::assertStringNotContainsString('route="/d"', $rendered);
        self::assertStringNotContainsString('route="/e"', $rendered);
        self::assertSame(3, substr_count($rendered, 'http_requests_total{'));
        self::assertSame(3, substr_count($rendered, 'http_request_duration_seconds_count{'));
        self::assertStringContainsString('http_request_duration_seconds_count{method="GET",route="*"} 3', $rendered);
    }

    #[Test]
    public function truncatesLongRouteLabels(): void
    {
        $registry = new MetricsRegistry();
        $options = new MetricsMiddlewareOptions(
            excludePaths: [],
            normalizePath: static fn (string $path): string => $path,
            maxRouteLength: 12,
        );
        $middleware = new MetricsMiddleware($registry, $options);
        $long = '/'.str_repeat('a', 100);

        $middleware->process(new ServerRequest('GET', $long), new RequestHandlerSpy(new Response(200)));

        $rendered = $registry->render();
        self::assertStringContainsString(
            'http_requests_total{method="GET",route="/aaaaaaaaaaa",status="200"} 1',
            $rendered,
        );
        self::assertStringNotContainsString($long, $rendered);
    }

    #[Test]
    public function truncatesMultibyteRouteLabelsToValidUtf8(): void
    {
        $registry = new MetricsRegistry();
        $options = new MetricsMiddlewareOptions(
            excludePaths: [],
            normalizePath: static fn (string $path): string => $path,
            maxRouteLength: 5,
        );
        $middleware = new MetricsMiddleware($registry, $options);
        $request = (new ServerRequest('GET', '/x'))->withAttribute('_route', '/привет');

        $middleware->process($request, new RequestHandlerSpy(new Response(200)));

        $rendered = $registry->render();
        self::assertStringContainsString('route="/пр"', $rendered);
        self::assertSame(1, preg_match('//u', $rendered));
    }

    #[Test]
    public function normalizerHandlesEmptySegmentsAndShortTokens(): void
    {
        self::assertSame('/users/abc/', PathNormalizer::normalize('/users/abc/'));
        self::assertSame('//{id}/{id}', PathNormalizer::normalize('//42/deadbeef'));
        self::assertSame('/v1.2/build', PathNormalizer::normalize('/v1.2/build'));
        self::assertSame('/x/{id}', PathNormalizer::normalize('/x/1234567'));
        self::assertSame('/x/abc123', PathNormalizer::normalize('/x/abc123'));
    }

    #[Test]
    public function cachedLabelHandlesContinueRecordingAfterRegistryReset(): void
    {
        $registry = new MetricsRegistry();
        $middleware = new MetricsMiddleware($registry);
        $request = (new ServerRequest('GET', '/users/42'))->withAttribute('_route', '/users/{id}');

        $middleware->process($request, new RequestHandlerSpy(new Response(200)));
        $registry->reset();
        $middleware->process($request, new RequestHandlerSpy(new Response(200)));

        $rendered = $registry->render();
        self::assertStringContainsString('http_requests_total{method="GET",route="/users/{id}",status="200"} 1', $rendered);
        self::assertStringContainsString('http_request_duration_seconds_count{method="GET",route="/users/{id}"} 1', $rendered);
    }
}
