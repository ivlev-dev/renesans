<?php

declare(strict_types=1);

namespace Renesans\Observability\Metrics\Internal;

final class CounterState
{
    /**
     * @var list<string>|null
     */
    public ?array $labelNames = null;

    /**
     * @var array<string, array{labels: array<string, string>, value: float, rendered: string}>
     */
    public array $series = [];
}
