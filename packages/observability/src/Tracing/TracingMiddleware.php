<?php

declare(strict_types=1);

namespace Renesans\Observability\Tracing;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;

final class TracingMiddleware implements MiddlewareInterface
{
    private readonly TraceContextPropagator $propagator;

    public function __construct(
        private readonly Tracer $tracer,
        ?TraceContextPropagator $propagator = null,
        private readonly bool $injectResponseHeader = true,
    ) {
        $this->propagator = $propagator ?? new TraceContextPropagator();
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $parent = $this->propagator->extract($request);
        $method = strtoupper($request->getMethod());
        $routeAttribute = $request->getAttribute('_route');

        $uri = $request->getUri();
        $path = $uri->getPath();

        if ($path === '') {
            $path = '/';
        }

        if (is_string($routeAttribute) && trim($routeAttribute) !== '') {
            $route = $routeAttribute;
        } else {
            $route = $path;
        }

        $span = $this->tracer->startSpan(
            $method . ' ' . $route,
            SpanKind::Server,
            $parent,
            [
                'http.method' => $method,
                'http.url' => self::safeUrl($uri),
                'http.route' => $route,
            ],
        );
        $context = $span->getContext();

        if ($request instanceof \Renesans\Http\Message\ServerRequest) {
            $request = $request->withAddedAttributes([
                Span::class => $span,
                SpanContext::class => $context,
            ]);
        } else {
            $request = $request
                ->withAttribute(Span::class, $span)
                ->withAttribute(SpanContext::class, $context);
        }

        try {
            $response = $handler->handle($request);
            $status = $response->getStatusCode();
            $span->setAttribute('http.status_code', $status);

            if ($status >= 500) {
                $span->setStatus(SpanStatus::Error, 'HTTP ' . $status);
            }

            if ($this->injectResponseHeader && $span->isSampled()) {
                $response = $response->withHeader('traceparent', TraceContext::format($context));

                if ($context->traceState !== null && $context->traceState !== '') {
                    $response = $response->withHeader('tracestate', $context->traceState);
                }
            }

            return $response;
        } catch (Throwable $exception) {
            $span->recordException($exception);
            $span->setStatus(SpanStatus::Error, $exception->getMessage());

            throw $exception;
        } finally {
            $span->end();
        }
    }

    private static function safeUrl(\Psr\Http\Message\UriInterface $uri): string
    {
        $path = $uri->getPath();

        if ($path === '') {
            $path = '/';
        }

        $scheme = $uri->getScheme();
        $host = $uri->getHost();

        if ($scheme === '' || $host === '') {
            return $path;
        }

        $port = $uri->getPort();

        return $scheme . '://' . $host . ($port !== null ? ':' . $port : '') . $path;
    }
}
