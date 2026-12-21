<?php

declare(strict_types=1);

namespace Renesans\Observability\Dev;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Observability\Dev\Internal\ProfileRedactor;
use Renesans\Observability\Tracing\Span;
use Renesans\Observability\Tracing\SpanContext;
use Renesans\Observability\Tracing\TraceContext;
use Throwable;

/**
 * Collects a RequestProfile for each request and injects a compact debug
 * toolbar into HTML responses when the profiler is enabled in debug mode.
 *
 * In production (debug=false or enabled=false) the middleware is a no-op.
 * JSON, streaming and compressed responses only receive X-Debug-Token /
 * X-Request-Id headers; their bodies are never modified.
 */
final class ProfilerMiddleware implements MiddlewareInterface
{
    private readonly ProfilerOptions $options;

    private readonly DebugToolbarRenderer $toolbarRenderer;

    public function __construct(
        private readonly Profiler $profiler,
        ProfilerOptions|bool|null $options = null,
    ) {
        if ($options === null) {
            $this->options = new ProfilerOptions();
        } elseif (is_bool($options)) {
            $this->options = new ProfilerOptions(debug: $options);
        } else {
            $this->options = $options;
        }

        $this->toolbarRenderer = new DebugToolbarRenderer(
            $this->options->cspNonce,
            $this->options->maxToolbarBodyBytes,
        );
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (!$this->options->isActive()) {
            return $handler->handle($request);
        }

        $path = $request->getUri()->getPath();

        if ($path === '') {
            $path = '/';
        }

        if ($path === '/_profiler' || str_starts_with($path, '/_profiler/')) {
            return $handler->handle($request);
        }

        $builder = $this->profiler->beginProfile($request->getMethod(), $path);
        $builder->requestId = self::firstString(
            $request->getAttribute('request_id'),
            $request->getHeaderLine('X-Request-Id'),
        );
        $builder->traceId = self::traceId($request);
        $builder->middleware = $this->resolveMiddlewareNames($request);
        $builder->route = self::stringAttribute($request, '_route');
        $builder->controller = $this->resolveHandler($request, ['_controller', 'controller']);
        $builder->handler = $this->resolveHandler($request, ['_handler', 'handler']);

        try {
            $response = $handler->handle($request);
        } catch (Throwable $error) {
            $builder->requestId ??= $builder->token;
            $builder->config = ProfileRedactor::maskConfig($this->options->config);
            $this->profiler->recordLog('error', $error->getMessage(), ['exception' => $error::class]);
            $this->profiler->finishProfile($builder, 500);

            throw $error;
        }

        $status = $response->getStatusCode();
        $responseRequestId = trim($response->getHeaderLine('X-Request-Id'));
        $requestId = $responseRequestId !== '' ? $responseRequestId : ($builder->requestId ?? $builder->token);
        $builder->requestId = $requestId;
        $builder->config = ProfileRedactor::maskConfig($this->options->config);

        $profile = $this->profiler->finishProfile($builder, $status);

        $response = $response
            ->withHeader('X-Debug-Token', $profile->token)
            ->withHeader('X-Request-Id', $requestId);

        if ($this->options->toolbar && $this->shouldInjectToolbar($request, $response)) {
            $response = $this->toolbarRenderer->inject($response, $profile);
        }

        return $response;
    }

    /**
     * @return list<string>
     */
    private function resolveMiddlewareNames(ServerRequestInterface $request): array
    {
        $names = $this->options->middleware;
        $attribute = $request->getAttribute('_middleware');

        if (is_array($attribute)) {
            foreach ($attribute as $item) {
                if (is_string($item) && trim($item) !== '') {
                    $names[] = trim($item);
                }
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * @param list<string> $attributes
     */
    private function resolveHandler(ServerRequestInterface $request, array $attributes): ?string
    {
        foreach ($attributes as $attribute) {
            $value = $request->getAttribute($attribute);

            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }

            if (is_array($value) && count($value) === 2) {
                $first = $value[0] ?? null;
                $second = $value[1] ?? null;

                if ((is_string($first) || is_object($first)) && is_string($second)) {
                    $class = is_object($first) ? $first::class : $first;

                    return $class . '::' . $second;
                }
            }

            if (is_object($value)) {
                return $value::class;
            }
        }

        return null;
    }

    private function shouldInjectToolbar(ServerRequestInterface $request, ResponseInterface $response): bool
    {
        if (strtoupper($request->getMethod()) === 'HEAD') {
            return false;
        }

        $status = $response->getStatusCode();

        if (($status >= 100 && $status < 200) || $status === 204 || $status === 304) {
            return false;
        }

        $contentType = strtolower($response->getHeaderLine('Content-Type'));

        return str_contains($contentType, 'text/html');
    }

    private static function traceId(ServerRequestInterface $request): ?string
    {
        $span = $request->getAttribute(Span::class);

        if ($span instanceof Span) {
            return $span->getContext()->traceId;
        }

        $context = $request->getAttribute(SpanContext::class);

        if ($context instanceof SpanContext) {
            return $context->traceId;
        }

        $attribute = $request->getAttribute('trace_id');

        if (is_string($attribute) && $attribute !== '') {
            return $attribute;
        }

        $traceparent = $request->getHeaderLine('traceparent');

        if ($traceparent === '') {
            return null;
        }

        $parsed = TraceContext::parse($traceparent, $request->getHeaderLine('tracestate') ?: null);

        return $parsed?->traceId;
    }

    private static function stringAttribute(ServerRequestInterface $request, string $name): ?string
    {
        $value = $request->getAttribute($name);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private static function firstString(mixed ...$values): ?string
    {
        foreach ($values as $value) {
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return null;
    }

}
