<?php

declare(strict_types=1);

namespace Renesans\Observability\Tracing;

use InvalidArgumentException;

final class TraceIdRatioBasedSampler implements SamplerInterface
{
    public function __construct(private readonly float $ratio)
    {
        if (!is_finite($ratio) || $ratio < 0.0 || $ratio > 1.0) {
            throw new InvalidArgumentException('Sampling ratio must be between 0.0 and 1.0');
        }
    }

    public function getRatio(): float
    {
        return $this->ratio;
    }

    public function shouldSample(?SpanContext $parent, string $traceId, string $name): bool
    {
        if ($this->ratio <= 0.0) {
            return false;
        }

        if ($this->ratio >= 1.0) {
            return true;
        }

        if (strlen($traceId) < 8) {
            return false;
        }

        $prefix = substr($traceId, 0, 8);

        if (strspn($prefix, '0123456789abcdef') !== 8) {
            return false;
        }

        $value = (float) hexdec($prefix) / 4294967296.0;

        return $value < $this->ratio;
    }
}
