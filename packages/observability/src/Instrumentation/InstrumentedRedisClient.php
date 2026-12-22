<?php

declare(strict_types=1);

namespace Renesans\Observability\Instrumentation;

use Closure;
use Renesans\Observability\Metrics\Counter;
use Renesans\Observability\Metrics\Histogram;
use Renesans\Observability\Metrics\MetricsRegistry;
use Renesans\Observability\Tracing\SpanContext;
use Renesans\Observability\Tracing\SpanKind;
use Renesans\Observability\Tracing\SpanStatus;
use Renesans\Observability\Tracing\Tracer;
use Renesans\Redis\RedisClient;
use Throwable;

final class InstrumentedRedisClient
{
    /**
     * @var (Closure(): ?SpanContext)|null
     */
    private readonly ?Closure $parentContextProvider;

    private readonly ?Counter $commandsTotal;

    private readonly ?Histogram $commandDuration;

    private readonly ?Counter $errorsTotal;

    /**
     * @var array<string, Counter>
     */
    private array $commandCounters = [];

    /**
     * @var array<string, Histogram>
     */
    private array $durationHistograms = [];

    /**
     * @var array<string, Counter>
     */
    private array $errorCounters = [];

    public function __construct(
        private readonly RedisClient $client,
        ?MetricsRegistry $metrics = null,
        private readonly ?Tracer $tracer = null,
        ?callable $parentContextProvider = null,
    ) {
        $this->parentContextProvider = $parentContextProvider === null
            ? null
            : Closure::fromCallable($parentContextProvider);
        $this->commandsTotal = $metrics?->counter('redis_commands_total', 'Total number of Redis commands');
        $this->commandDuration = $metrics?->histogram(
            'redis_command_duration_seconds',
            'Redis command duration in seconds',
        );
        $this->errorsTotal = $metrics?->counter('redis_errors_total', 'Total number of Redis errors');

        if ($this->commandsTotal !== null || $this->tracer !== null) {
            $this->client->setCommandWrapper($this->handleCommand(...));
        }
    }

    public function client(): RedisClient
    {
        return $this->client;
    }

    public function detach(): void
    {
        $this->client->setCommandWrapper(null);
    }

    /**
     * @param callable(): mixed $operation
     */
    public function handleCommand(string $command, callable $operation): mixed
    {
        $normalized = self::normalizeCommand($command);
        $span = null;

        if ($this->tracer !== null) {
            $attributes = [
                'db.system' => 'redis',
                'db.operation' => $normalized,
            ];
            $database = $this->client->getPool()->getOptions()->database;

            if ($database >= 0) {
                $attributes['db.redis.database'] = $database;
            }

            $span = $this->tracer->startSpan(
                'redis.command',
                SpanKind::Client,
                $this->parentContext(),
                $attributes,
            );
        }

        $startedAt = hrtime(true);

        try {
            $result = $operation();
            $durationSeconds = (hrtime(true) - $startedAt) / 1_000_000_000;

            $this->recordMetrics($normalized, 'ok', $durationSeconds, false);

            if ($span !== null) {
                $span->setStatus(SpanStatus::Ok);
                $span->end();
            }

            return $result;
        } catch (Throwable $error) {
            $durationSeconds = (hrtime(true) - $startedAt) / 1_000_000_000;

            $this->recordMetrics($normalized, 'error', $durationSeconds, true);

            if ($span !== null) {
                $span->recordException($error);
                $span->setStatus(SpanStatus::Error, $error->getMessage());
                $span->end();
            }

            throw $error;
        }
    }

    private function parentContext(): ?SpanContext
    {
        if ($this->parentContextProvider === null) {
            return null;
        }

        $context = ($this->parentContextProvider)();

        return $context instanceof SpanContext ? $context : null;
    }

    private function recordMetrics(string $command, string $status, float $duration, bool $isError): void
    {
        if ($this->commandsTotal === null || $this->commandDuration === null || $this->errorsTotal === null) {
            return;
        }

        try {
            $counterKey = $command . "\0" . $status;
            $counter = $this->commandCounters[$counterKey] ?? null;

            if ($counter === null) {
                $counter = $this->commandsTotal->withLabels([
                    'command' => $command,
                    'status' => $status,
                ]);
                $this->commandCounters[$counterKey] = $counter;
            }

            $counter->inc();

            $histogram = $this->durationHistograms[$command] ?? null;

            if ($histogram === null) {
                $histogram = $this->commandDuration->withLabels(['command' => $command]);
                $this->durationHistograms[$command] = $histogram;
            }

            $histogram->observe($duration);

            if ($isError) {
                $errorCounter = $this->errorCounters[$command] ?? null;

                if ($errorCounter === null) {
                    $errorCounter = $this->errorsTotal->withLabels(['command' => $command]);
                    $this->errorCounters[$command] = $errorCounter;
                }

                $errorCounter->inc();
            }
        } catch (Throwable) {
            // Observability instrumentation must never break the wrapped operation.
        }
    }

    private static function normalizeCommand(string $command): string
    {
        $normalized = preg_replace('/[^A-Z0-9_.:-]/', '', strtoupper(trim($command))) ?? '';

        if ($normalized === '') {
            return 'UNKNOWN';
        }

        return substr($normalized, 0, 64);
    }
}
