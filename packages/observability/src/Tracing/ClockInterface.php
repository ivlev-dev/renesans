<?php

declare(strict_types=1);

namespace Renesans\Observability\Tracing;

interface ClockInterface
{
    public function now(): float;
}
