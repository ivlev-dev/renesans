<?php

declare(strict_types=1);

namespace Renesans\Observability\Tracing;

final readonly class SpanEvent
{
    /**
     * @param array<string, string|int|float|bool> $attributes
     */
    public function __construct(
        public string $name,
        public float $timestamp,
        public array $attributes = [],
    ) {
    }
}
