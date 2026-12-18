<?php

declare(strict_types=1);

namespace Renesans\Observability\Tests\Support;

use Renesans\Observability\Tracing\Span;
use Renesans\Observability\Tracing\SpanProcessorInterface;
use Throwable;

final class RecordingSpanProcessor implements SpanProcessorInterface
{
    /**
     * @var list<Span>
     */
    public array $spans = [];

    public int $flushCalls = 0;

    public int $shutdownCalls = 0;

    public bool $forceFlushResult = true;

    public ?Throwable $throwOnEnd = null;

    public function onEnd(Span $span): void
    {
        if ($this->throwOnEnd !== null) {
            throw $this->throwOnEnd;
        }

        $this->spans[] = $span;
    }

    public function forceFlush(): bool
    {
        $this->flushCalls++;

        return $this->forceFlushResult;
    }

    public function shutdown(): void
    {
        $this->shutdownCalls++;
    }
}
