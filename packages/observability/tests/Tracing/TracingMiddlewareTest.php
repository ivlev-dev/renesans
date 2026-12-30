<?php

declare(strict_types=1);

namespace Renesans\Observability\Tests\Tracing;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Http\Message\Response;
use Renesans\Http\Message\ServerRequest;
use Renesans\Observability\Tests\Support\FakeClock;
use Renesans\Observability\Tests\Support\RecordingSpanProcessor;
use Renesans\Observability\Tests\Support\RequestHandlerSpy;
use Renesans\Observability\Tracing\AlwaysOffSampler;
use Renesans\Observability\Tracing\AlwaysOnSampler;
use Renesans\Observability\Tracing\Span;
use Renesans\Observability\Tracing\SpanContext;
use Renesans\Observability\Tracing\SpanKind;
use Renesans\Observability\Tracing\SpanStatus;
use Renesans\Observability\Tracing\TracerProvider;
use Renesans\Observability\Tracing\TracingMiddleware;
use RuntimeException;

final class TracingMiddlewareTest extends TestCase
{
    private const TRACE_ID = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const SPAN_ID = '2222222222222222';

    private function provider(
        RecordingSpanProcessor $processor,
        ?\Renesans\Observability\Tracing\SamplerInterface $sampler = null,
        ?FakeClock $clock = null,
    ): TracerProvider {
        return new TracerProvider(
            $sampler ?? new AlwaysOnSampler(),
            $clock ?? new FakeClock(100.0),
            [$processor],
            static fn (): string => self::TRACE_ID,
            static fn (): string => self::SPAN_ID,
        );
    }

    #[Test]
    public function extractsIncomingContextCreatesServerSpanAndInjectsResponseHeader(): void
    {
        $clock = new FakeClock(100.0);
        $processor = new RecordingSpanProcessor();
        $middleware = new TracingMiddleware($this->provider($processor, null, $clock)->getTracer());
        $handler = new RequestHandlerSpy(new Response(200, ['X-Existing' => 'yes'], 'ok'));
        $incomingTraceId = '4bf92f3577b34da6a3ce929d0e0e4736';
        $incomingSpanId = '00f067aa0ba902b7';
        $request = (new ServerRequest('get', 'http://example.test/users/42?x=1', [
            'traceparent' => '00-' . $incomingTraceId . '-' . $incomingSpanId . '-01',
            'tracestate' => 'rojo=1',
        ]))->withAttribute('_route', '/users/{id}');

        $response = $middleware->process($request, $handler);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('ok', (string) $response->getBody());
        self::assertSame('yes', $response->getHeaderLine('X-Existing'));
        self::assertSame('00-' . $incomingTraceId . '-' . self::SPAN_ID . '-01', $response->getHeaderLine('traceparent'));
        self::assertSame('rojo=1', $response->getHeaderLine('tracestate'));

        $passedRequest = $handler->lastRequest;
        self::assertNotNull($passedRequest);
        $span = $passedRequest->getAttribute(Span::class);
        self::assertInstanceOf(Span::class, $span);
        $contextAttribute = $passedRequest->getAttribute(SpanContext::class);
        self::assertSame($span->getContext(), $contextAttribute);
        self::assertSame('GET /users/{id}', $span->getName());
        self::assertSame(SpanKind::Server, $span->getKind());
        self::assertSame($incomingTraceId, $span->getContext()->traceId);
        $parent = $span->getParentContext();
        self::assertNotNull($parent);
        self::assertSame($incomingSpanId, $parent->spanId);
        self::assertSame('GET', $span->getAttribute('http.method'));
        self::assertSame('http://example.test/users/42', $span->getAttribute('http.url'));
        self::assertSame('/users/{id}', $span->getAttribute('http.route'));
        self::assertSame(200, $span->getAttribute('http.status_code'));
        self::assertSame(SpanStatus::Unset, $span->getStatus());
        self::assertTrue($span->isEnded());

        self::assertCount(1, $processor->spans);
        self::assertSame($span, $processor->spans[0]);
    }

    #[Test]
    public function createsNewTraceWhenIncomingHeaderIsMissingOrInvalid(): void
    {
        $processor = new RecordingSpanProcessor();
        $middleware = new TracingMiddleware($this->provider($processor)->getTracer());

        foreach ([new ServerRequest('POST', '/orders'), new ServerRequest('POST', '/orders', ['traceparent' => 'invalid'])] as $request) {
            $handler = new RequestHandlerSpy(new Response(201));
            $response = $middleware->process($request, $handler);

            self::assertSame('00-' . self::TRACE_ID . '-' . self::SPAN_ID . '-01', $response->getHeaderLine('traceparent'));
            $span = $handler->lastRequest?->getAttribute(Span::class);
            self::assertInstanceOf(Span::class, $span);
            self::assertNull($span->getParentContext());
            self::assertSame('POST /orders', $span->getName());
            self::assertSame('/orders', $span->getAttribute('http.route'));
            self::assertSame(201, $span->getAttribute('http.status_code'));
        }
    }

    #[Test]
    public function marksServerErrorStatusAndStillReturnsResponse(): void
    {
        $processor = new RecordingSpanProcessor();
        $middleware = new TracingMiddleware($this->provider($processor)->getTracer());
        $handler = new RequestHandlerSpy(new Response(503, [], 'unavailable'));

        $response = $middleware->process(new ServerRequest('GET', '/down'), $handler);

        self::assertSame(503, $response->getStatusCode());
        $span = $processor->spans[0];
        self::assertSame(SpanStatus::Error, $span->getStatus());
        self::assertSame('HTTP 503', $span->getStatusDescription());
        self::assertSame(503, $span->getAttribute('http.status_code'));
        self::assertTrue($span->isEnded());
        self::assertNotSame('', $response->getHeaderLine('traceparent'));
    }

    #[Test]
    public function recordsExceptionEndsSpanAndRethrows(): void
    {
        $processor = new RecordingSpanProcessor();
        $middleware = new TracingMiddleware($this->provider($processor)->getTracer());
        $exception = new RuntimeException('boom');
        $handler = new RequestHandlerSpy(null, $exception);

        try {
            $middleware->process(new ServerRequest('GET', '/fail'), $handler);
            self::fail('Exception must propagate');
        } catch (RuntimeException $caught) {
            self::assertSame($exception, $caught);
        }

        self::assertCount(1, $processor->spans);
        $span = $processor->spans[0];
        self::assertTrue($span->isEnded());
        self::assertSame(SpanStatus::Error, $span->getStatus());
        self::assertSame('boom', $span->getStatusDescription());
        self::assertCount(1, $span->getEvents());
        self::assertSame('exception', $span->getEvents()[0]->name);
        self::assertSame(RuntimeException::class, $span->getEvents()[0]->attributes['exception.type']);
    }

    #[Test]
    public function doesNotInjectHeaderWhenSpanIsNotSampled(): void
    {
        $processor = new RecordingSpanProcessor();
        $middleware = new TracingMiddleware($this->provider($processor, new AlwaysOffSampler())->getTracer());
        $handler = new RequestHandlerSpy(new Response(200, ['X-Keep' => '1']));

        $response = $middleware->process(new ServerRequest('GET', '/items'), $handler);

        self::assertFalse($response->hasHeader('traceparent'));
        self::assertSame('1', $response->getHeaderLine('X-Keep'));
        $request = $handler->lastRequest;
        self::assertNotNull($request);
        $span = $request->getAttribute(Span::class);
        self::assertInstanceOf(Span::class, $span);
        self::assertFalse($span->isSampled());
        self::assertTrue($span->isEnded());
        self::assertCount(0, $processor->spans);
    }

    #[Test]
    public function respectsUnsampledIncomingParent(): void
    {
        $processor = new RecordingSpanProcessor();
        $middleware = new TracingMiddleware($this->provider($processor)->getTracer());
        $request = new ServerRequest('GET', '/items', [
            'traceparent' => '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-00',
        ]);
        $handler = new RequestHandlerSpy(new Response(200));

        $response = $middleware->process($request, $handler);

        self::assertFalse($response->hasHeader('traceparent'));
        $span = $handler->lastRequest?->getAttribute(Span::class);
        self::assertInstanceOf(Span::class, $span);
        self::assertFalse($span->isSampled());
        self::assertCount(0, $processor->spans);
    }

    #[Test]
    public function canDisableResponseHeaderInjection(): void
    {
        $processor = new RecordingSpanProcessor();
        $middleware = new TracingMiddleware($this->provider($processor)->getTracer(), null, false);
        $handler = new RequestHandlerSpy(new Response(200));

        $response = $middleware->process(new ServerRequest('GET', '/items'), $handler);

        self::assertFalse($response->hasHeader('traceparent'));
        self::assertCount(1, $processor->spans);
    }

    #[Test]
    public function ignoresInvalidTraceStateButKeepsTraceparent(): void
    {
        $processor = new RecordingSpanProcessor();
        $middleware = new TracingMiddleware($this->provider($processor)->getTracer());
        $request = new ServerRequest('GET', '/items', [
            'traceparent' => '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
            'tracestate' => 'invalid state',
        ]);
        $handler = new RequestHandlerSpy(new Response(200));

        $response = $middleware->process($request, $handler);

        self::assertTrue($response->hasHeader('traceparent'));
        self::assertFalse($response->hasHeader('tracestate'));
        $span = $processor->spans[0];
        self::assertSame('4bf92f3577b34da6a3ce929d0e0e4736', $span->getContext()->traceId);
        self::assertNull($span->getContext()->traceState);
    }

    #[Test]
    public function stripsQueryUserInfoAndFragmentFromHttpUrlAttribute(): void
    {
        $processor = new RecordingSpanProcessor();
        $middleware = new TracingMiddleware($this->provider($processor)->getTracer());
        $handler = new RequestHandlerSpy(new Response(200));
        $request = new ServerRequest('GET', 'https://user:pass@example.test/reset/secret?access_token=abc#frag');

        $middleware->process($request, $handler);

        $span = $processor->spans[0];
        $url = $span->getAttribute('http.url');
        self::assertSame('https://example.test/reset/secret', $url);
        self::assertStringNotContainsString('access_token', (string) $url);
        self::assertStringNotContainsString('password', (string) $url);
        self::assertStringNotContainsString('user', (string) $url);
    }
}
