<?php

declare(strict_types=1);

namespace Renesans\Observability\Tracing;

interface SpanProcessorInterface
{
    public function onEnd(Span $span): void;

    public function forceFlush(): bool;

    public function shutdown(): void;
}
