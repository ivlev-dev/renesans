<?php

declare(strict_types=1);

namespace Renesans\Observability\Tests\Otlp;

use InvalidArgumentException;
use JsonException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Http\Message\Response;
use Renesans\Observability\Otlp\OtlpExporter;
use Renesans\Observability\Otlp\OtlpExporterOptions;
use Renesans\Observability\Tests\Support\FakeHttpClient;
use Renesans\Observability\Tracing\Span;
use Renesans\Observability\Tracing\SpanContext;
use Renesans\Observability\Tracing\SpanKind;
use Renesans\Observability\Tracing\SpanStatus;
use RuntimeException;

final class OtlpExporterTest extends TestCase
{
    private function spanWithStatus(): Span
    {
        $parent = new SpanContext(
            'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
            '2222222222222222',
            SpanContext::TRACE_FLAG_SAMPLED,
        );
        $context = new SpanContext(
            '4bf92f3577b34da6a3ce929d0e0e4736',
            '00f067aa0ba902b7',
            SpanContext::TRACE_FLAG_SAMPLED,
        );
        $span = new Span('GET /users/{id}', SpanKind::Server, $context, $parent, 1700000000.5);
        $span->setAttributes([
            'http.method' => 'GET',
            'http.status_code' => 200,
            'retries' => 3,
            'ratio' => 0.25,
            'ok' => true,
        ]);
        $span->addEvent('cache.miss', ['key' => 'user'], 1700000000.625);
        $span->setStatus(SpanStatus::Error, 'boom');
        $span->end(1700000000.75);

        return $span;
    }

    private function options(): OtlpExporterOptions
    {
        return new OtlpExporterOptions(
            endpoint: 'http://collector:4318/',
            headers: ['X-Api-Key' => 'secret'],
            serviceName: 'checkout',
            resourceAttributes: ['deployment.environment' => 'prod'],
            scopeName: 'renesans-observability',
            scopeVersion: '0.1.0',
            allowInsecureHttp: true,
        );
    }

    #[Test]
    public function buildsOtlpPayloadWithResourceScopeSpanStatusEventsAndAttributes(): void
    {
        $exporter = new OtlpExporter(new FakeHttpClient(), $this->options());
        $payload = $exporter->buildPayload([$this->spanWithStatus()]);

        self::assertSame([
            'resourceSpans' => [
                [
                    'resource' => [
                        'attributes' => [
                            ['key' => 'service.name', 'value' => ['stringValue' => 'checkout']],
                            ['key' => 'deployment.environment', 'value' => ['stringValue' => 'prod']],
                        ],
                    ],
                    'scopeSpans' => [
                        [
                            'scope' => ['name' => 'renesans-observability', 'version' => '0.1.0'],
                            'spans' => [
                                [
                                    'traceId' => '4bf92f3577b34da6a3ce929d0e0e4736',
                                    'spanId' => '00f067aa0ba902b7',
                                    'name' => 'GET /users/{id}',
                                    'kind' => 2,
                                    'startTimeUnixNano' => '1700000000500000000',
                                    'endTimeUnixNano' => '1700000000750000000',
                                    'attributes' => [
                                        ['key' => 'http.method', 'value' => ['stringValue' => 'GET']],
                                        ['key' => 'http.status_code', 'value' => ['intValue' => '200']],
                                        ['key' => 'retries', 'value' => ['intValue' => '3']],
                                        ['key' => 'ratio', 'value' => ['doubleValue' => 0.25]],
                                        ['key' => 'ok', 'value' => ['boolValue' => true]],
                                    ],
                                    'status' => ['code' => 2, 'message' => 'boom'],
                                    'parentSpanId' => '2222222222222222',
                                    'events' => [
                                        [
                                            'timeUnixNano' => '1700000000625000000',
                                            'name' => 'cache.miss',
                                            'attributes' => [
                                                ['key' => 'key', 'value' => ['stringValue' => 'user']],
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ], $payload);
    }

    #[Test]
    public function rootSpanOmitsParentAndUsesKindAndUnsetStatus(): void
    {
        $exporter = new OtlpExporter(new FakeHttpClient(), new OtlpExporterOptions(resourceAttributes: ['service.name' => 'custom']));
        $context = new SpanContext(
            '4bf92f3577b34da6a3ce929d0e0e4736',
            '00f067aa0ba902b7',
            SpanContext::TRACE_FLAG_SAMPLED,
        );
        $span = new Span('job', SpanKind::Consumer, $context, null, 1700000000.0);
        $span->end(1700000000.25);

        $payload = $exporter->buildPayload([$span]);
        self::assertIsArray($payload['resourceSpans']);
        $resourceSpans = $payload['resourceSpans'];
        self::assertIsArray($resourceSpans[0]);
        self::assertIsArray($resourceSpans[0]['resource']);
        self::assertSame(
            [['key' => 'service.name', 'value' => ['stringValue' => 'custom']]],
            $resourceSpans[0]['resource']['attributes'],
        );
        self::assertIsArray($resourceSpans[0]['scopeSpans']);
        self::assertIsArray($resourceSpans[0]['scopeSpans'][0]);
        self::assertIsArray($resourceSpans[0]['scopeSpans'][0]['scope']);
        self::assertSame(['name' => 'renesans'], $resourceSpans[0]['scopeSpans'][0]['scope']);
        self::assertIsArray($resourceSpans[0]['scopeSpans'][0]['spans']);
        self::assertIsArray($resourceSpans[0]['scopeSpans'][0]['spans'][0]);
        $encoded = $resourceSpans[0]['scopeSpans'][0]['spans'][0];

        self::assertArrayNotHasKey('parentSpanId', $encoded);
        self::assertSame(5, $encoded['kind']);
        self::assertSame(['code' => 0], $encoded['status']);
        self::assertArrayNotHasKey('events', $encoded);
        self::assertSame('1700000000000000000', $encoded['startTimeUnixNano']);
        self::assertSame('1700000000250000000', $encoded['endTimeUnixNano']);
    }

    #[Test]
    public function emptySpansProduceEmptyPayloadAndJson(): void
    {
        $exporter = new OtlpExporter(new FakeHttpClient());

        self::assertSame(['resourceSpans' => []], $exporter->buildPayload([]));
        self::assertSame('{"resourceSpans":[]}', $exporter->toJson([]));
    }

    #[Test]
    public function toJsonEncodesPayload(): void
    {
        $exporter = new OtlpExporter(new FakeHttpClient(), $this->options());
        $decoded = json_decode($exporter->toJson([$this->spanWithStatus()]), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame($exporter->buildPayload([$this->spanWithStatus()]), $decoded);
    }

    #[Test]
    public function exportsViaPsr18ClientWithConfiguredEndpointAndHeaders(): void
    {
        $client = new FakeHttpClient();
        $client->queueResponse(new Response(200, ['Content-Type' => 'application/json'], '{}'));
        $exporter = new OtlpExporter($client, $this->options());
        $span = $this->spanWithStatus();

        self::assertTrue($exporter->export([$span]));
        self::assertSame(200, $exporter->getLastStatusCode());
        self::assertNull($exporter->getLastError());
        self::assertCount(1, $client->requests);

        $request = $client->requests[0];
        self::assertSame('POST', $request->getMethod());
        self::assertSame('http://collector:4318/v1/traces', (string) $request->getUri());
        self::assertSame('application/json', $request->getHeaderLine('Content-Type'));
        self::assertSame('secret', $request->getHeaderLine('X-Api-Key'));
        self::assertSame(
            $exporter->buildPayload([$span]),
            json_decode((string) $request->getBody(), true, 512, JSON_THROW_ON_ERROR),
        );
    }

    #[Test]
    public function endpointWithTracesPathIsNotDuplicated(): void
    {
        $client = new FakeHttpClient();
        $exporter = new OtlpExporter($client, new OtlpExporterOptions(endpoint: 'http://collector:4318/v1/traces', allowInsecureHttp: true));

        self::assertTrue($exporter->export([$this->spanWithStatus()]));
        self::assertSame('http://collector:4318/v1/traces', (string) $client->requests[0]->getUri());
    }

    #[Test]
    public function exportWithEmptySpansSkipsRequest(): void
    {
        $client = new FakeHttpClient();
        $exporter = new OtlpExporter($client);

        self::assertTrue($exporter->export([]));
        self::assertSame([], $client->requests);
        self::assertNull($exporter->getLastStatusCode());
    }

    #[Test]
    public function httpErrorReturnsFalseAndRecordsError(): void
    {
        $client = new FakeHttpClient();
        $client->queueResponse(new Response(500, [], 'server error'));
        $exporter = new OtlpExporter($client, $this->options());

        self::assertFalse($exporter->export([$this->spanWithStatus()]));
        self::assertSame(500, $exporter->getLastStatusCode());
        self::assertSame('OTLP export failed with HTTP status 500', $exporter->getLastError());

        $client->queueResponse(new Response(400));
        self::assertFalse($exporter->export([$this->spanWithStatus()]));
        self::assertSame(400, $exporter->getLastStatusCode());
    }

    #[Test]
    public function networkFailureReturnsFalseWithoutThrowing(): void
    {
        $client = new FakeHttpClient();
        $client->queueResponse(new RuntimeException('connection refused'));
        $exporter = new OtlpExporter($client, $this->options());

        self::assertFalse($exporter->export([$this->spanWithStatus()]));
        self::assertNull($exporter->getLastStatusCode());
        self::assertSame('connection refused', $exporter->getLastError());
    }

    #[Test]
    public function serializationFailureReturnsFalseWithoutThrowing(): void
    {
        $client = new FakeHttpClient();
        $exporter = new OtlpExporter($client, $this->options());
        $context = new SpanContext(
            '4bf92f3577b34da6a3ce929d0e0e4736',
            '00f067aa0ba902b7',
            SpanContext::TRACE_FLAG_SAMPLED,
        );
        $span = new Span('bad', SpanKind::Internal, $context, null, 1.0);
        $span->setAttribute('inf', INF);
        $span->end(2.0);

        self::assertFalse($exporter->export([$span]));
        self::assertNotNull($exporter->getLastError());
        self::assertSame([], $client->requests);
    }

    #[Test]
    public function optionsValidateInputs(): void
    {
        $cases = [
            static fn () => new OtlpExporterOptions(endpoint: '   '),
            static fn () => new OtlpExporterOptions(timeout: 0.0),
            static fn () => new OtlpExporterOptions(timeout: NAN),
            static fn () => new OtlpExporterOptions(serviceName: ' '),
            static fn () => new OtlpExporterOptions(scopeName: ''),
            static fn () => new OtlpExporterOptions(headers: ['' => 'x']),
            static fn () => new OtlpExporterOptions(headers: ['X-Test' => ['array']]),
            static fn () => new OtlpExporterOptions(headers: ['X-Test' => "line\r\nbreak"]),
            static fn () => new OtlpExporterOptions(resourceAttributes: ['bad' => ['array']]),
            static fn () => new OtlpExporterOptions(resourceAttributes: ['' => 'x']),
        ];

        foreach ($cases as $case) {
            try {
                $case();
                self::fail('Invalid options must fail');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function encodesEscapedUnicodeAndSpecialValuesConsistently(): void
    {
        $exporter = new OtlpExporter(new FakeHttpClient(), $this->options());
        $context = new SpanContext(
            '4bf92f3577b34da6a3ce929d0e0e4736',
            '00f067aa0ba902b7',
            SpanContext::TRACE_FLAG_SAMPLED,
        );
        $span = new Span('GET /items "quoted"', SpanKind::Server, $context, null, 1700000000.5);
        $span->setAttributes([
            'text' => "line1\nпривет \"quoted\" \\ path",
            'negative' => -5,
            'flag' => false,
            'ratio' => 0.125,
        ]);
        $span->setStatus(SpanStatus::Error, 'bad "status"\nline');
        $span->addEvent('cache "miss"', ['key' => 'user\n1']);
        $span->end(1700000000.75);

        $json = $exporter->toJson([$span]);
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame($exporter->buildPayload([$span]), $decoded);
        self::assertStringContainsString('привет', $json);
        self::assertStringContainsString('\\"quoted\\"', $json);
    }

    #[Test]
    public function rejectsInvalidUtf8AndNonFiniteJsonAttributes(): void
    {
        $exporter = new OtlpExporter(new FakeHttpClient());
        $context = SpanContext::generate();
        $badUtf8 = new Span('bad', SpanKind::Internal, $context, null, 1.0);
        $badUtf8->setAttribute('bad', "\xC3\x28");
        $badUtf8->end(2.0);

        try {
            $exporter->toJson([$badUtf8]);
            self::fail('Invalid UTF-8 attribute must fail JSON encoding');
        } catch (JsonException) {
            self::addToAssertionCount(1);
        }

        $infinite = new Span('inf', SpanKind::Internal, $context, null, 1.0);
        $infinite->setAttribute('ratio', INF);
        $infinite->end(2.0);

        foreach ([$infinite] as $span) {
            try {
                $exporter->buildPayload([$span]);
                self::fail('Non-finite double must fail payload building');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }

            try {
                $exporter->toJson([$span]);
                self::fail('Non-finite double must fail JSON building');
            } catch (\Throwable $error) {
                self::assertInstanceOf(InvalidArgumentException::class, $error);
            }
        }
    }
}
