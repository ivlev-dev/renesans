<?php

declare(strict_types=1);

namespace Renesans\Observability\Tests\Tracing;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Observability\Tests\Support\FakeClock;
use Renesans\Observability\Tests\Support\RecordingSpanProcessor;
use Renesans\Observability\Tracing\AlwaysOffSampler;
use Renesans\Observability\Tracing\AlwaysOnSampler;
use Renesans\Observability\Tracing\Span;
use Renesans\Observability\Tracing\SpanContext;
use Renesans\Observability\Tracing\SpanKind;
use Renesans\Observability\Tracing\SpanStatus;
use Renesans\Observability\Tracing\TraceIdRatioBasedSampler;
use Renesans\Observability\Tracing\TracerProvider;
use RuntimeException;
use stdClass;
use Throwable;

final class TracerTest extends TestCase
{
    private const TRACE_ID = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private function provider(
        FakeClock $clock,
        RecordingSpanProcessor $processor,
        ?\Renesans\Observability\Tracing\SamplerInterface $sampler = null,
    ): TracerProvider {
        return new TracerProvider(
            $sampler ?? new AlwaysOnSampler(),
            $clock,
            [$processor],
            static fn (): string => self::TRACE_ID,
            static fn (): string => '2222222222222222',
        );
    }

    #[Test]
    public function samplersBehaveAsExpected(): void
    {
        $traceId = self::TRACE_ID;
        self::assertTrue(new AlwaysOnSampler()->shouldSample(null, $traceId, 'span'));
        self::assertFalse(new AlwaysOffSampler()->shouldSample(null, $traceId, 'span'));

        $low = '00000000' . substr($traceId, 8);
        $high = 'ffffffff' . substr($traceId, 8);
        $half = new TraceIdRatioBasedSampler(0.5);
        self::assertSame(0.5, $half->getRatio());
        self::assertTrue($half->shouldSample(null, $low, 'span'));
        self::assertFalse($half->shouldSample(null, $high, 'span'));
        self::assertTrue($half->shouldSample(null, $low, 'span'));
        self::assertFalse($half->shouldSample(null, '80000000' . substr($traceId, 8), 'span'));
        self::assertTrue(new TraceIdRatioBasedSampler(1.0)->shouldSample(null, $high, 'span'));
        self::assertFalse(new TraceIdRatioBasedSampler(0.0)->shouldSample(null, $low, 'span'));

        foreach ([-0.1, 1.1, NAN, INF] as $ratio) {
            try {
                new TraceIdRatioBasedSampler($ratio);
                self::fail('Invalid ratio must fail');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function createsRootSpanWithClockAndEndsOnce(): void
    {
        $clock = new FakeClock(100.0);
        $processor = new RecordingSpanProcessor();
        $provider = $this->provider($clock, $processor);
        $tracer = $provider->getTracer('app', '1.0');

        self::assertSame($tracer, $provider->getTracer('app', '1.0'));
        self::assertSame('app', $tracer->getName());
        self::assertSame('1.0', $tracer->getVersion());
        self::assertSame($provider, $tracer->getProvider());

        $span = $tracer->startSpan('operation');

        self::assertSame('operation', $span->getName());
        self::assertSame(SpanKind::Internal, $span->getKind());
        self::assertSame(self::TRACE_ID, $span->getContext()->traceId);
        self::assertSame('2222222222222222', $span->getContext()->spanId);
        self::assertTrue($span->isSampled());
        self::assertNull($span->getParentContext());
        self::assertSame(100.0, $span->getStartTime());
        self::assertNull($span->getEndTime());
        self::assertFalse($span->isEnded());
        self::assertNull($span->durationSeconds());
        self::assertCount(0, $processor->spans);

        $clock->advance(2.5);
        $span->end();
        self::assertSame(102.5, $span->getEndTime());
        self::assertSame(2.5, $span->durationSeconds());
        self::assertTrue($span->isEnded());
        self::assertCount(1, $processor->spans);
        self::assertSame($span, $processor->spans[0]);

        $clock->advance(10.0);
        $span->end();
        self::assertSame(102.5, $span->getEndTime());
        self::assertCount(1, $processor->spans);
    }

    #[Test]
    public function spanRecordsAttributesEventsStatusAndException(): void
    {
        $clock = new FakeClock(50.0);
        $processor = new RecordingSpanProcessor();
        $tracer = $this->provider($clock, $processor)->getTracer();

        $span = $tracer->startSpan('work', SpanKind::Client, null, [
            'string' => 'value',
            'int' => 7,
            'float' => 1.5,
            'bool' => true,
        ]);

        self::assertSame('value', $span->getAttribute('string'));
        self::assertSame(7, $span->getAttribute('int'));
        self::assertNull($span->getAttribute('missing'));
        self::assertSame([
            'string' => 'value',
            'int' => 7,
            'float' => 1.5,
            'bool' => true,
        ], $span->getAttributes());

        $span->setAttribute('string', 'updated');
        self::assertSame('updated', $span->getAttribute('string'));

        $clock->advance(1.0);
        $span->addEvent('cache.miss', ['key' => 'user']);
        $span->addEvent('custom', [], 60.5);

        $events = $span->getEvents();
        self::assertCount(2, $events);
        self::assertSame('cache.miss', $events[0]->name);
        self::assertSame(51.0, $events[0]->timestamp);
        self::assertSame(['key' => 'user'], $events[0]->attributes);
        self::assertSame('custom', $events[1]->name);
        self::assertSame(60.5, $events[1]->timestamp);

        $exception = new RuntimeException('failure');
        $span->recordException($exception, 61.0);

        self::assertSame(SpanStatus::Error, $span->getStatus());
        self::assertSame('failure', $span->getStatusDescription());
        $events = $span->getEvents();
        self::assertCount(3, $events);
        self::assertSame('exception', $events[2]->name);
        self::assertSame(61.0, $events[2]->timestamp);
        self::assertSame(RuntimeException::class, $events[2]->attributes['exception.type']);
        self::assertSame('failure', $events[2]->attributes['exception.message']);
        self::assertArrayHasKey('exception.stacktrace', $events[2]->attributes);

        $span->setStatus(SpanStatus::Ok);
        self::assertSame(SpanStatus::Ok, $span->getStatus());
        self::assertNull($span->getStatusDescription());

        $span->setStatus(SpanStatus::Error, 'failed');
        self::assertSame(SpanStatus::Error, $span->getStatus());
        self::assertSame('failed', $span->getStatusDescription());

        $span->updateName('renamed');
        self::assertSame('renamed', $span->getName());
        $span->end();
    }

    #[Test]
    public function spanRejectsEmptyAttributeAndEventNames(): void
    {
        $span = new Span('test', SpanKind::Internal, SpanContext::generate());

        try {
            $span->setAttribute('', 'x');
            self::fail('Empty attribute key must fail');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        $this->expectException(InvalidArgumentException::class);
        $span->addEvent(' ');
    }

    #[Test]
    public function inSpanReturnsValueAndEndsSpan(): void
    {
        $clock = new FakeClock(10.0);
        $processor = new RecordingSpanProcessor();
        $tracer = $this->provider($clock, $processor)->getTracer();

        $result = $tracer->inSpan('work', function (Span $span): string {
            $span->setAttribute('step', 'one');

            return 'done';
        });

        self::assertSame('done', $result);
        self::assertCount(1, $processor->spans);
        $span = $processor->spans[0];
        self::assertTrue($span->isEnded());
        self::assertSame('work', $span->getName());
        self::assertSame('one', $span->getAttribute('step'));
        self::assertSame(SpanStatus::Unset, $span->getStatus());
    }

    #[Test]
    public function inSpanPropagatesExceptionsAndRecordsThem(): void
    {
        $clock = new FakeClock(10.0);
        $processor = new RecordingSpanProcessor();
        $tracer = $this->provider($clock, $processor)->getTracer();
        $exception = new RuntimeException('boom');

        try {
            $tracer->inSpan('failing', static function (Span $span) use ($exception): never {
                $span->setAttribute('attempt', 1);

                throw $exception;
            });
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
        self::assertSame(1, $span->getAttribute('attempt'));
    }

    #[Test]
    public function childSpanInheritsParentTraceAndRespectsParentSampling(): void
    {
        $clock = new FakeClock(1.0);
        $processor = new RecordingSpanProcessor();
        $provider = $this->provider($clock, $processor);
        $tracer = $provider->getTracer();

        $parent = new SpanContext(
            self::TRACE_ID,
            '3333333333333333',
            SpanContext::TRACE_FLAG_SAMPLED,
            'rojo=1',
        );
        $child = $tracer->startSpan('child', SpanKind::Internal, $parent);

        self::assertSame(self::TRACE_ID, $child->getContext()->traceId);
        self::assertSame('2222222222222222', $child->getContext()->spanId);
        self::assertSame('3333333333333333', $child->getParentContext()?->spanId);
        self::assertSame($parent, $child->getParentContext());
        self::assertSame('rojo=1', $child->getContext()->traceState);
        self::assertTrue($child->isSampled());

        $unsampledParent = new SpanContext(self::TRACE_ID, '4444444444444444', 0);
        $childOfUnsampled = $this->provider($clock, $processor, new AlwaysOffSampler())
            ->getTracer()
            ->startSpan('child', SpanKind::Internal, $unsampledParent);
        self::assertFalse($childOfUnsampled->isSampled());
        $childOfUnsampled->end();
        self::assertCount(0, $processor->spans);

        $sampledChildWithOffSampler = $this->provider($clock, $processor, new AlwaysOffSampler())
            ->getTracer()
            ->startSpan('child', SpanKind::Internal, $parent);
        self::assertTrue($sampledChildWithOffSampler->isSampled());
    }

    #[Test]
    public function unsampledRootSpanIsNotExported(): void
    {
        $clock = new FakeClock(1.0);
        $processor = new RecordingSpanProcessor();
        $provider = $this->provider($clock, $processor, new AlwaysOffSampler());
        $span = $provider->getTracer()->startSpan('root');

        self::assertFalse($span->isSampled());
        self::assertSame(0, $span->getContext()->traceFlags);
        $span->end();

        self::assertCount(0, $processor->spans);
    }

    #[Test]
    public function processorFailuresDoNotBreakBusinessPath(): void
    {
        $clock = new FakeClock(1.0);
        $processor = new RecordingSpanProcessor();
        $processor->throwOnEnd = new RuntimeException('processor failed');
        $provider = $this->provider($clock, $processor);

        $span = $provider->getTracer()->startSpan('root');
        $span->end();

        self::assertTrue($span->isEnded());

        $throwingOnEnd = new Span(
            'direct',
            SpanKind::Internal,
            SpanContext::generate(),
            null,
            null,
            static function (): void {
                throw new RuntimeException('callback failed');
            },
        );
        $throwingOnEnd->end();

        self::assertTrue($throwingOnEnd->isEnded());
    }

    #[Test]
    public function providerFlushShutdownAndProcessors(): void
    {
        $processor = new RecordingSpanProcessor();
        $second = new RecordingSpanProcessor();
        $provider = new TracerProvider(null, null, [$processor]);
        $provider->addProcessor($second);

        self::assertSame([$processor, $second], $provider->processors());
        self::assertInstanceOf(AlwaysOnSampler::class, $provider->getSampler());

        self::assertTrue($provider->forceFlush());
        self::assertSame(1, $processor->flushCalls);
        self::assertSame(1, $second->flushCalls);

        $second->forceFlushResult = false;
        self::assertFalse($provider->forceFlush());

        $provider->shutdown();
        self::assertSame(1, $processor->shutdownCalls);
        self::assertSame(1, $second->shutdownCalls);
    }

    #[Test]
    public function providerFlushAndShutdownSwallowProcessorExceptions(): void
    {
        $processor = new class () implements \Renesans\Observability\Tracing\SpanProcessorInterface {
            public function onEnd(Span $span): void
            {
            }

            public function forceFlush(): bool
            {
                throw new RuntimeException('flush failed');
            }

            public function shutdown(): void
            {
                throw new RuntimeException('shutdown failed');
            }
        };

        $provider = new TracerProvider(null, null, [$processor]);

        self::assertFalse($provider->forceFlush());
        $provider->shutdown();
        self::addToAssertionCount(1);
    }

    #[Test]
    public function providerValidatesProcessorsAndGenerators(): void
    {
        try {
            new TracerProvider(null, null, [new stdClass()]);
            self::fail('Invalid processor must fail');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        $provider = new TracerProvider(
            null,
            null,
            [],
            static fn (): string => 'invalid',
            static fn (): string => 'invalid',
        );

        try {
            $provider->generateTraceId();
            self::fail('Invalid trace id must fail');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        try {
            $provider->generateSpanId();
            self::fail('Invalid span id must fail');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }
    }

    #[Test]
    public function providerConvenienceMethodsDelegateToDefaultTracer(): void
    {
        $clock = new FakeClock(5.0);
        $processor = new RecordingSpanProcessor();
        $provider = $this->provider($clock, $processor, new AlwaysOffSampler());

        $span = $provider->startSpan('direct');
        self::assertSame('direct', $span->getName());
        $span->end();

        $result = $provider->inSpan('wrapped', static fn (Span $span): int => 42);
        self::assertSame(42, $result);
        self::assertCount(0, $processor->spans);
    }

    #[Test]
    public function spanConstructorUsesSystemClockWhenNoneProvided(): void
    {
        $before = microtime(true);
        $span = new Span('now', SpanKind::Server, SpanContext::generate());
        $after = microtime(true);

        self::assertGreaterThanOrEqual($before, $span->getStartTime());
        self::assertLessThanOrEqual($after, $span->getStartTime());
    }

    #[Test]
    public function exceptionEventAttributesCanBeExtended(): void
    {
        $span = new Span('test', SpanKind::Internal, SpanContext::generate());
        $span->recordException(new RuntimeException('x'), 1.0, ['custom' => 'value']);

        self::assertSame('value', $span->getEvents()[0]->attributes['custom']);

        try {
            throw new RuntimeException('y');
        } catch (Throwable $caught) {
            $span->recordException($caught);
        }

        self::assertCount(2, $span->getEvents());
    }

    #[Test]
    public function spanRejectsWhitespaceOnlyAttributeKeysAndEventNames(): void
    {
        $span = new Span('test', SpanKind::Internal, SpanContext::generate());

        try {
            $span->setAttribute("\t\n ", 'x');
            self::fail('Whitespace-only attribute key must fail');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        try {
            $span->setAttributes([" \r\n" => 'x']);
            self::fail('Whitespace-only attribute key must fail in bulk');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        $this->expectException(InvalidArgumentException::class);
        $span->addEvent("\t");
    }
}
