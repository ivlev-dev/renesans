<?php

declare(strict_types=1);

namespace Renesans\Observability\Tracing;

use Closure;
use Throwable;

final class Tracer
{
    private readonly ClockInterface $clock;

    /**
     * @var Closure(Span): void
     */
    private readonly Closure $onEnd;

    public function __construct(
        private readonly TracerProvider $provider,
        private readonly string $name = 'renesans',
        private readonly ?string $version = null,
    ) {
        $this->clock = $provider->clock();
        $this->onEnd = $provider->notifyEnd(...);
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getVersion(): ?string
    {
        return $this->version;
    }

    public function getProvider(): TracerProvider
    {
        return $this->provider;
    }

    /**
     * @param array<string, string|int|float|bool> $attributes
     */
    public function startSpan(
        string $name,
        SpanKind $kind = SpanKind::Internal,
        ?SpanContext $parent = null,
        array $attributes = [],
    ): Span {
        $traceId = $parent !== null ? $parent->traceId : $this->provider->generateTraceId();
        $spanId = $this->provider->generateSpanId();
        $sampled = $parent !== null ? $parent->isSampled() : $this->provider->shouldSample($traceId, $name);
        $context = new SpanContext(
            $traceId,
            $spanId,
            $sampled ? SpanContext::TRACE_FLAG_SAMPLED : 0,
            $parent?->traceState,
        );

        return new Span(
            $name,
            $kind,
            $context,
            $parent,
            $this->clock->now(),
            $this->onEnd,
            $this->clock,
            $attributes,
        );
    }

    /**
     * @param callable(Span): mixed $callback
     * @param array<string, string|int|float|bool> $attributes
     */
    public function inSpan(
        string $name,
        callable $callback,
        SpanKind $kind = SpanKind::Internal,
        ?SpanContext $parent = null,
        array $attributes = [],
    ): mixed {
        $span = $this->startSpan($name, $kind, $parent, $attributes);

        try {
            return $callback($span);
        } catch (Throwable $exception) {
            $span->recordException($exception);

            throw $exception;
        } finally {
            $span->end();
        }
    }
}
