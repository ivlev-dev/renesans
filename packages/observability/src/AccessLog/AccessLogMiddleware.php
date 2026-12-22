<?php

declare(strict_types=1);

namespace Renesans\Observability\AccessLog;

use JsonException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Renesans\Observability\Tracing\Span;
use Renesans\Observability\Tracing\SpanContext;
use Renesans\Observability\Tracing\TraceContext;
use Throwable;

final class AccessLogMiddleware implements MiddlewareInterface
{
    private readonly AccessLogOptions $options;

    private readonly ClientIpResolver $ipResolver;

    /**
     * @var array<string, true>
     */
    private readonly array $excludeSet;

    private readonly bool $logfmt;

    private int $lastTimestampSecond = -1;

    private string $lastTimestampDate = '';

    public function __construct(
        private readonly LoggerInterface $logger,
        ?AccessLogOptions $options = null,
    ) {
        $this->options = $options ?? new AccessLogOptions();
        $this->ipResolver = new ClientIpResolver($this->options->trustedProxies);
        $this->excludeSet = $this->options->excludePaths === []
            ? []
            : array_fill_keys($this->options->excludePaths, true);
        $this->logfmt = $this->options->format === AccessLogFormat::Logfmt;
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $path = $request->getUri()->getPath();

        if ($path === '') {
            $path = '/';
        }

        $routeAttribute = $request->getAttribute('_route');

        if (is_string($routeAttribute)) {
            $routeAttribute = trim($routeAttribute) === '' ? null : $routeAttribute;
        } else {
            $routeAttribute = null;
        }

        if (isset($this->excludeSet[$path]) || ($routeAttribute !== null && isset($this->excludeSet[$routeAttribute]))) {
            return $handler->handle($request);
        }

        $method = strtoupper($request->getMethod());
        $started = hrtime(true);

        try {
            $response = $handler->handle($request);
            $size = $response->getBody()->getSize();
            $bytes = is_int($size) ? $size : null;

            $this->log($request, $method, $path, $response->getStatusCode(), $bytes, $started);

            return $response;
        } catch (Throwable $exception) {
            $this->log($request, $method, $path, 500, null, $started);

            throw $exception;
        }
    }

    private function log(
        ServerRequestInterface $request,
        string $method,
        string $path,
        int $status,
        ?int $bytes,
        int $startedNs,
    ): void {
        $fields = $this->buildFields($request, $method, $path, $status, $bytes, $startedNs);

        try {
            $message = $this->formatFields($fields);
        } catch (JsonException) {
            $message = 'access_log_error';
        }

        try {
            $this->logger->log($this->options->level, $message, $fields);
        } catch (Throwable) {
            // Logging failure must not break HTTP request processing.
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function buildFields(
        ServerRequestInterface $request,
        string $method,
        string $path,
        int $status,
        ?int $bytes,
        int $startedNs,
    ): array {
        $durationMs = round((hrtime(true) - $startedNs) / 1_000_000, 3);
        $context = $this->traceContext($request);
        $requestId = $request->getAttribute('request_id');
        $requestId = is_string($requestId) && $requestId !== '' ? $requestId : null;

        return [
            'timestamp' => $this->formatTimestamp(microtime(true)),
            'method' => $method,
            'path' => $path,
            'status' => $status,
            'duration_ms' => $durationMs,
            'bytes' => $bytes,
            'remote_addr' => ClientIpResolver::remoteAddress($request),
            'client_ip' => $this->ipResolver->resolve($request),
            'request_id' => $requestId,
            'trace_id' => $context?->traceId,
            'span_id' => $context?->spanId,
        ];
    }

    private function traceContext(ServerRequestInterface $request): ?SpanContext
    {
        $span = $request->getAttribute(Span::class);

        if ($span instanceof Span) {
            return $span->getContext();
        }

        $context = $request->getAttribute(SpanContext::class);

        if ($context instanceof SpanContext) {
            return $context;
        }

        $traceparent = $request->getHeaderLine('traceparent');

        if ($traceparent === '') {
            return null;
        }

        $traceState = $request->getHeaderLine('tracestate');

        return TraceContext::parse($traceparent, $traceState !== '' ? $traceState : null);
    }

    /**
     * @param array<string, mixed> $fields
     * @throws JsonException
     */
    private function formatFields(array $fields): string
    {
        if ($this->logfmt) {
            $output = '';
            $first = true;

            foreach ($fields as $key => $value) {
                if (!$first) {
                    $output .= ' ';
                }

                $first = false;

                if ($value === null) {
                    $output .= $key . '=null';
                    continue;
                }

                if (is_string($value)) {
                    if ($value === '' || strpbrk($value, " \t\n\v\f\r\"=") !== false) {
                        $output .= $key . '=' . json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                    } else {
                        $output .= $key . '=' . $value;
                    }

                    continue;
                }

                $output .= $key . '=' . (is_bool($value) ? ($value ? 'true' : 'false') : (string) $value);
            }

            return $output;
        }

        return json_encode(
            $fields,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
    }

    private function formatTimestamp(float $timestamp): string
    {
        $formatted = sprintf('%.6F', $timestamp);
        $dot = strpos($formatted, '.');

        if ($dot === false) {
            $seconds = (int) $timestamp;

            if ($seconds !== $this->lastTimestampSecond) {
                $this->lastTimestampDate = gmdate('Y-m-d\TH:i:s', $seconds);
                $this->lastTimestampSecond = $seconds;
            }

            return $this->lastTimestampDate . '.000000Z';
        }

        $seconds = (int) substr($formatted, 0, $dot);
        $fraction = substr($formatted, $dot + 1);

        if (strlen($fraction) < 6) {
            $fraction = str_pad($fraction, 6, '0');
        }

        if ($seconds !== $this->lastTimestampSecond) {
            $this->lastTimestampDate = gmdate('Y-m-d\TH:i:s', $seconds);
            $this->lastTimestampSecond = $seconds;
        }

        return $this->lastTimestampDate . '.' . $fraction . 'Z';
    }
}
