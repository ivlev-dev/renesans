<?php

declare(strict_types=1);

namespace Renesans\Observability\Dev;

use Closure;
use Fiber;
use Renesans\Observability\Dev\Internal\ProfileBuilder;
use Renesans\Observability\Dev\Internal\ProfileRedactor;
use Throwable;

/**
 * Collects request profiles and exposes collector hooks used by instrumentation.
 *
 * Active profiles are tracked per Fiber (or in the main execution context), so
 * concurrent coroutine-based requests do not mix their collected SQL/HTTP data.
 */
final class Profiler implements ProfilerCollectorInterface
{
    private readonly ProfileStoreInterface $store;

    /**
     * @var (Closure(): float)
     */
    private readonly Closure $clock;

    /**
     * @var array<int, list<ProfileBuilder>>
     */
    private array $active = [];

    public function __construct(
        ?ProfileStoreInterface $store = null,
        private readonly int $maxSectionEntries = 100,
        ?callable $clock = null,
    ) {
        if ($this->maxSectionEntries < 1) {
            throw new \InvalidArgumentException('Profiler maxSectionEntries must be at least 1');
        }

        $this->store = $store ?? new InMemoryProfileStore();
        $this->clock = $clock === null
            ? static fn (): float => microtime(true)
            : ($clock instanceof Closure ? $clock : Closure::fromCallable($clock));
    }

    public function getStore(): ProfileStoreInterface
    {
        return $this->store;
    }

    public function getProfile(string $token): ?RequestProfile
    {
        return $this->store->get($token);
    }

    public function clear(): void
    {
        $this->store->clear();
    }

    /**
     * @internal Used by ProfilerMiddleware.
     */
    public function beginProfile(string $method, string $path): ProfileBuilder
    {
        $builder = new ProfileBuilder(
            bin2hex(random_bytes(16)),
            strtoupper($method),
            ProfileRedactor::truncate(ProfileRedactor::redactString($path)),
            ($this->clock)(),
            hrtime(true),
            $this->maxSectionEntries,
        );
        $builder->addTimeline('request.start');

        $key = self::contextKey();
        $this->active[$key][] = $builder;

        return $builder;
    }

    /**
     * @internal Used by ProfilerMiddleware.
     */
    public function finishProfile(ProfileBuilder $builder, int $status): RequestProfile
    {
        $this->removeActive($builder);

        $finishedAt = ($this->clock)();
        $durationMs = max(0.0, (hrtime(true) - $builder->startHrtime) / 1_000_000);
        $builder->addTimeline('request.end', $durationMs);

        $profile = new RequestProfile(
            token: $builder->token,
            method: $builder->method,
            path: $builder->path,
            status: $status,
            startedAt: $builder->startedAt,
            finishedAt: $finishedAt,
            durationMs: $durationMs,
            memoryPeakBytes: memory_get_peak_usage(true),
            route: $builder->route,
            handler: $builder->handler,
            controller: $builder->controller,
            requestId: $builder->requestId,
            traceId: $builder->traceId,
            middleware: $builder->middleware,
            sqlQueries: $builder->sqlQueries,
            sqlDurationMs: $builder->sqlDurationMs,
            httpRequests: $builder->httpRequests,
            httpDurationMs: $builder->httpDurationMs,
            queueOperations: $builder->queueOperations,
            queueDurationMs: $builder->queueDurationMs,
            logs: $builder->logs,
            config: $builder->config,
            timeline: $builder->timeline,
        );

        try {
            $this->store->save($profile);
        } catch (Throwable) {
            // Profiler collection is best-effort; it must never break the profiled operation.
        }

        return $profile;
    }

    public function recordSql(
        string $sql,
        float $durationMs,
        string $status = 'ok',
        ?string $driver = null,
    ): void {
        $builder = $this->currentBuilder();

        if ($builder === null) {
            return;
        }

        try {
            $builder->addSql($sql, $durationMs, $status, $driver);
        } catch (Throwable) {
            // Profiler collection is best-effort; it must never break the profiled operation.
        }
    }

    public function recordHttpRequest(
        string $method,
        string $url,
        ?int $status,
        float $durationMs,
        string $outcome = 'ok',
    ): void {
        $builder = $this->currentBuilder();

        if ($builder === null) {
            return;
        }

        try {
            $builder->addHttpRequest(
                strtoupper($method),
                ProfileRedactor::sanitizeUrl($url),
                $status,
                $durationMs,
                $outcome,
            );
        } catch (Throwable) {
            // Profiler collection is best-effort; it must never break the profiled operation.
        }
    }

    public function recordQueueOperation(
        string $queue,
        string $jobClass,
        string $operation,
        float $durationMs,
        string $status = 'ok',
    ): void {
        $builder = $this->currentBuilder();

        if ($builder === null) {
            return;
        }

        try {
            $builder->addQueueOperation($queue, $jobClass, $operation, $durationMs, $status);
        } catch (Throwable) {
            // Profiler collection is best-effort; it must never break the profiled operation.
        }
    }

    /**
     * @param array<string, mixed> $context
     */
    public function recordLog(string $level, string $message, array $context = []): void
    {
        $builder = $this->currentBuilder();

        if ($builder === null) {
            return;
        }

        try {
            $builder->addLog($level, $message, $context);
        } catch (Throwable) {
            // Profiler collection is best-effort; it must never break the profiled operation.
        }
    }

    /**
     * @param array<string, mixed> $details
     */
    public function recordEvent(string $name, float $durationMs = 0.0, array $details = []): void
    {
        $builder = $this->currentBuilder();

        if ($builder === null) {
            return;
        }

        try {
            $builder->addTimeline($name, $durationMs, ProfileRedactor::maskContext($details));
        } catch (Throwable) {
            // Profiler collection is best-effort; it must never break the profiled operation.
        }
    }

    private function currentBuilder(): ?ProfileBuilder
    {
        $stack = $this->active[self::contextKey()] ?? [];

        if ($stack === []) {
            return null;
        }

        return $stack[count($stack) - 1];
    }

    private function removeActive(ProfileBuilder $builder): void
    {
        $key = self::contextKey();
        $stack = $this->active[$key] ?? [];
        $index = null;

        foreach ($stack as $position => $candidate) {
            if ($candidate === $builder) {
                $index = $position;
                break;
            }
        }

        if ($index === null) {
            return;
        }

        array_splice($stack, $index, 1);

        if ($stack === []) {
            unset($this->active[$key]);
        } else {
            $this->active[$key] = $stack;
        }
    }

    private static function contextKey(): int
    {
        $fiber = Fiber::getCurrent();

        return $fiber === null ? 0 : spl_object_id($fiber);
    }
}
