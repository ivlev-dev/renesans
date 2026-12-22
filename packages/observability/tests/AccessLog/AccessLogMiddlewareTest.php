<?php

declare(strict_types=1);

namespace Renesans\Observability\Tests\AccessLog;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\Observability\AccessLog\AccessLogFormat;
use Renesans\Observability\AccessLog\AccessLogMiddleware;
use Renesans\Observability\AccessLog\AccessLogOptions;
use Renesans\Observability\Tests\Support\FakeLogger;
use Renesans\Observability\Tests\Support\RequestHandlerSpy;
use Renesans\Observability\Tracing\Span;
use Renesans\Observability\Tracing\SpanContext;
use Renesans\Observability\Tracing\SpanKind;
use RuntimeException;

final class AccessLogMiddlewareTest extends TestCase
{
    /**
     * @param array<string, mixed> $serverParams
     * @param array<string, mixed> $headers
     */
    private function request(
        string $method = 'GET',
        string $uri = '/items?secret=1',
        array $serverParams = ['REMOTE_ADDR' => '203.0.113.5'],
        array $headers = [],
    ): ServerRequest {
        return new ServerRequest($method, $uri, $headers, null, '1.1', $serverParams);
    }

    #[Test]
    public function logsStructuredJsonWithExpectedFields(): void
    {
        $logger = new FakeLogger();
        $middleware = new AccessLogMiddleware($logger);
        $handler = new RequestHandlerSpy(new Response(201, ['X-Test' => 'yes'], 'hello'));
        $request = $this->request('get', '/items?secret=1', ['REMOTE_ADDR' => '203.0.113.5'], [
            'X-Forwarded-For' => '198.51.100.1',
        ])->withAttribute('request_id', 'req-1');

        $response = $middleware->process($request, $handler);

        self::assertSame(201, $response->getStatusCode());
        self::assertSame('hello', (string) $response->getBody());
        self::assertSame('yes', $response->getHeaderLine('X-Test'));
        self::assertCount(1, $logger->records);

        $record = $logger->records[0];
        self::assertSame('info', $record['level']);
        $fields = json_decode($record['message'], true, 512, JSON_THROW_ON_ERROR);

        self::assertSame($fields, $record['context']);
        self::assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z$/',
            $fields['timestamp'],
        );
        self::assertSame('GET', $fields['method']);
        self::assertSame('/items', $fields['path']);
        self::assertSame(201, $fields['status']);
        self::assertIsNumeric($fields['duration_ms']);
        self::assertGreaterThanOrEqual(0, $fields['duration_ms']);
        self::assertSame(5, $fields['bytes']);
        self::assertSame('203.0.113.5', $fields['remote_addr']);
        self::assertSame('203.0.113.5', $fields['client_ip']);
        self::assertSame('req-1', $fields['request_id']);
        self::assertNull($fields['trace_id']);
        self::assertNull($fields['span_id']);
    }

    #[Test]
    public function resolvesClientIpThroughTrustedProxyCidr(): void
    {
        $logger = new FakeLogger();
        $options = new AccessLogOptions(trustedProxies: ['10.0.0.0/8']);
        $middleware = new AccessLogMiddleware($logger, $options);
        $request = $this->request('GET', '/items', ['REMOTE_ADDR' => '10.1.2.3'], [
            'X-Forwarded-For' => '198.51.100.7, 10.2.3.4',
        ]);

        $middleware->process($request, new RequestHandlerSpy(new Response(200)));

        $fields = json_decode($logger->records[0]['message'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('10.1.2.3', $fields['remote_addr']);
        self::assertSame('198.51.100.7', $fields['client_ip']);
    }

    #[Test]
    public function readsRequestIdAndTraceContextFromAttributes(): void
    {
        $logger = new FakeLogger();
        $middleware = new AccessLogMiddleware($logger);
        $context = new SpanContext(
            '4bf92f3577b34da6a3ce929d0e0e4736',
            '00f067aa0ba902b7',
            SpanContext::TRACE_FLAG_SAMPLED,
        );
        $span = new Span('GET /items', SpanKind::Server, $context, null, 10.0);
        $request = $this->request()
            ->withAttribute('request_id', 'req-42')
            ->withAttribute(Span::class, $span);

        $middleware->process($request, new RequestHandlerSpy(new Response(200)));

        $fields = json_decode($logger->records[0]['message'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('req-42', $fields['request_id']);
        self::assertSame('4bf92f3577b34da6a3ce929d0e0e4736', $fields['trace_id']);
        self::assertSame('00f067aa0ba902b7', $fields['span_id']);
    }

    #[Test]
    public function fallsBackToSpanContextAttributeAndTraceparentHeader(): void
    {
        $logger = new FakeLogger();
        $middleware = new AccessLogMiddleware($logger);
        $context = SpanContext::generate();
        $request = $this->request()->withAttribute(SpanContext::class, $context);

        $middleware->process($request, new RequestHandlerSpy(new Response(200)));
        $fields = json_decode($logger->records[0]['message'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($context->traceId, $fields['trace_id']);
        self::assertSame($context->spanId, $fields['span_id']);
        self::assertNull($fields['request_id']);

        $logger2 = new FakeLogger();
        $middleware2 = new AccessLogMiddleware($logger2);
        $headerRequest = $this->request(headers: [
            'traceparent' => '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
        ]);
        $middleware2->process($headerRequest, new RequestHandlerSpy(new Response(200)));
        $fields2 = json_decode($logger2->records[0]['message'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('4bf92f3577b34da6a3ce929d0e0e4736', $fields2['trace_id']);
        self::assertSame('00f067aa0ba902b7', $fields2['span_id']);
    }

    #[Test]
    public function supportsLogfmtFormatAndCustomLevel(): void
    {
        $logger = new FakeLogger();
        $options = new AccessLogOptions(
            level: 'WARNING',
            format: AccessLogFormat::Logfmt,
        );
        $middleware = new AccessLogMiddleware($logger, $options);
        $request = $this->request()->withAttribute('request_id', 'req 42');

        $middleware->process($request, new RequestHandlerSpy(new Response(200)));

        self::assertSame('warning', $options->level);
        self::assertSame('warning', $logger->records[0]['level']);
        $message = $logger->records[0]['message'];
        self::assertStringContainsString('method=GET', $message);
        self::assertStringContainsString('path=/items', $message);
        self::assertStringContainsString('status=200', $message);
        self::assertStringContainsString('request_id="req 42"', $message);
        self::assertStringContainsString('trace_id=null', $message);
    }

    #[Test]
    public function excludesHealthAndMetricsPaths(): void
    {
        $logger = new FakeLogger();
        $middleware = new AccessLogMiddleware($logger);

        foreach (['/health', '/health/live', '/health/ready', '/metrics'] as $path) {
            $handler = new RequestHandlerSpy(new Response(200));
            $middleware->process($this->request('GET', $path), $handler);
            self::assertSame(1, $handler->calls);
        }

        self::assertSame([], $logger->records);
    }

    #[Test]
    public function respectsCustomExclusionsIncludingRouteAttribute(): void
    {
        $logger = new FakeLogger();
        $middleware = new AccessLogMiddleware($logger, new AccessLogOptions(excludePaths: ['/internal']));

        $middleware->process($this->request('GET', '/internal'), new RequestHandlerSpy(new Response(200)));
        $middleware->process(
            $this->request('GET', '/something')->withAttribute('_route', '/internal'),
            new RequestHandlerSpy(new Response(200)),
        );
        self::assertSame([], $logger->records);

        $middleware->process($this->request('GET', '/health'), new RequestHandlerSpy(new Response(200)));
        self::assertCount(1, $logger->records);
    }

    #[Test]
    public function logs500AndRethrowsExceptions(): void
    {
        $logger = new FakeLogger();
        $middleware = new AccessLogMiddleware($logger);
        $exception = new RuntimeException('boom');
        $handler = new RequestHandlerSpy(null, $exception);

        try {
            $middleware->process($this->request('POST', '/orders'), $handler);
            self::fail('Exception must propagate');
        } catch (RuntimeException $caught) {
            self::assertSame($exception, $caught);
        }

        self::assertCount(1, $logger->records);
        $fields = json_decode($logger->records[0]['message'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('POST', $fields['method']);
        self::assertSame(500, $fields['status']);
        self::assertNull($fields['bytes']);
    }

    #[Test]
    public function loggerFailureDoesNotBreakResponse(): void
    {
        $logger = new FakeLogger();
        $logger->throw = true;
        $middleware = new AccessLogMiddleware($logger);

        $response = $middleware->process($this->request(), new RequestHandlerSpy(new Response(200, [], 'ok')));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('ok', (string) $response->getBody());
        self::assertTrue($logger->throw);
    }

    #[Test]
    public function optionsValidateLevelFormatAndProxies(): void
    {
        try {
            new AccessLogOptions(level: 'invalid-level');
            self::fail('Invalid level must fail');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        try {
            new AccessLogOptions(excludePaths: ['']);
            self::fail('Empty excluded path must fail');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        try {
            new AccessLogOptions(trustedProxies: ['']);
            self::fail('Empty trusted proxy must fail');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        $this->expectException(InvalidArgumentException::class);
        new AccessLogMiddleware(new FakeLogger(), new AccessLogOptions(trustedProxies: ['not-a-cidr']));
    }

    #[Test]
    public function escapesSpecialCharactersInJsonAndLogfmtFields(): void
    {
        $logger = new FakeLogger();
        $middleware = new AccessLogMiddleware($logger);
        $requestId = "req \"quoted\" \\ path\nline";
        $request = $this->request()->withAttribute('request_id', $requestId);

        $middleware->process($request, new RequestHandlerSpy(new Response(200)));

        $decoded = json_decode($logger->records[0]['message'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($decoded, $logger->records[0]['context']);
        self::assertSame($requestId, $decoded['request_id']);

        $logger2 = new FakeLogger();
        $logfmt = new AccessLogMiddleware($logger2, new AccessLogOptions(format: AccessLogFormat::Logfmt));
        $logfmt->process($request, new RequestHandlerSpy(new Response(200, [], 'ok')));

        self::assertStringContainsString(
            'request_id=' . json_encode($requestId, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            $logger2->records[0]['message'],
        );
    }
}
