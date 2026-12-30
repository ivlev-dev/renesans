<?php

declare(strict_types=1);

namespace Renesans\Observability\Otlp;

use InvalidArgumentException;
use Renesans\Coroutine\Coroutine;
use Renesans\Observability\Tracing\Span;
use Renesans\Observability\Tracing\SpanProcessorInterface;
use Throwable;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\delay;

final class OtlpSpanExporter implements SpanProcessorInterface
{
    /**
     * @var list<Span>
     */
    private array $buffer = [];

    private int $dropped = 0;

    private int $consecutiveFailures = 0;

    private float $nextRetryAt = 0.0;

    private bool $backgroundScheduled = false;

    public function __construct(
        private readonly OtlpExporter $exporter,
        private readonly int $batchSize = 64,
        private readonly int $maxQueueSize = 2048,
        private readonly int $maxRetries = 3,
        private readonly float $retryBaseDelaySeconds = 0.05,
    ) {
        if ($batchSize < 1) {
            throw new InvalidArgumentException('Batch size must be at least 1');
        }

        if ($maxQueueSize < 1) {
            throw new InvalidArgumentException('Max queue size must be at least 1');
        }

        if ($maxQueueSize < $batchSize) {
            throw new InvalidArgumentException('Max queue size must be greater than or equal to batch size');
        }

        if ($maxRetries < 1) {
            throw new InvalidArgumentException('Max retries must be at least 1');
        }

        if (!is_finite($retryBaseDelaySeconds) || $retryBaseDelaySeconds <= 0.0) {
            throw new InvalidArgumentException('Retry base delay must be a positive finite number');
        }
    }

    public function onEnd(Span $span): void
    {
        if (!$span->isSampled()) {
            return;
        }

        if (count($this->buffer) >= $this->maxQueueSize) {
            $this->dropped++;

            return;
        }

        $this->buffer[] = $span;

        if (count($this->buffer) >= $this->batchSize) {
            if (Coroutine::getCurrent() !== null) {
                $this->scheduleBackgroundFlush(max(0.0, $this->nextRetryAt - microtime(true)));
            } elseif (microtime(true) >= $this->nextRetryAt) {
                $this->flush();
            }
        }
    }

    public function flush(): bool
    {
        if ($this->buffer === []) {
            return true;
        }

        $spans = $this->buffer;
        $this->buffer = [];
        $success = false;

        try {
            $success = $this->exporter->export($spans);
        } catch (Throwable) {
            $success = false;
        }

        if ($success) {
            $this->consecutiveFailures = 0;
            $this->nextRetryAt = 0.0;

            return true;
        }

        $this->consecutiveFailures++;
        $combined = array_merge($spans, $this->buffer);
        $overflow = count($combined) - $this->maxQueueSize;

        if ($overflow > 0) {
            $this->dropped += $overflow;
            $combined = array_slice($combined, 0, $this->maxQueueSize);
        }

        if ($this->consecutiveFailures > $this->maxRetries) {
            $this->dropped += count($combined);
            $this->buffer = [];
            $this->consecutiveFailures = 0;
            $this->nextRetryAt = 0.0;

            return false;
        }

        $this->buffer = $combined;
        $delaySeconds = min(5.0, $this->retryBaseDelaySeconds * (2 ** ($this->consecutiveFailures - 1)));
        $this->nextRetryAt = microtime(true) + $delaySeconds;

        if (Coroutine::getCurrent() !== null) {
            $this->scheduleBackgroundFlush($delaySeconds);
        }

        return false;
    }

    private function scheduleBackgroundFlush(float $delaySeconds): void
    {
        if ($this->backgroundScheduled || Coroutine::getCurrent() === null) {
            return;
        }

        $this->backgroundScheduled = true;

        $future = async(function () use ($delaySeconds): void {
            try {
                if ($delaySeconds > 0.0) {
                    delay($delaySeconds);
                }

                $this->backgroundScheduled = false;
                $this->flush();
            } catch (Throwable) {
                $this->backgroundScheduled = false;
            }
        });

        $future->catch(static fn (mixed $error): null => null);
    }

    public function forceFlush(): bool
    {
        return $this->flush();
    }

    public function shutdown(): void
    {
        $this->flush();
    }

    public function getBufferedCount(): int
    {
        return count($this->buffer);
    }

    public function getDroppedCount(): int
    {
        return $this->dropped;
    }

    public function getExporter(): OtlpExporter
    {
        return $this->exporter;
    }

    public function getBatchSize(): int
    {
        return $this->batchSize;
    }
}
