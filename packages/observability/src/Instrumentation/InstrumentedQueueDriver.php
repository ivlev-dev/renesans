<?php

declare(strict_types=1);

namespace Renesans\Observability\Instrumentation;

use Closure;
use Psr\Log\LoggerInterface;
use Renesans\Observability\Dev\ProfilerCollectorInterface;
use Renesans\Observability\Metrics\Counter;
use Renesans\Observability\Metrics\Gauge;
use Renesans\Observability\Metrics\Histogram;
use Renesans\Observability\Metrics\MetricsRegistry;
use Renesans\Observability\Tracing\Span;
use Renesans\Observability\Tracing\SpanContext;
use Renesans\Observability\Tracing\SpanKind;
use Renesans\Observability\Tracing\SpanStatus;
use Renesans\Observability\Tracing\TraceContext;
use Renesans\Observability\Tracing\Tracer;
use Renesans\Queue\Exception\QueueException;
use Renesans\Queue\FailedJob;
use Renesans\Queue\FailedJobRetryInterface;
use Renesans\Queue\QueueDriverInterface;
use Renesans\Queue\QueueLeaseRenewalInterface;
use Renesans\Queue\QueueMessage;
use Renesans\Queue\ReservedJob;
use Throwable;

final class InstrumentedQueueDriver implements QueueDriverInterface, FailedJobRetryInterface, QueueLeaseRenewalInterface
{
    /**
     * @var (Closure(): ?SpanContext)|null
     */
    private readonly ?Closure $parentContextProvider;

    private readonly ?Counter $jobsTotal;

    private readonly ?Histogram $jobDuration;

    private readonly ?Counter $jobsFailedTotal;

    private readonly ?Histogram $jobLag;

    private readonly ?Gauge $queueSize;

    /**
     * @var array<string, Counter>
     */
    private array $jobCounters = [];

    /**
     * @var array<string, Histogram>
     */
    private array $durationHistograms = [];

    /**
     * @var array<string, Counter>
     */
    private array $failedCounters = [];

    /**
     * @var array<string, Histogram>
     */
    private array $lagHistograms = [];

    /**
     * @var array<string, Gauge>
     */
    private array $queueSizeGauges = [];

    /**
     * @var array<string, array{
     *     span: Span|null,
     *     startedAt: int,
     *     job: string,
     *     queue: string,
     *     attempts: int
     * }>
     */
    private array $pending = [];

    public function __construct(
        private readonly QueueDriverInterface $driver,
        ?MetricsRegistry $metrics = null,
        private readonly ?Tracer $tracer = null,
        private readonly ?LoggerInterface $logger = null,
        ?callable $parentContextProvider = null,
        private readonly ?ProfilerCollectorInterface $collector = null,
    ) {
        $this->parentContextProvider = $parentContextProvider === null
            ? null
            : Closure::fromCallable($parentContextProvider);
        $this->jobsTotal = $metrics?->counter('queue_jobs_total', 'Total number of processed queue jobs');
        $this->jobDuration = $metrics?->histogram(
            'queue_job_duration_seconds',
            'Queue job processing duration in seconds',
        );
        $this->jobsFailedTotal = $metrics?->counter(
            'queue_jobs_failed_total',
            'Total number of failed queue jobs',
        );
        $this->jobLag = $metrics?->histogram(
            'queue_job_lag_seconds',
            'Time between queue job creation and reservation in seconds',
        );
        $this->queueSize = $metrics?->gauge('queue_size', 'Number of jobs in the queue');
    }

    public function push(QueueMessage $message): string
    {
        $startedAt = hrtime(true);
        $context = $this->parentContext();

        if ($context !== null) {
            $metadata = $message->metadata;
            $metadata['traceparent'] = TraceContext::format($context);

            if ($context->traceState !== null && $context->traceState !== '') {
                $metadata['tracestate'] = $context->traceState;
            } else {
                unset($metadata['tracestate']);
            }

            $message = $message->withMetadata($metadata);
        }

        try {
            $id = $this->driver->push($message);
            $duration = (hrtime(true) - $startedAt) / 1_000_000;
            $this->collect($message->queue, $message->jobClass, 'push', $duration, 'ok');

            return $id;
        } catch (Throwable $error) {
            $duration = (hrtime(true) - $startedAt) / 1_000_000;
            $this->collect($message->queue, $message->jobClass, 'push', $duration, 'error');

            throw $error;
        }
    }

    public function reserve(string $queue, int $now, int $visibilityTimeout): ?ReservedJob
    {
        $reserved = $this->driver->reserve($queue, $now, $visibilityTimeout);

        if ($reserved === null) {
            return null;
        }

        $message = $reserved->message;
        $attempts = $reserved->attempts;
        $span = null;
        $key = self::jobKey($message);

        if (isset($this->pending[$key])) {
            $this->finish($message, 'replaced');
        }

        if ($this->tracer !== null) {
            $span = $this->tracer->startSpan(
                'queue.process',
                SpanKind::Consumer,
                $this->reserveParentContext($message),
                [
                    'messaging.system' => 'renesans',
                    'messaging.operation' => 'process',
                    'messaging.destination.name' => $message->queue,
                    'queue.name' => $message->queue,
                    'job.class' => $message->jobClass,
                    'attempt' => $attempts,
                ],
            );
        }

        $this->pending[$key] = [
            'span' => $span,
            'startedAt' => hrtime(true),
            'job' => $message->jobClass,
            'queue' => $message->queue,
            'attempts' => $attempts,
        ];

        $this->recordLag($message->queue, $now, $message->createdAt);

        return $reserved;
    }

    public function ack(QueueMessage $message): void
    {
        try {
            $this->driver->ack($message);
        } catch (Throwable $error) {
            $this->finish($message, 'failed', $error);

            throw $error;
        }

        $this->finish($message, 'done');
    }

    public function release(QueueMessage $message, int $delaySeconds, int $now): void
    {
        try {
            $this->driver->release($message, $delaySeconds, $now);
        } catch (Throwable $error) {
            $this->finish($message, 'failed', $error);

            throw $error;
        }

        $this->finish($message, 'released');
    }

    public function fail(
        QueueMessage $message,
        int $now,
        ?string $errorClass = null,
        ?string $errorMessage = null,
    ): void {
        try {
            $this->driver->fail($message, $now, $errorClass, $errorMessage);
        } catch (Throwable $error) {
            $this->finish($message, 'failed', $error, $errorClass);

            throw $error;
        }

        $this->finish($message, 'dead_letter', null, $errorClass, $errorMessage);
    }

    public function delete(QueueMessage $message): void
    {
        try {
            $this->driver->delete($message);
        } catch (Throwable $error) {
            $this->finish($message, 'failed', $error);

            throw $error;
        }

        $this->finish($message, 'deleted');
    }

    public function renew(QueueMessage $message, int $now, int $visibilityTimeout): int
    {
        if (!$this->driver instanceof QueueLeaseRenewalInterface) {
            throw new QueueException('Wrapped queue driver does not support lease renewal');
        }

        return $this->driver->renew($message, $now, $visibilityTimeout);
    }

    public function size(string $queue): int
    {
        $size = $this->driver->size($queue);

        if ($this->queueSize !== null) {
            try {
                $gauge = $this->queueSizeGauges[$queue] ?? null;

                if ($gauge === null) {
                    $gauge = $this->queueSize->withLabels(['queue' => $queue]);
                    $this->queueSizeGauges[$queue] = $gauge;
                }

                $gauge->set((float) $size);
            } catch (Throwable) {
                // Observability instrumentation must never break the wrapped operation.
            }
        }

        return $size;
    }

    public function clear(string $queue): void
    {
        $this->driver->clear($queue);

        if ($this->queueSize !== null) {
            try {
                $gauge = $this->queueSizeGauges[$queue] ?? null;

                if ($gauge === null) {
                    $gauge = $this->queueSize->withLabels(['queue' => $queue]);
                    $this->queueSizeGauges[$queue] = $gauge;
                }

                $gauge->set(0.0);
            } catch (Throwable) {
                // Observability instrumentation must never break the wrapped operation.
            }
        }
    }

    /**
     * @return list<FailedJob>
     */
    public function failedJobs(string $queue, ?int $limit = null): array
    {
        return $this->driver->failedJobs($queue, $limit);
    }

    public function purgeFailed(string $queue): int
    {
        return $this->driver->purgeFailed($queue);
    }

    public function retryFailed(string $queue, ?string $id = null): int
    {
        if (!$this->driver instanceof FailedJobRetryInterface) {
            throw new QueueException('Queue driver does not support retrying failed jobs');
        }

        return $this->driver->retryFailed($queue, $id);
    }

    private function finish(
        QueueMessage $message,
        string $status,
        ?Throwable $error = null,
        ?string $errorClass = null,
        ?string $errorMessage = null,
    ): void {
        $key = self::jobKey($message);
        $pending = $this->pending[$key] ?? null;

        if ($pending === null) {
            return;
        }

        unset($this->pending[$key]);

        $duration = (hrtime(true) - $pending['startedAt']) / 1_000_000_000;
        $span = $pending['span'];

        if ($span !== null) {
            try {
                $span->setAttributes([
                    'queue.job.status' => $status,
                    'queue.job.attempts' => $pending['attempts'],
                ]);

                if ($errorClass !== null && $errorClass !== '') {
                    $span->setAttribute('queue.job.error_class', $errorClass);
                }

                if ($error !== null) {
                    $span->recordException($error);
                    $span->setStatus(SpanStatus::Error, $error->getMessage());
                } elseif ($status === 'failed' || $status === 'dead_letter') {
                    $span->setStatus(SpanStatus::Error, $errorMessage ?? 'job ' . $status);
                } elseif ($status === 'released') {
                    $span->setStatus(SpanStatus::Error, 'job released for retry');
                } elseif ($status === 'replaced') {
                    $span->setStatus(SpanStatus::Error, 'reservation replaced');
                } else {
                    $span->setStatus(SpanStatus::Ok);
                }
            } finally {
                $span->end();
            }
        }

        $this->recordJob($pending['job'], $pending['queue'], $status, $pending['attempts'], $duration);
        $this->collect($pending['queue'], $pending['job'], 'process', $duration * 1000.0, $status);

        if ($status !== 'done' && $status !== 'deleted' && $this->logger !== null) {
            try {
                $this->logger->warning('Queue job failed', [
                    'queue' => $pending['queue'],
                    'job' => $pending['job'],
                    'attempt' => $pending['attempts'],
                    'status' => $status,
                    'duration' => $duration,
                    'error_class' => $errorClass ?? ($error !== null ? $error::class : null),
                ]);
            } catch (Throwable) {
                // Observability instrumentation must never break the wrapped operation.
            }
        }
    }

    private function collect(
        string $queue,
        string $jobClass,
        string $operation,
        float $durationMs,
        string $status,
    ): void {
        if ($this->collector === null) {
            return;
        }

        try {
            $this->collector->recordQueueOperation($queue, $jobClass, $operation, $durationMs, $status);
        } catch (Throwable) {
            // Observability instrumentation must never break the wrapped operation.
        }
    }

    private function recordJob(
        string $job,
        string $queue,
        string $status,
        int $attempts,
        float $duration,
    ): void {
        if ($this->jobsTotal === null || $this->jobDuration === null || $this->jobsFailedTotal === null) {
            return;
        }

        try {
            $attemptLabel = (string) $attempts;
            $counterKey = $job . "\0" . $queue . "\0" . $status . "\0" . $attemptLabel;
            $counter = $this->jobCounters[$counterKey] ?? null;

            if ($counter === null) {
                $counter = $this->jobsTotal->withLabels([
                    'job' => $job,
                    'queue' => $queue,
                    'status' => $status,
                    'attempt' => $attemptLabel,
                ]);
                $this->jobCounters[$counterKey] = $counter;
            }

            $counter->inc();

            $histogramKey = $job . "\0" . $queue;
            $histogram = $this->durationHistograms[$histogramKey] ?? null;

            if ($histogram === null) {
                $histogram = $this->jobDuration->withLabels([
                    'job' => $job,
                    'queue' => $queue,
                ]);
                $this->durationHistograms[$histogramKey] = $histogram;
            }

            $histogram->observe($duration);

            if ($status !== 'done' && $status !== 'deleted') {
                $failedKey = $job . "\0" . $queue;
                $failedCounter = $this->failedCounters[$failedKey] ?? null;

                if ($failedCounter === null) {
                    $failedCounter = $this->jobsFailedTotal->withLabels([
                        'job' => $job,
                        'queue' => $queue,
                    ]);
                    $this->failedCounters[$failedKey] = $failedCounter;
                }

                $failedCounter->inc();
            }
        } catch (Throwable) {
            // Observability instrumentation must never break the wrapped operation.
        }
    }

    private function recordLag(string $queue, int $now, int $createdAt): void
    {
        if ($this->jobLag === null || $createdAt <= 0 || $now < $createdAt) {
            return;
        }

        try {
            $histogram = $this->lagHistograms[$queue] ?? null;

            if ($histogram === null) {
                $histogram = $this->jobLag->withLabels(['queue' => $queue]);
                $this->lagHistograms[$queue] = $histogram;
            }

            $histogram->observe((float) ($now - $createdAt));
        } catch (Throwable) {
            // Observability instrumentation must never break the wrapped operation.
        }
    }

    private function parentContext(): ?SpanContext
    {
        if ($this->parentContextProvider === null) {
            return null;
        }

        $context = ($this->parentContextProvider)();

        return $context instanceof SpanContext ? $context : null;
    }

    private function reserveParentContext(QueueMessage $message): ?SpanContext
    {
        $provider = $this->parentContext();
        $traceparent = $message->metadata['traceparent'] ?? null;

        if (!is_string($traceparent) || $traceparent === '') {
            return $provider;
        }

        $tracestate = $message->metadata['tracestate'] ?? null;
        $fromMessage = TraceContext::parse(
            $traceparent,
            is_string($tracestate) && $tracestate !== '' ? $tracestate : null,
        );

        if ($fromMessage === null) {
            return $provider;
        }

        if ($provider !== null && self::sameContext($provider, $fromMessage)) {
            return $provider;
        }

        return $fromMessage;
    }

    private static function sameContext(SpanContext $left, SpanContext $right): bool
    {
        return $left->traceId === $right->traceId
            && $left->spanId === $right->spanId
            && $left->traceFlags === $right->traceFlags
            && $left->traceState === $right->traceState;
    }

    private static function jobKey(QueueMessage $message): string
    {
        return $message->queue . "\0" . $message->id;
    }
}
