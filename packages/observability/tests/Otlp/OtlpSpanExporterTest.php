<?php

declare(strict_types=1);

namespace Renesans\Observability\Tests\Otlp;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Http\Message\Response;
use Renesans\Observability\Otlp\OtlpExporter;
use Renesans\Observability\Otlp\OtlpExporterOptions;
use Renesans\Observability\Otlp\OtlpSpanExporter;
use Renesans\Observability\Tests\Support\FakeClock;
use Renesans\Observability\Tests\Support\FakeHttpClient;
use Renesans\Observability\Tracing\Span;
use Renesans\Observability\Tracing\SpanContext;
use Renesans\Observability\Tracing\SpanKind;
use Renesans\Observability\Tracing\TracerProvider;
use RuntimeException;

final class OtlpSpanExporterTest extends TestCase
{
    private function span(string $name, bool $sampled = true, float $start = 10.0): Span
    {
        $context = new SpanContext(
            '4bf92f3577b34da6a3ce929d0e0e4736',
            str_pad(dechex(crc32($name) & 0xFFFFFFFF), 16, '0', STR_PAD_LEFT),
            $sampled ? SpanContext::TRACE_FLAG_SAMPLED : 0,
        );
        $span = new Span($name, SpanKind::Internal, $context, null, $start);
        $span->end($start + 1.0);

        return $span;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodedRequest(FakeHttpClient $client, int $index): array
    {
        $body = (string) $client->requests[$index]->getBody();
        $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    #[Test]
    public function batchesSpansAndFlushesOnBatchSizeAndManually(): void
    {
        $client = new FakeHttpClient();
        $exporter = new OtlpExporter($client, new OtlpExporterOptions(endpoint: 'http://collector:4318', allowInsecureHttp: true));
        $batching = new OtlpSpanExporter($exporter, batchSize: 2, maxQueueSize: 4);

        self::assertSame(2, $batching->getBatchSize());
        self::assertSame($exporter, $batching->getExporter());

        $batching->onEnd($this->span('one'));
        self::assertSame(1, $batching->getBufferedCount());
        self::assertCount(0, $client->requests);

        $batching->onEnd($this->span('two'));
        self::assertSame(0, $batching->getBufferedCount());
        self::assertCount(1, $client->requests);
        $payload = $this->decodedRequest($client, 0);
        self::assertIsArray($payload['resourceSpans']);
        $spans = $payload['resourceSpans'][0]['scopeSpans'][0]['spans'];
        self::assertIsArray($spans);
        self::assertCount(2, $spans);
        self::assertSame('one', $spans[0]['name']);
        self::assertSame('two', $spans[1]['name']);

        $batching->onEnd($this->span('three'));
        self::assertSame(1, $batching->getBufferedCount());
        self::assertCount(1, $client->requests);

        self::assertTrue($batching->forceFlush());
        self::assertSame(0, $batching->getBufferedCount());
        self::assertCount(2, $client->requests);
        $payload = $this->decodedRequest($client, 1);
        $spans = $payload['resourceSpans'][0]['scopeSpans'][0]['spans'];
        self::assertIsArray($spans);
        self::assertCount(1, $spans);
        self::assertSame('three', $spans[0]['name']);

        self::assertTrue($batching->flush());
        self::assertCount(2, $client->requests);
        $batching->shutdown();
        self::assertCount(2, $client->requests);
    }

    #[Test]
    public function ignoresUnsampledSpans(): void
    {
        $client = new FakeHttpClient();
        $batching = new OtlpSpanExporter(new OtlpExporter($client), batchSize: 1, maxQueueSize: 2);

        $batching->onEnd($this->span('ignored', false));

        self::assertSame(0, $batching->getBufferedCount());
        self::assertTrue($batching->flush());
        self::assertCount(0, $client->requests);
    }

    #[Test]
    public function flushReturnsFalseOnHttpErrorAndKeepsExporterError(): void
    {
        $client = new FakeHttpClient();
        $client->queueResponse(new Response(502));
        $batching = new OtlpSpanExporter(new OtlpExporter($client), batchSize: 10, maxQueueSize: 20);

        $batching->onEnd($this->span('failing'));
        self::assertFalse($batching->flush());
        self::assertSame(1, $batching->getBufferedCount());
        self::assertSame(0, $batching->getDroppedCount());
        self::assertSame(502, $batching->getExporter()->getLastStatusCode());
        self::assertNotNull($batching->getExporter()->getLastError());

        $client->queueResponse(new Response(200));
        self::assertTrue($batching->forceFlush());
        self::assertSame(0, $batching->getBufferedCount());
        self::assertCount(2, $client->requests);
    }

    #[Test]
    public function flushSwallowsClientExceptionsAndReturnsFalse(): void
    {
        $client = new FakeHttpClient();
        $client->queueResponse(new RuntimeException('network down'));
        $batching = new OtlpSpanExporter(new OtlpExporter($client), batchSize: 10, maxQueueSize: 20);

        $batching->onEnd($this->span('failing'));
        self::assertFalse($batching->flush());
        self::assertSame('network down', $batching->getExporter()->getLastError());
    }

    #[Test]
    public function exportsEndedSpansFromTracerProvider(): void
    {
        $client = new FakeHttpClient();
        $otlp = new OtlpExporter($client, new OtlpExporterOptions(
            endpoint: 'http://collector:4318',
            serviceName: 'api',
            allowInsecureHttp: true,
        ));
        $batching = new OtlpSpanExporter($otlp, batchSize: 10, maxQueueSize: 20);
        $clock = new FakeClock(1700000000.5);
        $provider = new TracerProvider(null, $clock, [$batching]);
        $tracer = $provider->getTracer('app', '2.0');

        $result = $tracer->inSpan('work', function (Span $span) use ($clock): string {
            $span->setAttribute('key', 'value');
            $clock->advance(0.25);

            return 'ok';
        }, SpanKind::Server);

        self::assertSame('ok', $result);
        self::assertSame(1, $batching->getBufferedCount());
        self::assertCount(0, $client->requests);

        self::assertTrue($provider->forceFlush());
        self::assertCount(1, $client->requests);
        self::assertSame(0, $batching->getBufferedCount());

        $payload = $this->decodedRequest($client, 0);
        $spans = $payload['resourceSpans'][0]['scopeSpans'][0]['spans'];
        self::assertIsArray($spans);
        self::assertCount(1, $spans);
        self::assertSame('work', $spans[0]['name']);
        self::assertSame(2, $spans[0]['kind']);
        self::assertSame('1700000000500000000', $spans[0]['startTimeUnixNano']);
        self::assertSame('1700000000750000000', $spans[0]['endTimeUnixNano']);
        self::assertSame(
            [['key' => 'key', 'value' => ['stringValue' => 'value']]],
            $spans[0]['attributes'],
        );
        self::assertSame(['code' => 0], $spans[0]['status']);

        $provider->shutdown();
        self::assertCount(1, $client->requests);
    }

    #[Test]
    public function requeuesFailedBatchAndDropsOverflowWithCounter(): void
    {
        $client = new FakeHttpClient();
        $client->queueResponse(new Response(502));
        $batching = new OtlpSpanExporter(new OtlpExporter($client), batchSize: 2, maxQueueSize: 2, maxRetries: 2, retryBaseDelaySeconds: 0.01);

        $batching->onEnd($this->span('one'));
        self::assertSame(1, $batching->getBufferedCount());
        $batching->onEnd($this->span('two'));
        self::assertSame(2, $batching->getBufferedCount());
        self::assertSame(0, $batching->getDroppedCount());
        self::assertCount(1, $client->requests);

        $batching->onEnd($this->span('overflow'));
        self::assertSame(1, $batching->getDroppedCount());
        self::assertSame(2, $batching->getBufferedCount());

        $client->queueResponse(new Response(200));
        self::assertTrue($batching->forceFlush());
        self::assertSame(0, $batching->getBufferedCount());
        self::assertCount(2, $client->requests);
    }

    #[Test]
    public function dropsBatchAfterConfiguredRetries(): void
    {
        $client = new FakeHttpClient();
        for ($i = 0; $i < 3; $i++) {
            $client->queueResponse(new Response(502));
        }
        $batching = new OtlpSpanExporter(new OtlpExporter($client), batchSize: 10, maxQueueSize: 20, maxRetries: 2, retryBaseDelaySeconds: 0.01);

        $batching->onEnd($this->span('failing'));
        self::assertFalse($batching->flush());
        self::assertSame(1, $batching->getBufferedCount());
        self::assertFalse($batching->flush());
        self::assertSame(1, $batching->getBufferedCount());
        self::assertFalse($batching->flush());
        self::assertSame(0, $batching->getBufferedCount());
        self::assertSame(1, $batching->getDroppedCount());
    }

    #[Test]
    public function validatesBatchConfiguration(): void
    {
        $exporter = new OtlpExporter(new FakeHttpClient());

        foreach ([[0, 10, 3], [10, 0, 3], [10, 5, 3], [10, 10, 0]] as [$batchSize, $maxQueueSize, $maxRetries]) {
            try {
                new OtlpSpanExporter($exporter, $batchSize, $maxQueueSize, $maxRetries);
                self::fail('Invalid batch configuration must fail');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
