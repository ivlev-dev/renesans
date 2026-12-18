<?php

declare(strict_types=1);

namespace Renesans\Observability\Metrics\Internal;

final class HistogramState
{
    /**
     * @var list<string>|null
     */
    public ?array $labelNames = null;

    /**
     * @var array<string, array{labels: array<string, string>, sum: float, count: int, buckets: array<int, int>, rendered: string}>
     */
    public array $series = [];
}
