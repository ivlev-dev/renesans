<?php

declare(strict_types=1);

namespace Renesans\Observability\Tests\Instrumentation;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Http\Message\Request;
use Renesans\Http\Message\Response;
use Renesans\Observability\Instrumentation\InstrumentedHttpClient;
use Renesans\Observability\Metrics\MetricsRegistry;
use Renesans\Observability\Tests\Support\FakeHttpClient;
use Renesans\Observability\Tests\Support\RecordingSpanProcessor;
use Renesans\Observability\Tracing\AlwaysOnSampler;
use Renesans\Observability\Tracing\SpanContext;
use Renesans\Observability\Tracing\SpanKind;
use Renesans\Observability\Tracing\SpanStatus;
use Renesans\Observability\Tracing\TraceContext;
use Renesans\Observability\Tracing\TracerProvider;
use RuntimeException;

final class InstrumentedHttpClientTest extends TestCase
{
    private function provider(RecordingSpanProcessor $processor): TracerProvider
    {
        return new TracerProvider(new AlwaysOnSampler(), null, [$processor]);
    }

    #[Test]
    public function createsClientSpanInjectsTraceContextAndRecordsMetrics(): void
    {
        $inner = new FakeHttpClient();
        $response = new Response(201, ['X-Result' => 'created'], 'ok');
        $inner->queueResponse($response);
        $registry = new MetricsRegistry();
        $processor = new RecordingSpanProcessor();
        $parent = new SpanContext(
            '4bf92f3577b34da6a3ce929d0e0e4736',
            '00f067aa0ba902b7',
            SpanContext::TRACE_FLAG_SAMPLED,
            'rojo=1',
        );
        $client = new InstrumentedHttpClient(
            $inner,
            $registry,
            $this->provider($processor)->getTracer(),
            parentContextProvider: static fn (): SpanContext => $parent,
        );

        $request = new Request(
            'post',
            'https://api.example.com:8443/v1/orders?token=query-secret',
            [
                'Authorization' => 'Bearer token-secret',
                'traceparent' => '00-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa-bbbbbbbbbbbbbbbb-01',
                'tracestate' => 'old=1',
            ],
        );

        $result = $client->sendRequest($request);

        self::assertSame($response, $result);
        self::assertSame($inner, $client->getClient());
        self::assertCount(1, $inner->requests);

        $sent = $inner->requests[0];
        self::assertSame('Bearer token-secret', $sent->getHeaderLine('Authorization'));
        self::assertSame('token=query-secret', $sent->getUri()->getQuery());
        self::assertSame('rojo=1', $sent->getHeaderLine('tracestate'));

        self::assertCount(1, $processor->spans);
        $span = $processor->spans[0];
        $traceparent = $sent->getHeaderLine('traceparent');
        self::assertSame('00-' . $span->getContext()->traceId . '-' . $span->getContext()->spanId . '-01', $traceparent);
        self::assertTrue(TraceContext::isValidTraceparent($traceparent));
        self::assertSame('00-' . $parent->traceId . '-' . $span->getContext()->spanId . '-01', $traceparent);
        self::assertSame('4bf92f3577b34da6a3ce929d0e0e4736', $span->getContext()->traceId);
        self::assertSame($parent, $span->getParentContext());

        self::assertSame('HTTP POST', $span->getName());
        self::assertSame(SpanKind::Client, $span->getKind());
        self::assertSame('POST', $span->getAttribute('http.method'));
        self::assertSame('https://api.example.com:8443/v1/orders', $span->getAttribute('http.url'));
        self::assertSame('api.example.com', $span->getAttribute('http.host'));
        self::assertSame(201, $span->getAttribute('http.status_code'));
        self::assertSame(SpanStatus::Ok, $span->getStatus());
        self::assertTrue($span->isEnded());

        $metrics = $registry->render();
        self::assertStringContainsString(
            'http_client_requests_total{method="POST",host="api.example.com",status="201"} 1',
            $metrics,
        );
        self::assertStringContainsString(
            'http_client_request_duration_seconds_count{method="POST",host="api.example.com"} 1',
            $metrics,
        );
        self::assertStringContainsString('http_client_errors_total 0', $metrics);
        self::assertStringNotContainsString('token-secret', $metrics);
        self::assertStringNotContainsString('query-secret', $metrics);
        self::assertStringNotContainsString('secret', (string) $span->getAttribute('http.url'));
    }

    #[Test]
    public function recordsTransportErrorMetricsAndSpanAndRethrows(): void
    {
        $inner = new FakeHttpClient();
        $error = new RuntimeException('connection refused');
        $inner->queueResponse($error);
        $registry = new MetricsRegistry();
        $processor = new RecordingSpanProcessor();
        $client = new InstrumentedHttpClient($inner, $registry, $this->provider($processor)->getTracer());
        $request = new Request('GET', 'http://service.internal/users/42?api_key=secret');

        try {
            $client->sendRequest($request);
            self::fail('Expected exception to propagate');
        } catch (RuntimeException $caught) {
            self::assertSame($error, $caught);
        }

        self::assertCount(1, $inner->requests);
        self::assertStringStartsWith('00-', $inner->requests[0]->getHeaderLine('traceparent'));

        $metrics = $registry->render();
        self::assertStringContainsString(
            'http_client_requests_total{method="GET",host="service.internal",status="error"} 1',
            $metrics,
        );
        self::assertStringContainsString(
            'http_client_errors_total{method="GET",host="service.internal"} 1',
            $metrics,
        );
        self::assertStringContainsString(
            'http_client_request_duration_seconds_count{method="GET",host="service.internal"} 1',
            $metrics,
        );
        self::assertStringNotContainsString('api_key', $metrics);

        $span = $processor->spans[0];
        self::assertSame(SpanStatus::Error, $span->getStatus());
        self::assertSame('connection refused', $span->getStatusDescription());
        self::assertCount(1, $span->getEvents());
        self::assertSame('exception', $span->getEvents()[0]->name);
        self::assertSame('http://service.internal/users/42', $span->getAttribute('http.url'));
        self::assertTrue($span->isEnded());
    }

    #[Test]
    public function serverErrorStatusMarksSpanErrorAndKeepsStatusCodeMetric(): void
    {
        $inner = new FakeHttpClient();
        $inner->queueResponse(new Response(503, [], 'down'));
        $registry = new MetricsRegistry();
        $processor = new RecordingSpanProcessor();
        $client = new InstrumentedHttpClient($inner, $registry, $this->provider($processor)->getTracer());

        $response = $client->sendRequest(new Request('GET', 'http://service.internal/health'));

        self::assertSame(503, $response->getStatusCode());
        self::assertStringContainsString(
            'http_client_requests_total{method="GET",host="service.internal",status="503"} 1',
            $registry->render(),
        );
        self::assertSame(SpanStatus::Error, $processor->spans[0]->getStatus());
        self::assertSame('HTTP 503', $processor->spans[0]->getStatusDescription());
    }

    #[Test]
    public function worksWithoutTracerAndMetricsAndDoesNotModifyRequest(): void
    {
        $inner = new FakeHttpClient();
        $response = new Response(200, [], 'ok');
        $inner->queueResponse($response);
        $client = new InstrumentedHttpClient($inner);
        $request = new Request('GET', 'http://example.test/path');

        $result = $client->sendRequest($request);

        self::assertSame($response, $result);
        self::assertSame($request, $inner->requests[0]);
        self::assertFalse($inner->requests[0]->hasHeader('traceparent'));

        $error = new RuntimeException('network failure');
        $inner->queueResponse($error);

        try {
            $client->sendRequest(new Request('GET', 'http://example.test/fail'));
            self::fail('Expected exception');
        } catch (RuntimeException $caught) {
            self::assertSame($error, $caught);
        }
    }
}
