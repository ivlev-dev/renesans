<?php

declare(strict_types=1);

namespace Renesans\Observability\Metrics;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\Observability\Metrics\Internal\BoundedLabelSet;

final class MetricsMiddleware implements MiddlewareInterface
{
    private const array ALLOWED_METHODS = [
        'GET' => true,
        'HEAD' => true,
        'POST' => true,
        'PUT' => true,
        'PATCH' => true,
        'DELETE' => true,
        'OPTIONS' => true,
        'TRACE' => true,
        'CONNECT' => true,
    ];

    private const int MAX_HANDLES = 4096;

    private readonly MetricsMiddlewareOptions $options;

    private readonly Counter $requests;

    private readonly Histogram $duration;

    private readonly BoundedLabelSet $routeLabels;

    /**
     * @var array<string, Counter>
     */
    private array $requestHandles = [];

    /**
     * @var array<string, Histogram>
     */
    private array $durationHandles = [];

    public function __construct(
        MetricsRegistry $registry,
        ?MetricsMiddlewareOptions $options = null,
    ) {
        $this->options = $options ?? new MetricsMiddlewareOptions();
        $this->requests = $registry->counter('http_requests_total', 'Total number of HTTP requests');
        $this->duration = $registry->histogram(
            'http_request_duration_seconds',
            'HTTP request duration in seconds',
        );
        $this->routeLabels = new BoundedLabelSet(
            $this->options->maxRouteCardinality,
            $this->options->overflowRoute,
            $this->options->maxRouteLength,
        );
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

        if ($this->options->isExcluded($path, $routeAttribute)) {
            return $handler->handle($request);
        }

        $method = strtoupper(trim($request->getMethod()));
        $method = isset(self::ALLOWED_METHODS[$method]) ? $method : 'OTHER';
        $route = $routeAttribute ?? $this->options->normalizePath($path) ?? $this->options->unmatchedRoute;
        $route = $this->routeLabels->label($route);
        $started = hrtime(true);
        $status = 500;

        try {
            $response = $handler->handle($request);
            $status = $response->getStatusCode();

            return $response;
        } finally {
            $durationSeconds = (hrtime(true) - $started) / 1_000_000_000;
            $statusLabel = (string) $status;

            $counterKey = $method . "\0" . $route . "\0" . $statusLabel;
            $counter = $this->requestHandles[$counterKey] ?? null;

            if ($counter === null) {
                if (count($this->requestHandles) >= self::MAX_HANDLES) {
                    $this->requestHandles = [];
                }

                $counter = $this->requests->withLabels([
                    'method' => $method,
                    'route' => $route,
                    'status' => $statusLabel,
                ]);
                $this->requestHandles[$counterKey] = $counter;
            }

            $counter->inc();

            $durationKey = $method . "\0" . $route;
            $histogram = $this->durationHandles[$durationKey] ?? null;

            if ($histogram === null) {
                if (count($this->durationHandles) >= self::MAX_HANDLES) {
                    $this->durationHandles = [];
                }

                $histogram = $this->duration->withLabels([
                    'method' => $method,
                    'route' => $route,
                ]);
                $this->durationHandles[$durationKey] = $histogram;
            }

            $histogram->observe($durationSeconds);
        }
    }
}
