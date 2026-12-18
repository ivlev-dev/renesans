<?php

declare(strict_types=1);

namespace Renesans\Observability\Tracing;

interface SamplerInterface
{
    public function shouldSample(?SpanContext $parent, string $traceId, string $name): bool;
}
