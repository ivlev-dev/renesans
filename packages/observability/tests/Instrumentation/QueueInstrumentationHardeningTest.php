<?php

declare(strict_types=1);

namespace Renesans\Observability\Tests\Instrumentation;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Database\CoroutineRunner;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Observability\Instrumentation\InstrumentedQueueDriver;
use Renesans\Observability\Tests\Support\FakeQueueClock;
use Renesans\Observability\Tests\Support\RecordingSpanProcessor;
use Renesans\Observability\Tracing\AlwaysOnSampler;
use Renesans\Observability\Tracing\SpanContext;
use Renesans\Observability\Tracing\SpanKind;
use Renesans\Observability\Tracing\TracerProvider;
use Renesans\Queue\HandlerRegistry;
use Renesans\Queue\InMemoryQueueDriver;
use Renesans\Queue\Queue;
use Renesans\Queue\QueueMessage;
use Renesans\Queue\QueueOptions;
use Renesans\Queue\Worker;

use function Renesans\Coroutine\delay;

final class QueueInstrumentationHardeningTest extends TestCase
{
    private EventLoop $loop;

    protected function setUp(): void
    {
        $this->loop = new EventLoop();
        Loop::set($this->loop);
    }

    protected function tearDown(): void
    {
        Loop::reset();
    }

    private function provider(RecordingSpanProcessor $processor): TracerProvider
    {
        return new TracerProvider(new AlwaysOnSampler(), null, [$processor]);
    }

    #[Test]
    public function decoratorPreservesLeaseRenewalDuringLongJob(): void
    {
        $clock = new FakeQueueClock(1000);
        $options = new QueueOptions(visibilityTimeout: 2);
        $inner = new InMemoryQueueDriver($options, $clock);
        $processor = new RecordingSpanProcessor();
        $driver = new InstrumentedQueueDriver($inner, null, $this->provider($processor)->getTracer());
        $registry = new HandlerRegistry();
        $duplicate = false;
        $registry->register('long.job', static function () use ($inner, $clock, &$duplicate): void {
            delay(0.6);
            $clock->advance(1);
            delay(0.6);
            $clock->advance(1);
            delay(0.6);
            $clock->advance(1);
            $duplicate = $inner->reserve('default', $clock->now(), 2) !== null;
        });
        $queue = new Queue($driver, $registry, $options, null, $clock);
        $queue->push('long.job');
        $worker = new Worker($driver, $registry, $options, null, $clock);

        $handled = CoroutineRunner::run(static fn (): int => $worker->run('default', 1), $this->loop);

        self::assertSame(1, $handled);
        self::assertFalse($duplicate);
        self::assertSame(0, $inner->size('default'));
        self::assertCount(1, $processor->spans);
        self::assertSame('done', $processor->spans[0]->getAttribute('queue.job.status'));
    }

    #[Test]
    public function deleteFinishesPendingSpanAndClearsPendingEntry(): void
    {
        $clock = new FakeQueueClock(1000);
        $inner = new InMemoryQueueDriver(new QueueOptions(), $clock);
        $processor = new RecordingSpanProcessor();
        $driver = new InstrumentedQueueDriver($inner, null, $this->provider($processor)->getTracer());
        $driver->push(new QueueMessage(
            id: 'delete-me',
            queue: 'default',
            jobClass: 'app.jobs.Delete',
            createdAt: 1000,
            availableAt: 1000,
        ));
        $reserved = $driver->reserve('default', 1000, 30);
        self::assertNotNull($reserved);

        $driver->delete($reserved->message);

        self::assertCount(1, $processor->spans);
        self::assertTrue($processor->spans[0]->isEnded());
        self::assertSame('deleted', $processor->spans[0]->getAttribute('queue.job.status'));
        $pending = (new \ReflectionProperty(InstrumentedQueueDriver::class, 'pending'))->getValue($driver);
        self::assertSame([], $pending);
    }

    #[Test]
    public function propagatesTraceContextFromPushToConsumerSpan(): void
    {
        $clock = new FakeQueueClock(1000);
        $inner = new InMemoryQueueDriver(new QueueOptions(), $clock);
        $processor = new RecordingSpanProcessor();
        $parent = new SpanContext(
            '4bf92f3577b34da6a3ce929d0e0e4736',
            '00f067aa0ba902b7',
            SpanContext::TRACE_FLAG_SAMPLED,
            'rojo=1',
        );
        $current = $parent;
        $driver = new InstrumentedQueueDriver(
            $inner,
            null,
            $this->provider($processor)->getTracer(),
            parentContextProvider: static function () use (&$current) {
                return $current;
            },
        );

        $driver->push(new QueueMessage(
            id: 'trace-job',
            queue: 'default',
            jobClass: 'app.jobs.Trace',
            createdAt: 1000,
            availableAt: 1000,
        ));

        $current = null;
        $reserved = $driver->reserve('default', 1000, 30);
        self::assertNotNull($reserved);
        self::assertStringStartsWith('00-' . $parent->traceId . '-', $reserved->message->metadata['traceparent'] ?? '');
        self::assertSame('rojo=1', $reserved->message->metadata['tracestate'] ?? null);
        $driver->ack($reserved->message);
        self::assertCount(1, $processor->spans);
        $span = $processor->spans[0];
        self::assertSame(SpanKind::Consumer, $span->getKind());
        self::assertNotNull($span->getParentContext());
        self::assertSame($parent->traceId, $span->getParentContext()->traceId);
        self::assertSame($parent->spanId, $span->getParentContext()->spanId);
        self::assertSame('rojo=1', $span->getParentContext()->traceState);
    }
}
