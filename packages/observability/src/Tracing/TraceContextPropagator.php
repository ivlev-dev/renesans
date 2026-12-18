<?php

declare(strict_types=1);

namespace Renesans\Observability\Tracing;

use Psr\Http\Message\ServerRequestInterface;

final class TraceContextPropagator
{
    public function extract(ServerRequestInterface $request): ?SpanContext
    {
        $traceparent = $request->getHeaderLine('traceparent');

        if ($traceparent === '') {
            return null;
        }

        $traceState = $request->getHeaderLine('tracestate');

        return TraceContext::parse($traceparent, $traceState !== '' ? $traceState : null);
    }

    /**
     * @param array<string, string> $headers
     */
    public function extractFromHeaders(array $headers): ?SpanContext
    {
        $normalized = [];

        foreach ($headers as $name => $value) {
            $normalized[strtolower($name)] = $value;
        }

        $traceparent = $normalized['traceparent'] ?? '';

        if ($traceparent === '') {
            return null;
        }

        $traceState = $normalized['tracestate'] ?? null;

        return TraceContext::parse($traceparent, $traceState !== null && $traceState !== '' ? $traceState : null);
    }

    /**
     * @param array<string, string> $headers
     * @return array<string, string>
     */
    public function inject(array $headers, SpanContext $context): array
    {
        $filtered = [];

        foreach ($headers as $name => $value) {
            $lower = strtolower($name);

            if ($lower === 'traceparent' || $lower === 'tracestate') {
                continue;
            }

            $filtered[$name] = $value;
        }

        $filtered['traceparent'] = TraceContext::format($context);

        if ($context->traceState !== null && $context->traceState !== '') {
            $filtered['tracestate'] = $context->traceState;
        }

        return $filtered;
    }
}
