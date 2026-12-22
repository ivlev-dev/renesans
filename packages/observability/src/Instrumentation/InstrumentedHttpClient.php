<?php

declare(strict_types=1);

namespace Renesans\Observability\Instrumentation;

use Closure;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;
use Renesans\Observability\Dev\ProfilerCollectorInterface;
use Renesans\Observability\Metrics\Counter;
use Renesans\Observability\Metrics\Histogram;
use Renesans\Observability\Metrics\MetricsRegistry;
use Renesans\Observability\Tracing\SpanContext;
use Renesans\Observability\Tracing\SpanKind;
use Renesans\Observability\Tracing\SpanStatus;
use Renesans\Observability\Tracing\TraceContextPropagator;
use Renesans\Observability\Tracing\Tracer;
use Throwable;

final class InstrumentedHttpClient implements ClientInterface
{
    private readonly TraceContextPropagator $propagator;

    /**
     * @var (Closure(): ?SpanContext)|null
     */
    private readonly ?Closure $parentContextProvider;

    private readonly ?Counter $requestsTotal;

    private readonly ?Histogram $requestDuration;

    private readonly ?Counter $errorsTotal;

    /**
     * @var array<string, Counter>
     */
    private array $requestCounters = [];

    /**
     * @var array<string, Histogram>
     */
    private array $durationHistograms = [];

    /**
     * @var array<string, Counter>
     */
    private array $errorCounters = [];

    public function __construct(
        private readonly ClientInterface $client,
        ?MetricsRegistry $metrics = null,
        private readonly ?Tracer $tracer = null,
        ?TraceContextPropagator $propagator = null,
        ?callable $parentContextProvider = null,
        private readonly ?ProfilerCollectorInterface $collector = null,
    ) {
        $this->propagator = $propagator ?? new TraceContextPropagator();
        $this->parentContextProvider = $parentContextProvider === null
            ? null
            : Closure::fromCallable($parentContextProvider);
        $this->requestsTotal = $metrics?->counter(
            'http_client_requests_total',
            'Total number of HTTP client requests',
        );
        $this->requestDuration = $metrics?->histogram(
            'http_client_request_duration_seconds',
            'HTTP client request duration in seconds',
        );
        $this->errorsTotal = $metrics?->counter(
            'http_client_errors_total',
            'Total number of HTTP client errors',
        );
    }

    public function getClient(): ClientInterface
    {
        return $this->client;
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $method = strtoupper(trim($request->getMethod()));

        if ($method === '') {
            $method = 'UNKNOWN';
        }

        $uri = $request->getUri();
        $safeUrl = self::safeUrl($uri);

        if ($this->tracer === null && $this->collector === null) {
            return $this->client->sendRequest($request);
        }

        if ($this->tracer === null) {
            $startedAt = hrtime(true);

            try {
                $response = $this->client->sendRequest($request);
                $duration = (hrtime(true) - $startedAt) / 1_000_000_000;
                $this->collect($method, $safeUrl, $response->getStatusCode(), $duration, 'ok');

                return $response;
            } catch (Throwable $error) {
                $duration = (hrtime(true) - $startedAt) / 1_000_000_000;
                $this->collect($method, $safeUrl, null, $duration, 'error');

                throw $error;
            }
        }

        $host = strtolower($uri->getHost());

        if ($host === '') {
            $host = 'unknown';
        }

        $span = $this->tracer->startSpan(
            'HTTP ' . $method,
            SpanKind::Client,
            $this->parentContext(),
            [
                'http.method' => $method,
                'http.url' => $safeUrl,
                'http.host' => $host,
            ],
        );

        $outgoing = $this->injectTraceContext($request, $span->getContext());
        $startedAt = hrtime(true);

        try {
            $response = $this->client->sendRequest($outgoing);
            $duration = (hrtime(true) - $startedAt) / 1_000_000_000;
            $status = $response->getStatusCode();

            $span->setAttribute('http.status_code', $status);

            if ($status >= 500) {
                $span->setStatus(SpanStatus::Error, 'HTTP ' . $status);
            } else {
                $span->setStatus(SpanStatus::Ok);
            }

            $this->recordMetrics($method, $host, (string) $status, $duration, false);
            $this->collect($method, $safeUrl, $status, $duration, 'ok');
            $span->end();

            return $response;
        } catch (Throwable $error) {
            $duration = (hrtime(true) - $startedAt) / 1_000_000_000;

            $span->recordException($error);
            $span->setStatus(SpanStatus::Error, $error->getMessage());
            $this->recordMetrics($method, $host, 'error', $duration, true);
            $this->collect($method, $safeUrl, null, $duration, 'error');
            $span->end();

            throw $error;
        }
    }

    private function collect(
        string $method,
        string $url,
        ?int $status,
        float $durationSeconds,
        string $outcome,
    ): void {
        if ($this->collector === null) {
            return;
        }

        try {
            $this->collector->recordHttpRequest(
                $method,
                $url,
                $status,
                $durationSeconds * 1000.0,
                $outcome,
            );
        } catch (Throwable) {
            // Observability instrumentation must never break the wrapped operation.
        }
    }

    private function injectTraceContext(RequestInterface $request, SpanContext $context): RequestInterface
    {
        $headers = [];

        foreach ($request->getHeaders() as $name => $values) {
            $headers[$name] = implode(', ', $values);
        }

        $injected = $this->propagator->inject($headers, $context);
        $outgoing = $request->withoutHeader('traceparent')->withoutHeader('tracestate');
        $traceparent = $injected['traceparent'] ?? null;

        if (is_string($traceparent) && $traceparent !== '') {
            $outgoing = $outgoing->withHeader('traceparent', $traceparent);
        }

        $traceState = $injected['tracestate'] ?? null;

        if (is_string($traceState) && $traceState !== '') {
            $outgoing = $outgoing->withHeader('tracestate', $traceState);
        }

        return $outgoing;
    }

    private function parentContext(): ?SpanContext
    {
        if ($this->parentContextProvider === null) {
            return null;
        }

        $context = ($this->parentContextProvider)();

        return $context instanceof SpanContext ? $context : null;
    }

    private function recordMetrics(
        string $method,
        string $host,
        string $status,
        float $duration,
        bool $isError,
    ): void {
        if ($this->requestsTotal === null || $this->requestDuration === null || $this->errorsTotal === null) {
            return;
        }

        try {
            $counterKey = $method . "\0" . $host . "\0" . $status;
            $counter = $this->requestCounters[$counterKey] ?? null;

            if ($counter === null) {
                $counter = $this->requestsTotal->withLabels([
                    'method' => $method,
                    'host' => $host,
                    'status' => $status,
                ]);
                $this->requestCounters[$counterKey] = $counter;
            }

            $counter->inc();

            $histogramKey = $method . "\0" . $host;
            $histogram = $this->durationHistograms[$histogramKey] ?? null;

            if ($histogram === null) {
                $histogram = $this->requestDuration->withLabels([
                    'method' => $method,
                    'host' => $host,
                ]);
                $this->durationHistograms[$histogramKey] = $histogram;
            }

            $histogram->observe($duration);

            if ($isError) {
                $errorCounter = $this->errorCounters[$histogramKey] ?? null;

                if ($errorCounter === null) {
                    $errorCounter = $this->errorsTotal->withLabels([
                        'method' => $method,
                        'host' => $host,
                    ]);
                    $this->errorCounters[$histogramKey] = $errorCounter;
                }

                $errorCounter->inc();
            }
        } catch (Throwable) {
            // Observability instrumentation must never break the wrapped operation.
        }
    }

    private static function safeUrl(UriInterface $uri): string
    {
        $scheme = $uri->getScheme();
        $host = $uri->getHost();
        $port = $uri->getPort();
        $path = $uri->getPath();

        if ($scheme === '' && $host === '') {
            return $path === '' ? '/' : $path;
        }

        $url = ($scheme !== '' ? $scheme . '://' : '//') . $host;

        if ($port !== null) {
            $url .= ':' . $port;
        }

        return $url . ($path === '' ? '' : $path);
    }
}
