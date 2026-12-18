<?php

declare(strict_types=1);

namespace Renesans\Observability\Tracing;

use InvalidArgumentException;

final readonly class SpanContext
{
    public const TRACE_FLAG_SAMPLED = 0x01;

    private const ZERO_TRACE_ID = '00000000000000000000000000000000';

    private const ZERO_SPAN_ID = '0000000000000000';

    public function __construct(
        public string $traceId,
        public string $spanId,
        public int $traceFlags = 0,
        public ?string $traceState = null,
    ) {
        if (strlen($traceId) !== 32 || strspn($traceId, '0123456789abcdef') !== 32 || $traceId === self::ZERO_TRACE_ID) {
            throw new InvalidArgumentException('Trace ID must be a non-zero 32-character lowercase hex string');
        }

        if (strlen($spanId) !== 16 || strspn($spanId, '0123456789abcdef') !== 16 || $spanId === self::ZERO_SPAN_ID) {
            throw new InvalidArgumentException('Span ID must be a non-zero 16-character lowercase hex string');
        }

        if ($traceFlags < 0 || $traceFlags > 255) {
            throw new InvalidArgumentException('Trace flags must be between 0 and 255');
        }

        if ($traceState !== null && !TraceContext::isValidTraceState($traceState)) {
            throw new InvalidArgumentException('Invalid trace state');
        }
    }

    public static function generate(bool $sampled = true, ?string $traceState = null): self
    {
        return new self(
            TraceContext::generateTraceId(),
            TraceContext::generateSpanId(),
            $sampled ? self::TRACE_FLAG_SAMPLED : 0,
            $traceState,
        );
    }

    public function isSampled(): bool
    {
        return ($this->traceFlags & self::TRACE_FLAG_SAMPLED) === self::TRACE_FLAG_SAMPLED;
    }

    public function withTraceFlags(int $traceFlags): self
    {
        return new self($this->traceId, $this->spanId, $traceFlags, $this->traceState);
    }

    public function withSampled(bool $sampled = true): self
    {
        $flags = $sampled
            ? ($this->traceFlags | self::TRACE_FLAG_SAMPLED)
            : ($this->traceFlags & ~self::TRACE_FLAG_SAMPLED);

        return $this->withTraceFlags($flags);
    }

    public function withTraceState(?string $traceState): self
    {
        return new self($this->traceId, $this->spanId, $this->traceFlags, $traceState);
    }

    public function traceparent(): string
    {
        return TraceContext::format($this);
    }
}
