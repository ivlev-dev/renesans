<?php

declare(strict_types=1);

namespace Renesans\Observability\Otlp;

use InvalidArgumentException;
use Renesans\Observability\Tracing\Span;
use Renesans\Observability\Tracing\SpanProcessorInterface;
use Throwable;

final class OtlpSpanExporter implements SpanProcessorInterface
{
    /**
     * @var list<Span>
     */
    private array $buffer = [];

    private int $dropped = 0;

    public function __construct(
        private readonly OtlpExporter $exporter,
        private readonly int $batchSize = 64,
        private readonly int $maxQueueSize = 2048,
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
            $this->flush();
        }
    }

    public function flush(): bool
    {
        if ($this->buffer === []) {
            return true;
        }

        $spans = $this->buffer;
        $this->buffer = [];

        try {
            return $this->exporter->export($spans);
        } catch (Throwable) {
            return false;
        }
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
