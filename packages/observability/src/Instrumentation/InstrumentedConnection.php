<?php

declare(strict_types=1);

namespace Renesans\Observability\Instrumentation;

use Closure;
use Renesans\Database\ConnectionInterface;
use Renesans\Database\Result;
use Renesans\Observability\Dev\ProfilerCollectorInterface;
use Renesans\Observability\Instrumentation\Internal\SqlNormalizer;
use Renesans\Observability\Metrics\Counter;
use Renesans\Observability\Metrics\Histogram;
use Renesans\Observability\Metrics\MetricsRegistry;
use Renesans\Observability\Tracing\Span;
use Renesans\Observability\Tracing\SpanContext;
use Renesans\Observability\Tracing\SpanKind;
use Renesans\Observability\Tracing\SpanStatus;
use Renesans\Observability\Tracing\Tracer;
use Throwable;

final class InstrumentedConnection implements ConnectionInterface
{
    /**
     * @var (Closure(): ?SpanContext)|null
     */
    private readonly ?Closure $parentContextProvider;

    private readonly ?Counter $queriesTotal;

    private readonly ?Histogram $queryDuration;

    private readonly ?Counter $errorsTotal;

    /**
     * @var array<string, Counter>
     */
    private array $queryCounters = [];

    /**
     * @var array<string, Histogram>
     */
    private array $queryHistograms = [];

    /**
     * @var array<string, Counter>
     */
    private array $errorCounters = [];

    public function __construct(
        private readonly ConnectionInterface $connection,
        ?MetricsRegistry $metrics = null,
        private readonly ?Tracer $tracer = null,
        ?callable $parentContextProvider = null,
        private readonly ?ProfilerCollectorInterface $collector = null,
    ) {
        $this->parentContextProvider = $parentContextProvider === null
            ? null
            : Closure::fromCallable($parentContextProvider);
        $this->queriesTotal = $metrics?->counter('db_queries_total', 'Total number of database queries');
        $this->queryDuration = $metrics?->histogram(
            'db_query_duration_seconds',
            'Database query duration in seconds',
        );
        $this->errorsTotal = $metrics?->counter('db_errors_total', 'Total number of database errors');
    }

    public function query(string $sql, array $params = []): Result
    {
        return $this->executeOperation(
            SqlNormalizer::operation($sql),
            SqlNormalizer::normalize($sql),
            fn (): Result => $this->connection->query($sql, $params),
        );
    }

    public function execute(string $sql, array $params = []): Result
    {
        return $this->executeOperation(
            SqlNormalizer::operation($sql),
            SqlNormalizer::normalize($sql),
            fn (): Result => $this->connection->execute($sql, $params),
        );
    }

    public function transaction(callable $callback): mixed
    {
        return $this->executeOperation(
            'TRANSACTION',
            null,
            function () use ($callback): mixed {
                return $this->connection->transaction(function (mixed $connection = null) use ($callback): mixed {
                    unset($connection);

                    return $callback($this);
                });
            },
        );
    }

    public function beginTransaction(): void
    {
        $this->executeOperation('BEGIN', null, function (): void {
            $this->connection->beginTransaction();
        });
    }

    public function commit(): void
    {
        $this->executeOperation('COMMIT', null, function (): void {
            $this->connection->commit();
        });
    }

    public function rollBack(): void
    {
        $this->executeOperation('ROLLBACK', null, function (): void {
            $this->connection->rollBack();
        });
    }

    public function inTransaction(): bool
    {
        return $this->connection->inTransaction();
    }

    public function lastInsertId(): ?string
    {
        return $this->connection->lastInsertId();
    }

    public function isClosed(): bool
    {
        return $this->connection->isClosed();
    }

    public function close(): void
    {
        $this->connection->close();
    }

    public function getDriverName(): string
    {
        return $this->connection->getDriverName();
    }

    /**
     * @template T
     * @param callable(): T $operationCallback
     * @return T
     */
    private function executeOperation(string $operation, ?string $statement, callable $operationCallback): mixed
    {
        $system = self::system($this->connection->getDriverName());
        $span = null;

        if ($this->tracer !== null) {
            $attributes = [
                'db.system' => $system,
                'db.operation' => $operation,
            ];

            if ($statement !== null) {
                $attributes['db.statement'] = $statement;
            }

            $span = $this->tracer->startSpan(
                'db.query',
                SpanKind::Client,
                $this->parentContext(),
                $attributes,
            );
        }

        $startedAt = hrtime(true);

        try {
            $result = $operationCallback();
            $duration = (hrtime(true) - $startedAt) / 1_000_000_000;

            $this->recordMetrics($system, $operation, 'ok', $duration);
            $this->collect($statement ?? $operation, $duration, 'ok', $system);

            if ($span !== null) {
                $span->setStatus(SpanStatus::Ok);
                $span->end();
            }

            return $result;
        } catch (Throwable $error) {
            $duration = (hrtime(true) - $startedAt) / 1_000_000_000;

            $this->recordMetrics($system, $operation, 'error', $duration);
            $this->collect($statement ?? $operation, $duration, 'error', $system);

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

    private function collect(string $statement, float $durationSeconds, string $status, string $system): void
    {
        if ($this->collector === null) {
            return;
        }

        try {
            $this->collector->recordSql($statement, $durationSeconds * 1000.0, $status, $system);
        } catch (Throwable) {
            // Observability instrumentation must never break the wrapped operation.
        }
    }

    private function recordMetrics(string $system, string $operation, string $status, float $duration): void
    {
        if ($this->queriesTotal === null || $this->queryDuration === null || $this->errorsTotal === null) {
            return;
        }

        try {
            $counterKey = $system . "\0" . $operation . "\0" . $status;
            $counter = $this->queryCounters[$counterKey] ?? null;

            if ($counter === null) {
                $counter = $this->queriesTotal->withLabels([
                    'system' => $system,
                    'operation' => $operation,
                    'status' => $status,
                ]);
                $this->queryCounters[$counterKey] = $counter;
            }

            $counter->inc();

            $histogramKey = $system . "\0" . $operation;
            $histogram = $this->queryHistograms[$histogramKey] ?? null;

            if ($histogram === null) {
                $histogram = $this->queryDuration->withLabels([
                    'system' => $system,
                    'operation' => $operation,
                ]);
                $this->queryHistograms[$histogramKey] = $histogram;
            }

            $histogram->observe($duration);

            if ($status === 'error') {
                $errorKey = $system . "\0" . $operation;
                $errorCounter = $this->errorCounters[$errorKey] ?? null;

                if ($errorCounter === null) {
                    $errorCounter = $this->errorsTotal->withLabels([
                        'system' => $system,
                        'operation' => $operation,
                    ]);
                    $this->errorCounters[$errorKey] = $errorCounter;
                }

                $errorCounter->inc();
            }
        } catch (Throwable) {
            // Observability instrumentation must never break the wrapped operation.
        }
    }

    private static function system(string $driver): string
    {
        $normalized = strtolower(trim($driver));

        return match ($normalized) {
            'pgsql', 'postgres', 'postgresql' => 'postgres',
            'mysql', 'mariadb' => 'mysql',
            'sqlite', 'sqlite3' => 'sqlite',
            '' => 'unknown',
            default => preg_replace('/[^a-z0-9_]/', '', $normalized) ?: 'unknown',
        };
    }
}
