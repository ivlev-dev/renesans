<?php

declare(strict_types=1);

namespace Renesans\Observability\Dev;

/**
 * Immutable snapshot of a single profiled HTTP request.
 */
final readonly class RequestProfile
{
    /**
     * @param list<string> $middleware
     * @param list<array{sql: string, duration_ms: float, status: string, driver: string|null}> $sqlQueries
     * @param list<array{method: string, url: string, status: int|null, duration_ms: float, outcome: string}> $httpRequests
     * @param list<array{queue: string, job: string, operation: string, duration_ms: float, status: string}> $queueOperations
     * @param list<array{level: string, message: string, context: array<string, mixed>}> $logs
     * @param array<string, mixed> $config
     * @param list<array{name: string, at_ms: float, duration_ms: float|null, details: array<string, mixed>}> $timeline
     */
    public function __construct(
        public string $token,
        public string $method,
        public string $path,
        public int $status,
        public float $startedAt,
        public float $finishedAt,
        public float $durationMs,
        public int $memoryPeakBytes,
        public ?string $route,
        public ?string $handler,
        public ?string $controller,
        public ?string $requestId,
        public ?string $traceId,
        public array $middleware,
        public array $sqlQueries,
        public float $sqlDurationMs,
        public array $httpRequests,
        public float $httpDurationMs,
        public array $queueOperations,
        public float $queueDurationMs,
        public array $logs,
        public array $config,
        public array $timeline,
    ) {
    }

    public function sqlCount(): int
    {
        return count($this->sqlQueries);
    }

    public function httpCount(): int
    {
        return count($this->httpRequests);
    }

    public function queueCount(): int
    {
        return count($this->queueOperations);
    }

    public function errorLogCount(): int
    {
        $count = 0;

        foreach ($this->logs as $log) {
            if (in_array($log['level'], ['error', 'critical', 'alert', 'emergency'], true)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'token' => $this->token,
            'method' => $this->method,
            'path' => $this->path,
            'status' => $this->status,
            'started_at' => $this->startedAt,
            'finished_at' => $this->finishedAt,
            'duration_ms' => round($this->durationMs, 3),
            'memory_peak_bytes' => $this->memoryPeakBytes,
            'route' => $this->route,
            'handler' => $this->handler,
            'controller' => $this->controller,
            'request_id' => $this->requestId,
            'trace_id' => $this->traceId,
            'middleware' => $this->middleware,
            'sql' => [
                'count' => count($this->sqlQueries),
                'duration_ms' => round($this->sqlDurationMs, 3),
                'queries' => $this->sqlQueries,
            ],
            'http' => [
                'count' => count($this->httpRequests),
                'duration_ms' => round($this->httpDurationMs, 3),
                'requests' => $this->httpRequests,
            ],
            'queue' => [
                'count' => count($this->queueOperations),
                'duration_ms' => round($this->queueDurationMs, 3),
                'operations' => $this->queueOperations,
            ],
            'logs' => $this->logs,
            'config' => $this->config,
            'timeline' => $this->timeline,
        ];
    }
}
