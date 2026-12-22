<?php

declare(strict_types=1);

namespace Renesans\Observability\Tracing;

use Closure;
use InvalidArgumentException;
use Throwable;

final class TracerProvider
{
    private readonly SamplerInterface $sampler;

    private readonly ClockInterface $clock;

    /**
     * @var list<SpanProcessorInterface>
     */
    private array $processors = [];

    /**
     * @var array<string, Tracer>
     */
    private array $tracers = [];

    /**
     * @var (Closure(): mixed)|null
     */
    private readonly ?Closure $traceIdGenerator;

    /**
     * @var (Closure(): mixed)|null
     */
    private readonly ?Closure $spanIdGenerator;

    /**
     * @param array<array-key, mixed> $processors
     * @param callable|null $traceIdGenerator
     * @param callable|null $spanIdGenerator
     */
    public function __construct(
        ?SamplerInterface $sampler = null,
        ?ClockInterface $clock = null,
        array $processors = [],
        ?callable $traceIdGenerator = null,
        ?callable $spanIdGenerator = null,
    ) {
        $this->sampler = $sampler ?? new AlwaysOnSampler();
        $this->clock = $clock ?? new SystemClock();
        $this->traceIdGenerator = $traceIdGenerator !== null ? Closure::fromCallable($traceIdGenerator) : null;
        $this->spanIdGenerator = $spanIdGenerator !== null ? Closure::fromCallable($spanIdGenerator) : null;

        foreach ($processors as $processor) {
            if (!$processor instanceof SpanProcessorInterface) {
                throw new InvalidArgumentException('All processors must implement ' . SpanProcessorInterface::class);
            }

            $this->processors[] = $processor;
        }
    }

    public function getTracer(string $name = 'renesans', ?string $version = null): Tracer
    {
        $key = $name . "\0" . ($version ?? '');

        if (!isset($this->tracers[$key])) {
            $this->tracers[$key] = new Tracer($this, $name, $version);
        }

        return $this->tracers[$key];
    }

    public function addProcessor(SpanProcessorInterface $processor): self
    {
        $this->processors[] = $processor;

        return $this;
    }

    /**
     * @return list<SpanProcessorInterface>
     */
    public function processors(): array
    {
        return $this->processors;
    }

    public function getSampler(): SamplerInterface
    {
        return $this->sampler;
    }

    public function clock(): ClockInterface
    {
        return $this->clock;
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
        return $this->getTracer()->startSpan($name, $kind, $parent, $attributes);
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
        return $this->getTracer()->inSpan($name, $callback, $kind, $parent, $attributes);
    }

    public function shouldSample(string $traceId, string $name): bool
    {
        return $this->sampler->shouldSample(null, $traceId, $name);
    }

    public function generateTraceId(): string
    {
        if ($this->traceIdGenerator === null) {
            return TraceContext::generateTraceId();
        }

        $traceId = ($this->traceIdGenerator)();

        if (!is_string($traceId) || preg_match('/^[0-9a-f]{32}$/D', $traceId) !== 1 || $traceId === str_repeat('0', 32)) {
            throw new InvalidArgumentException('Trace ID generator must return a non-zero 32-character lowercase hex string');
        }

        return $traceId;
    }

    public function generateSpanId(): string
    {
        if ($this->spanIdGenerator === null) {
            return TraceContext::generateSpanId();
        }

        $spanId = ($this->spanIdGenerator)();

        if (!is_string($spanId) || preg_match('/^[0-9a-f]{16}$/D', $spanId) !== 1 || $spanId === str_repeat('0', 16)) {
            throw new InvalidArgumentException('Span ID generator must return a non-zero 16-character lowercase hex string');
        }

        return $spanId;
    }

    public function notifyEnd(Span $span): void
    {
        if (!$span->isSampled()) {
            return;
        }

        foreach ($this->processors as $processor) {
            try {
                $processor->onEnd($span);
            } catch (Throwable) {
                // Processor failure must not break instrumentation.
            }
        }
    }

    public function forceFlush(): bool
    {
        $success = true;

        foreach ($this->processors as $processor) {
            try {
                if (!$processor->forceFlush()) {
                    $success = false;
                }
            } catch (Throwable) {
                $success = false;
            }
        }

        return $success;
    }

    public function shutdown(): void
    {
        foreach ($this->processors as $processor) {
            try {
                $processor->shutdown();
            } catch (Throwable) {
                // Processor shutdown failure must not break application shutdown.
            }
        }
    }
}
