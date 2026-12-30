<?php

declare(strict_types=1);

namespace Renesans\Observability\Dev\Internal;

/**
 * Mutable accumulator used while a request is being profiled.
 *
 * @internal
 */
final class ProfileBuilder
{
    /**
     * @var list<string>
     */
    public array $middleware = [];

    /**
     * @var list<array{sql: string, duration_ms: float, status: string, driver: string|null}>
     */
    public array $sqlQueries = [];

    public float $sqlDurationMs = 0.0;

    /**
     * @var list<array{method: string, url: string, status: int|null, duration_ms: float, outcome: string}>
     */
    public array $httpRequests = [];

    public float $httpDurationMs = 0.0;

    /**
     * @var list<array{queue: string, job: string, operation: string, duration_ms: float, status: string}>
     */
    public array $queueOperations = [];

    public float $queueDurationMs = 0.0;

    /**
     * @var list<array{level: string, message: string, context: array<string, mixed>}>
     */
    public array $logs = [];

    /**
     * @var array<string, mixed>
     */
    public array $config = [];

    /**
     * @var list<array{name: string, at_ms: float, duration_ms: float|null, details: array<string, mixed>}>
     */
    public array $timeline = [];

    public ?string $route = null;

    public ?string $handler = null;

    public ?string $controller = null;

    public ?string $requestId = null;

    public ?string $traceId = null;

    public function __construct(
        public readonly string $token,
        public readonly string $method,
        public readonly string $path,
        public readonly float $startedAt,
        public readonly int $startHrtime,
        private readonly int $maxSectionEntries,
    ) {
    }

    public function elapsedMs(): float
    {
        return (hrtime(true) - $this->startHrtime) / 1_000_000;
    }

    /**
     * @param array<string, mixed> $details
     */
    public function addTimeline(string $name, ?float $durationMs = null, array $details = []): void
    {
        if (count($this->timeline) >= $this->maxSectionEntries) {
            return;
        }

        $this->timeline[] = [
            'name' => $name,
            'at_ms' => round($this->elapsedMs(), 3),
            'duration_ms' => $durationMs !== null ? round($durationMs, 3) : null,
            'details' => $details,
        ];
    }

    public function addSql(string $sql, float $durationMs, string $status, ?string $driver): void
    {
        if (count($this->sqlQueries) >= $this->maxSectionEntries) {
            return;
        }

        $durationMs = max(0.0, $durationMs);
        $entry = [
            'sql' => ProfileRedactor::truncate($sql),
            'duration_ms' => round($durationMs, 3),
            'status' => $status,
            'driver' => $driver,
        ];
        $this->sqlQueries[] = $entry;
        $this->sqlDurationMs += $durationMs;
        $this->addTimeline('sql', $durationMs, ['status' => $status]);
    }

    public function addHttpRequest(
        string $method,
        string $url,
        ?int $status,
        float $durationMs,
        string $outcome,
    ): void {
        if (count($this->httpRequests) >= $this->maxSectionEntries) {
            return;
        }

        $durationMs = max(0.0, $durationMs);
        $this->httpRequests[] = [
            'method' => $method,
            'url' => ProfileRedactor::truncate($url),
            'status' => $status,
            'duration_ms' => round($durationMs, 3),
            'outcome' => $outcome,
        ];
        $this->httpDurationMs += $durationMs;
        $this->addTimeline('http', $durationMs, ['method' => $method, 'status' => $status]);
    }

    public function addQueueOperation(
        string $queue,
        string $jobClass,
        string $operation,
        float $durationMs,
        string $status,
    ): void {
        if (count($this->queueOperations) >= $this->maxSectionEntries) {
            return;
        }

        $durationMs = max(0.0, $durationMs);
        $this->queueOperations[] = [
            'queue' => $queue,
            'job' => $jobClass,
            'operation' => $operation,
            'duration_ms' => round($durationMs, 3),
            'status' => $status,
        ];
        $this->queueDurationMs += $durationMs;
        $this->addTimeline('queue', $durationMs, ['operation' => $operation, 'status' => $status]);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function addLog(string $level, string $message, array $context): void
    {
        if (count($this->logs) >= $this->maxSectionEntries) {
            return;
        }

        $this->logs[] = [
            'level' => strtolower($level),
            'message' => ProfileRedactor::truncate(ProfileRedactor::redactString($message)),
            'context' => ProfileRedactor::maskContext($context),
        ];
        $this->addTimeline('log', null, ['level' => strtolower($level)]);
    }
}
