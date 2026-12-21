<?php

declare(strict_types=1);

namespace Renesans\Observability\Tests\Instrumentation;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Database\CoroutineRunner;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Observability\Instrumentation\InstrumentedQueueDriver;
use Renesans\Observability\Metrics\MetricsRegistry;
use Renesans\Observability\Tests\Support\FakeLogger;
use Renesans\Observability\Tests\Support\FakeQueueClock;
use Renesans\Observability\Tests\Support\RecordingSpanProcessor;
use Renesans\Observability\Tracing\AlwaysOnSampler;
use Renesans\Observability\Tracing\SpanContext;
use Renesans\Observability\Tracing\SpanKind;
use Renesans\Observability\Tracing\SpanStatus;
use Renesans\Observability\Tracing\TracerProvider;
use Renesans\Queue\Exception\QueueDriverException;
use Renesans\Queue\HandlerRegistry;
use Renesans\Queue\InMemoryQueueDriver;
use Renesans\Queue\Queue;
use Renesans\Queue\QueueMessage;
use Renesans\Queue\QueueOptions;
use Renesans\Queue\Worker;

final class InstrumentedQueueDriverTest extends TestCase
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
    public function workerProcessingRecordsSuccessMetricsLagSizeAndSpan(): void
    {
        $clock = new FakeQueueClock(1000);
        $inner = new InMemoryQueueDriver(new QueueOptions(), $clock);
        $registry = new MetricsRegistry();
        $processor = new RecordingSpanProcessor();
        $parent = new SpanContext(
            '4bf92f3577b34da6a3ce929d0e0e4736',
            '00f067aa0ba902b7',
            SpanContext::TRACE_FLAG_SAMPLED,
            'rojo=1',
        );
        $driver = new InstrumentedQueueDriver(
            $inner,
            $registry,
            $this->provider($processor)->getTracer(),
            parentContextProvider: static fn (): SpanContext => $parent,
        );
        $handlers = new HandlerRegistry();
        $handled = [];
        $handlers->register('app.jobs.Success', static function (array $payload) use (&$handled): void {
            $handled[] = $payload;
        });
        $options = new QueueOptions();
        $queue = new Queue($driver, $handlers, $options, null, $clock);
        $queue->push('app.jobs.Success', ['secret' => 'job-payload-secret']);

        self::assertSame(1, $driver->size('default'));
        self::assertStringContainsString('queue_size{queue="default"} 1', $registry->render());

        $clock->advance(5);
        $worker = new Worker($driver, $handlers, $options, null, $clock);
        $processed = CoroutineRunner::run(static fn (): int => $worker->run('default', 1), $this->loop);

        self::assertSame(1, $processed);
        self::assertSame([['secret' => 'job-payload-secret']], $handled);
        self::assertSame(0, $driver->size('default'));
        self::assertSame(0, $queue->size('default'));

        $metrics = $registry->render();
        self::assertStringContainsString(
            'queue_jobs_total{job="app.jobs.Success",queue="default",status="done",attempt="1"} 1',
            $metrics,
        );
        self::assertStringContainsString(
            'queue_job_duration_seconds_count{job="app.jobs.Success",queue="default"} 1',
            $metrics,
        );
        self::assertStringContainsString('queue_jobs_failed_total 0', $metrics);
        self::assertStringContainsString('queue_job_lag_seconds_count{queue="default"} 1', $metrics);
        self::assertStringContainsString('queue_size{queue="default"} 0', $metrics);
        self::assertStringNotContainsString('job-payload-secret', $metrics);

        self::assertCount(1, $processor->spans);
        $span = $processor->spans[0];
        self::assertSame('queue.process', $span->getName());
        self::assertSame(SpanKind::Consumer, $span->getKind());
        self::assertSame('4bf92f3577b34da6a3ce929d0e0e4736', $span->getContext()->traceId);
        self::assertSame($parent, $span->getParentContext());
        self::assertSame('renesans', $span->getAttribute('messaging.system'));
        self::assertSame('process', $span->getAttribute('messaging.operation'));
        self::assertSame('default', $span->getAttribute('messaging.destination.name'));
        self::assertSame('app.jobs.Success', $span->getAttribute('job.class'));
        self::assertSame(1, $span->getAttribute('attempt'));
        self::assertSame('done', $span->getAttribute('queue.job.status'));
        self::assertSame(1, $span->getAttribute('queue.job.attempts'));
        self::assertSame(SpanStatus::Ok, $span->getStatus());
        self::assertTrue($span->isEnded());
        self::assertStringNotContainsString('job-payload-secret', json_encode($span->getAttributes(), JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function retryAndDeadLetterRecordFailedStatusesAndPreserveWorkerFlow(): void
    {
        $clock = new FakeQueueClock(1000);
        $options = new QueueOptions(
            maxAttempts: 2,
            retryBackoff: 10,
            retryBackoffMultiplier: 1.0,
            maxRetryBackoff: 10,
            visibilityTimeout: 30,
        );
        $inner = new InMemoryQueueDriver($options, $clock);
        $registry = new MetricsRegistry();
        $processor = new RecordingSpanProcessor();
        $logger = new FakeLogger();
        $driver = new InstrumentedQueueDriver(
            $inner,
            $registry,
            $this->provider($processor)->getTracer(),
            $logger,
        );
        $handlers = new HandlerRegistry();
        $handlers->register('app.jobs.Failing', static function (array $payload, QueueMessage $message): void {
            throw new \RuntimeException('handler failed with secret payload ' . ($payload['secret'] ?? ''));
        });
        $queue = new Queue($driver, $handlers, $options, null, $clock);
        $queue->push('app.jobs.Failing', ['secret' => 'hidden']);
        $worker = new Worker($driver, $handlers, $options, null, $clock);

        CoroutineRunner::run(static fn (): int => $worker->run('default', 1), $this->loop);
        $clock->advance(10);
        CoroutineRunner::run(static fn (): int => $worker->run('default', 1), $this->loop);

        $metrics = $registry->render();
        self::assertStringContainsString(
            'queue_jobs_total{job="app.jobs.Failing",queue="default",status="released",attempt="1"} 1',
            $metrics,
        );
        self::assertStringContainsString(
            'queue_jobs_total{job="app.jobs.Failing",queue="default",status="dead_letter",attempt="2"} 1',
            $metrics,
        );
        self::assertStringContainsString(
            'queue_jobs_failed_total{job="app.jobs.Failing",queue="default"} 2',
            $metrics,
        );
        self::assertStringContainsString(
            'queue_job_duration_seconds_count{job="app.jobs.Failing",queue="default"} 2',
            $metrics,
        );
        self::assertStringNotContainsString('hidden', $metrics);
        self::assertStringNotContainsString('handler failed', $metrics);

        self::assertCount(1, $driver->failedJobs('default'));
        self::assertCount(2, $processor->spans);

        foreach ($processor->spans as $span) {
            self::assertSame('queue.process', $span->getName());
            self::assertSame(SpanStatus::Error, $span->getStatus());
            self::assertTrue($span->isEnded());
        }

        self::assertSame('released', $processor->spans[0]->getAttribute('queue.job.status'));
        self::assertSame('dead_letter', $processor->spans[1]->getAttribute('queue.job.status'));
        self::assertSame(2, $processor->spans[1]->getAttribute('attempt'));
        self::assertSame(\RuntimeException::class, $processor->spans[1]->getAttribute('queue.job.error_class'));

        self::assertCount(2, $logger->records);
        self::assertSame('Queue job failed', $logger->records[0]['message']);
        self::assertSame('released', $logger->records[0]['context']['status']);
        self::assertSame('dead_letter', $logger->records[1]['context']['status']);
        self::assertStringNotContainsString('hidden', json_encode($logger->records, JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function driverErrorsRecordFailedMetricsAndSpanAndRethrow(): void
    {
        $clock = new FakeQueueClock(1000);
        $inner = new InMemoryQueueDriver(new QueueOptions(), $clock);
        $registry = new MetricsRegistry();
        $processor = new RecordingSpanProcessor();
        $driver = new InstrumentedQueueDriver($inner, $registry, $this->provider($processor)->getTracer());
        $message = new QueueMessage(
            id: 'job-1',
            queue: 'default',
            jobClass: 'app.jobs.Test',
            payload: ['secret' => 'value'],
            createdAt: 1000,
            availableAt: 1000,
        );
        $driver->push($message);
        $reserved = $driver->reserve('default', 1000, 30);
        self::assertNotNull($reserved);

        $badMessage = $reserved->message->withReservationToken('wrong-token');

        try {
            $driver->ack($badMessage);
            self::fail('Expected QueueDriverException');
        } catch (QueueDriverException $error) {
            self::assertStringContainsString('Reservation', $error->getMessage());
        }

        $metrics = $registry->render();
        self::assertStringContainsString(
            'queue_jobs_total{job="app.jobs.Test",queue="default",status="failed",attempt="1"} 1',
            $metrics,
        );
        self::assertStringContainsString(
            'queue_jobs_failed_total{job="app.jobs.Test",queue="default"} 1',
            $metrics,
        );
        self::assertStringNotContainsString('wrong-token', $metrics);
        self::assertStringNotContainsString('secret', $metrics);

        $span = $processor->spans[0];
        self::assertSame(SpanStatus::Error, $span->getStatus());
        self::assertSame('failed', $span->getAttribute('queue.job.status'));
        self::assertCount(1, $span->getEvents());
        self::assertSame('exception', $span->getEvents()[0]->name);
        self::assertTrue($span->isEnded());
    }

    #[Test]
    public function proxiesRemainingDriverMethodsAndRetryFailed(): void
    {
        $clock = new FakeQueueClock(1000);
        $inner = new InMemoryQueueDriver(new QueueOptions(), $clock);
        $registry = new MetricsRegistry();
        $driver = new InstrumentedQueueDriver($inner, $registry);
        $message = new QueueMessage(
            id: 'job-retry',
            queue: 'default',
            jobClass: 'app.jobs.Retry',
            payload: ['x' => 1],
            maxAttempts: 1,
            createdAt: 1000,
            availableAt: 1000,
        );
        $driver->push($message);
        $reserved = $driver->reserve('default', 1000, 30);
        self::assertNotNull($reserved);
        $driver->fail($reserved->message, 1000, \RuntimeException::class, 'failure');

        self::assertCount(1, $driver->failedJobs('default'));
        self::assertSame(1, $driver->retryFailed('default'));
        self::assertSame(1, $driver->size('default'));
        self::assertSame(0, $driver->purgeFailed('default'));

        $driver->clear('default');
        self::assertSame(0, $driver->size('default'));
        self::assertStringContainsString(
            'queue_jobs_total{job="app.jobs.Retry",queue="default",status="dead_letter",attempt="1"} 1',
            $registry->render(),
        );
        self::assertStringContainsString('queue_size{queue="default"} 0', $registry->render());
    }

    #[Test]
    public function worksWithoutTracerAndMetrics(): void
    {
        $clock = new FakeQueueClock(1000);
        $inner = new InMemoryQueueDriver(new QueueOptions(), $clock);
        $driver = new InstrumentedQueueDriver($inner);
        $message = new QueueMessage(
            id: 'job-plain',
            queue: 'default',
            jobClass: 'app.jobs.Plain',
            createdAt: 1000,
            availableAt: 1000,
        );

        $driver->push($message);
        $reserved = $driver->reserve('default', 1000, 30);
        self::assertNotNull($reserved);
        self::assertSame(1, $driver->size('default'));
        $driver->ack($reserved->message);
        self::assertSame(0, $driver->size('default'));
        $driver->delete($message);
    }
}
