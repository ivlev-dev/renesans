<?php

declare(strict_types=1);

namespace Renesans\Observability\Dev;

/**
 * Collector hook for profiler-aware instrumentation (SQL, HTTP client, queue, logs).
 *
 * Implementations must never throw from these methods and should be cheap when
 * no request profile is active.
 */
interface ProfilerCollectorInterface
{
    public function recordSql(
        string $sql,
        float $durationMs,
        string $status = 'ok',
        ?string $driver = null,
    ): void;

    public function recordHttpRequest(
        string $method,
        string $url,
        ?int $status,
        float $durationMs,
        string $outcome = 'ok',
    ): void;

    public function recordQueueOperation(
        string $queue,
        string $jobClass,
        string $operation,
        float $durationMs,
        string $status = 'ok',
    ): void;

    /**
     * @param array<string, mixed> $context
     */
    public function recordLog(string $level, string $message, array $context = []): void;
}
