<?php

declare(strict_types=1);

namespace Renesans\Observability\Tracing;

final class AlwaysOnSampler implements SamplerInterface
{
    public function shouldSample(?SpanContext $parent, string $traceId, string $name): bool
    {
        return true;
    }
}
