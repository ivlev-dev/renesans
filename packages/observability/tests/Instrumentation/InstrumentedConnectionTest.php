<?php

declare(strict_types=1);

namespace Renesans\Observability\Tests\Instrumentation;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Database\Result;
use Renesans\Observability\Instrumentation\InstrumentedConnection;
use Renesans\Observability\Metrics\MetricsRegistry;
use Renesans\Observability\Tests\Support\FakeDatabaseConnection;
use Renesans\Observability\Tests\Support\RecordingSpanProcessor;
use Renesans\Observability\Tracing\AlwaysOnSampler;
use Renesans\Observability\Tracing\SpanContext;
use Renesans\Observability\Tracing\SpanKind;
use Renesans\Observability\Tracing\SpanStatus;
use Renesans\Observability\Tracing\TracerProvider;
use RuntimeException;

final class InstrumentedConnectionTest extends TestCase
{
    private function provider(RecordingSpanProcessor $processor): TracerProvider
    {
        return new TracerProvider(new AlwaysOnSampler(), null, [$processor]);
    }

    #[Test]
    public function proxiesQueryAndRecordsMetricsAndSafeSpan(): void
    {
        $inner = new FakeDatabaseConnection('pgsql');
        $registry = new MetricsRegistry();
        $processor = new RecordingSpanProcessor();
        $tracer = $this->provider($processor)->getTracer();
        $connection = new InstrumentedConnection($inner, $registry, $tracer);

        $sql = "SELECT * FROM users -- password\n WHERE email = ? AND password = 's3cr3t' AND age >= 18";
        $result = $connection->query($sql, ['user@example.com']);

        self::assertInstanceOf(Result::class, $result);
        self::assertSame([['sql' => $sql, 'params' => ['user@example.com']]], $inner->queries);
        self::assertSame(1, $result->rowCount());

        $metrics = $registry->render();
        self::assertStringContainsString(
            'db_queries_total{system="postgres",operation="SELECT",status="ok"} 1',
            $metrics,
        );
        self::assertStringContainsString(
            'db_query_duration_seconds_count{system="postgres",operation="SELECT"} 1',
            $metrics,
        );
        self::assertStringContainsString('db_errors_total 0', $metrics);
        self::assertStringNotContainsString('user@example.com', $metrics);
        self::assertStringNotContainsString('s3cr3t', $metrics);

        self::assertCount(1, $processor->spans);
        $span = $processor->spans[0];
        self::assertSame('db.query', $span->getName());
        self::assertSame(SpanKind::Client, $span->getKind());
        self::assertSame('postgres', $span->getAttribute('db.system'));
        self::assertSame('SELECT', $span->getAttribute('db.operation'));
        self::assertSame(SpanStatus::Ok, $span->getStatus());
        self::assertTrue($span->isEnded());

        $statement = $span->getAttribute('db.statement');
        self::assertIsString($statement);
        self::assertStringContainsString('SELECT * FROM users', $statement);
        self::assertStringContainsString('email = ?', $statement);
        self::assertStringNotContainsString('s3cr3t', $statement);
        self::assertStringNotContainsString('18', $statement);
        self::assertStringNotContainsString('user@example.com', $statement);
    }

    #[Test]
    public function proxiesExecuteAndMapsDriverSystems(): void
    {
        $inner = new FakeDatabaseConnection('mysql');
        $registry = new MetricsRegistry();
        $processor = new RecordingSpanProcessor();
        $connection = new InstrumentedConnection($inner, $registry, $this->provider($processor)->getTracer());

        $result = $connection->execute('INSERT INTO orders (id, total) VALUES (?, ?)', [1, 99.5]);

        self::assertSame(2, $result->affectedRows());
        self::assertSame('42', $result->lastInsertId());
        self::assertCount(1, $inner->executes);

        self::assertStringContainsString(
            'db_queries_total{system="mysql",operation="INSERT",status="ok"} 1',
            $registry->render(),
        );
        $span = $processor->spans[0];
        self::assertSame('mysql', $span->getAttribute('db.system'));
        self::assertSame('INSERT', $span->getAttribute('db.operation'));
        self::assertSame('INSERT INTO orders (id, total) VALUES (?, ?)', $span->getAttribute('db.statement'));

        $sqliteInner = new FakeDatabaseConnection('sqlite');
        $sqlite = new InstrumentedConnection($sqliteInner, $registry);
        $sqlite->query('delete from sessions where expired_at < 12345');

        self::assertStringContainsString(
            'db_queries_total{system="sqlite",operation="DELETE",status="ok"} 1',
            $registry->render(),
        );
    }

    #[Test]
    public function recordsErrorMetricsAndSpanAndRethrowsOriginalException(): void
    {
        $inner = new FakeDatabaseConnection('sqlite');
        $error = new RuntimeException('disk I/O error for user@example.com');
        $inner->failQueryWith = $error;
        $registry = new MetricsRegistry();
        $processor = new RecordingSpanProcessor();
        $connection = new InstrumentedConnection($inner, $registry, $this->provider($processor)->getTracer());

        try {
            $connection->query('SELECT * FROM secrets WHERE token = ?', ['super-secret']);
            self::fail('Expected query exception to propagate');
        } catch (RuntimeException $caught) {
            self::assertSame($error, $caught);
        }

        $metrics = $registry->render();
        self::assertStringContainsString(
            'db_queries_total{system="sqlite",operation="SELECT",status="error"} 1',
            $metrics,
        );
        self::assertStringContainsString(
            'db_errors_total{system="sqlite",operation="SELECT"} 1',
            $metrics,
        );
        self::assertStringContainsString(
            'db_query_duration_seconds_count{system="sqlite",operation="SELECT"} 1',
            $metrics,
        );
        self::assertStringNotContainsString('super-secret', $metrics);

        $span = $processor->spans[0];
        self::assertSame(SpanStatus::Error, $span->getStatus());
        self::assertSame($error->getMessage(), $span->getStatusDescription());
        self::assertTrue($span->isEnded());
        $events = $span->getEvents();
        self::assertCount(1, $events);
        self::assertSame('exception', $events[0]->name);
        self::assertSame(RuntimeException::class, $events[0]->attributes['exception.type']);
        self::assertStringNotContainsString('super-secret', (string) $span->getAttribute('db.statement'));
    }

    #[Test]
    public function instrumentsTransactionAndDirectTransactionMethods(): void
    {
        $inner = new FakeDatabaseConnection('pgsql');
        $registry = new MetricsRegistry();
        $processor = new RecordingSpanProcessor();
        $connection = new InstrumentedConnection($inner, $registry, $this->provider($processor)->getTracer());

        $callbackConnection = null;
        $returned = $connection->transaction(function (mixed $connection) use (&$callbackConnection): string {
            $callbackConnection = $connection;
            $connection->execute('UPDATE accounts SET balance = balance - 1 WHERE id = ?', [1]);

            return 'done';
        });

        self::assertSame('done', $returned);
        self::assertSame($connection, $callbackConnection);
        self::assertSame(['transaction', 'begin', 'execute:UPDATE accounts SET balance = balance - 1 WHERE id = ?', 'commit'], $inner->calls);

        $names = array_map(static fn ($span): string => $span->getName(), $processor->spans);
        self::assertSame(['db.query', 'db.query'], $names);
        $operations = array_map(static fn ($span): mixed => $span->getAttribute('db.operation'), $processor->spans);
        self::assertContains('TRANSACTION', $operations);
        self::assertContains('UPDATE', $operations);

        $connection->beginTransaction();
        self::assertTrue($connection->inTransaction());
        $connection->commit();
        self::assertFalse($connection->inTransaction());
        $connection->beginTransaction();
        $connection->rollBack();

        $operations = array_map(static fn ($span): mixed => $span->getAttribute('db.operation'), $processor->spans);
        self::assertContains('BEGIN', $operations);
        self::assertContains('COMMIT', $operations);
        self::assertContains('ROLLBACK', $operations);
        self::assertSame('42', $connection->lastInsertId());
        self::assertSame('pgsql', $connection->getDriverName());
        self::assertFalse($connection->isClosed());
        $connection->close();
        self::assertTrue($connection->isClosed());
        self::assertTrue($inner->isClosed());
    }

    #[Test]
    public function marksFailedTransactionSpanAsErrorAndRethrows(): void
    {
        $inner = new FakeDatabaseConnection('mysql');
        $error = new RuntimeException('deadlock');
        $registry = new MetricsRegistry();
        $processor = new RecordingSpanProcessor();
        $connection = new InstrumentedConnection($inner, $registry, $this->provider($processor)->getTracer());

        try {
            $connection->transaction(static function (mixed $connection) use ($error): never {
                throw $error;
            });
            self::fail('Expected transaction exception to propagate');
        } catch (RuntimeException $caught) {
            self::assertSame($error, $caught);
        }

        $transactionSpan = null;

        foreach ($processor->spans as $span) {
            if ($span->getAttribute('db.operation') === 'TRANSACTION') {
                $transactionSpan = $span;
            }
        }

        self::assertNotNull($transactionSpan);
        self::assertSame(SpanStatus::Error, $transactionSpan->getStatus());
        self::assertSame('deadlock', $transactionSpan->getStatusDescription());
        self::assertStringContainsString(
            'db_queries_total{system="mysql",operation="TRANSACTION",status="error"} 1',
            $registry->render(),
        );
        self::assertStringContainsString(
            'db_errors_total{system="mysql",operation="TRANSACTION"} 1',
            $registry->render(),
        );
    }

    #[Test]
    public function worksWithoutTracerAndMetricsAndPropagatesParentContext(): void
    {
        $inner = new FakeDatabaseConnection('postgresql');
        $plain = new InstrumentedConnection($inner);

        $plain->query('SELECT 1');
        self::assertCount(1, $inner->queries);

        $error = new RuntimeException('failure');
        $inner->failExecuteWith = $error;

        try {
            $plain->execute('DELETE FROM users');
            self::fail('Expected exception');
        } catch (RuntimeException $caught) {
            self::assertSame($error, $caught);
        }

        $parent = new SpanContext(
            '4bf92f3577b34da6a3ce929d0e0e4736',
            '00f067aa0ba902b7',
            SpanContext::TRACE_FLAG_SAMPLED,
            'rojo=1',
        );
        $processor = new RecordingSpanProcessor();
        $connection = new InstrumentedConnection(
            new FakeDatabaseConnection(),
            null,
            $this->provider($processor)->getTracer(),
            static fn (): SpanContext => $parent,
        );
        $connection->query('SELECT 1');

        $span = $processor->spans[0];
        self::assertSame('4bf92f3577b34da6a3ce929d0e0e4736', $span->getContext()->traceId);
        self::assertSame('rojo=1', $span->getContext()->traceState);
        self::assertSame($parent, $span->getParentContext());
    }
}
