<?php

declare(strict_types=1);

namespace Renesans\Observability\Metrics;

interface MetricInterface
{
    public function name(): string;

    public function render(): string;

    public function reset(): void;
}
