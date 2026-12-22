<?php

declare(strict_types=1);

namespace Renesans\Observability\Tests\Instrumentation;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\EventLoop\Loop;
use Renesans\Observability\Instrumentation\InstrumentedRedisClient;
use Renesans\Observability\Metrics\MetricsRegistry;
use Renesans\Observability\Tests\Support\RecordingSpanProcessor;
use Renesans\Observability\Tracing\AlwaysOnSampler;
use Renesans\Observability\Tracing\SpanContext;
use Renesans\Observability\Tracing\SpanKind;
use Renesans\Observability\Tracing\SpanStatus;
use Renesans\Observability\Tracing\TracerProvider;
use Renesans\Redis\Exception\CoroutineRequiredException;
use Renesans\Redis\RedisClient;
use Renesans\Redis\RedisOptions;
use RuntimeException;
use Throwable;

final class InstrumentedRedisClientTest extends TestCase
{
    protected function tearDown(): void
    {
        Loop::reset();
    }

    private function provider(RecordingSpanProcessor $processor): TracerProvider
    {
        return new TracerProvider(new AlwaysOnSampler(), null, [$processor]);
    }

    private function redisClient(int $database = 2): RedisClient
    {
        return new RedisClient(new RedisOptions(
            host: '127.0.0.1',
            port: 1,
            database: $database,
            connectTimeout: 0.01,
            commandTimeout: 0.01,
        ));
    }

    #[Test]
    public function recordsCommandMetricsAndSpanWithoutArguments(): void
    {
        $client = $this->redisClient(3);
        $registry = new MetricsRegistry();
        $processor = new RecordingSpanProcessor();
        $parent = new SpanContext(
            '4bf92f3577b34da6a3ce929d0e0e4736',
            '00f067aa0ba902b7',
            SpanContext::TRACE_FLAG_SAMPLED,
            'rojo=1',
        );
        $instrumented = new InstrumentedRedisClient(
            $client,
            $registry,
            $this->provider($processor)->getTracer(),
            static fn (): SpanContext => $parent,
        );
        self::assertSame($client, $instrumented->client());

        $result = $instrumented->handleCommand(' get ', static fn (): string => 'value');

        self::assertSame('value', $result);
        $metrics = $registry->render();
        self::assertStringContainsString('redis_commands_total{command="GET",status="ok"} 1', $metrics);
        self::assertStringContainsString('redis_command_duration_seconds_count{command="GET"} 1', $metrics);
        self::assertStringContainsString('redis_errors_total 0', $metrics);

        self::assertCount(1, $processor->spans);
        $span = $processor->spans[0];
        self::assertSame('redis.command', $span->getName());
        self::assertSame(SpanKind::Client, $span->getKind());
        self::assertSame('redis', $span->getAttribute('db.system'));
        self::assertSame('GET', $span->getAttribute('db.operation'));
        self::assertSame(3, $span->getAttribute('db.redis.database'));
        self::assertSame('4bf92f3577b34da6a3ce929d0e0e4736', $span->getContext()->traceId);
        self::assertSame($parent, $span->getParentContext());
        self::assertSame(SpanStatus::Ok, $span->getStatus());
        self::assertTrue($span->isEnded());
    }

    #[Test]
    public function recordsErrorsAndRethrowsWithoutLeakingCommandArguments(): void
    {
        $client = $this->redisClient();
        $registry = new MetricsRegistry();
        $processor = new RecordingSpanProcessor();
        $instrumented = new InstrumentedRedisClient($client, $registry, $this->provider($processor)->getTracer());
        $error = new RuntimeException('redis failure');

        try {
            $instrumented->handleCommand('SET', static function () use ($error): never {
                throw $error;
            });
            self::fail('Expected exception to propagate');
        } catch (RuntimeException $caught) {
            self::assertSame($error, $caught);
        }

        $metrics = $registry->render();
        self::assertStringContainsString('redis_commands_total{command="SET",status="error"} 1', $metrics);
        self::assertStringContainsString('redis_errors_total{command="SET"} 1', $metrics);
        self::assertStringContainsString('redis_command_duration_seconds_count{command="SET"} 1', $metrics);

        $span = $processor->spans[0];
        self::assertSame(SpanStatus::Error, $span->getStatus());
        self::assertSame('redis failure', $span->getStatusDescription());
        self::assertCount(1, $span->getEvents());
        self::assertSame('exception', $span->getEvents()[0]->name);
        self::assertSame('SET', $span->getAttribute('db.operation'));
        self::assertNull($span->getAttribute('db.statement'));
        self::assertTrue($span->isEnded());
    }

    #[Test]
    public function attachesProductionWrapperToRedisClientAndDetachesCleanly(): void
    {
        $client = $this->redisClient();
        $registry = new MetricsRegistry();
        $processor = new RecordingSpanProcessor();
        $instrumented = new InstrumentedRedisClient($client, $registry, $this->provider($processor)->getTracer());

        try {
            $client->get('secret-key');
            self::fail('Expected CoroutineRequiredException outside coroutine');
        } catch (CoroutineRequiredException) {
            self::addToAssertionCount(1);
        }

        $metrics = $registry->render();
        self::assertStringContainsString('redis_commands_total{command="GET",status="error"} 1', $metrics);
        self::assertStringContainsString('redis_errors_total{command="GET"} 1', $metrics);
        self::assertStringNotContainsString('secret-key', $metrics);
        self::assertCount(1, $processor->spans);
        self::assertSame('GET', $processor->spans[0]->getAttribute('db.operation'));
        self::assertStringNotContainsString(
            'secret-key',
            json_encode($processor->spans[0]->getAttributes(), JSON_THROW_ON_ERROR),
        );

        $instrumented->detach();

        try {
            $client->get('secret-key');
            self::fail('Expected CoroutineRequiredException outside coroutine');
        } catch (CoroutineRequiredException) {
            self::addToAssertionCount(1);
        }

        self::assertStringContainsString('redis_commands_total{command="GET",status="error"} 1', $registry->render());
        self::assertCount(1, $processor->spans);
    }

    #[Test]
    public function wrapsPipelineAndMultiWithoutChangingTheirFailureMode(): void
    {
        $client = $this->redisClient();
        $registry = new MetricsRegistry();
        $instrumented = new InstrumentedRedisClient($client, $registry);

        foreach (
            [
                'PIPELINE' => static fn (): array => $client->pipeline([['GET', 'key']]),
                'MULTI' => static fn (): array => $client->multi(static function (): void {
                }),
            ] as $command => $call
        ) {
            try {
                $call();
                self::fail('Expected CoroutineRequiredException outside coroutine for ' . $command);
            } catch (CoroutineRequiredException) {
                self::addToAssertionCount(1);
            }
        }

        $metrics = $registry->render();
        self::assertStringContainsString('redis_commands_total{command="PIPELINE",status="error"} 1', $metrics);
        self::assertStringContainsString('redis_commands_total{command="MULTI",status="error"} 1', $metrics);
        self::assertStringContainsString('redis_errors_total{command="PIPELINE"} 1', $metrics);
        self::assertStringContainsString('redis_errors_total{command="MULTI"} 1', $metrics);
        $instrumented->detach();
    }

    #[Test]
    public function redisClientCommandWrapperHookIsOptionalAndPreservesErrors(): void
    {
        $client = $this->redisClient();
        $seen = [];
        $client->setCommandWrapper(static function (string $command, callable $operation) use (&$seen): mixed {
            $seen[] = 'before:' . $command;

            try {
                return $operation();
            } catch (Throwable $error) {
                $seen[] = 'error:' . $command;

                throw $error;
            }
        });

        try {
            $client->command('PING');
            self::fail('Expected CoroutineRequiredException outside coroutine');
        } catch (CoroutineRequiredException) {
            self::addToAssertionCount(1);
        }

        self::assertSame(['before:PING', 'error:PING'], $seen);

        $client->setCommandWrapper(null);

        try {
            $client->command('PING');
            self::fail('Expected CoroutineRequiredException outside coroutine');
        } catch (CoroutineRequiredException) {
            self::addToAssertionCount(1);
        }

        self::assertSame(['before:PING', 'error:PING'], $seen);
    }

    #[Test]
    public function worksWithoutTracerAndMetrics(): void
    {
        $client = $this->redisClient();
        $instrumented = new InstrumentedRedisClient($client);

        self::assertSame('OK', $instrumented->handleCommand('SET', static fn (): string => 'OK'));

        $error = new RuntimeException('failure');

        try {
            $instrumented->handleCommand('GET', static function () use ($error): never {
                throw $error;
            });
            self::fail('Expected exception');
        } catch (RuntimeException $caught) {
            self::assertSame($error, $caught);
        }

        try {
            $client->ping();
            self::fail('Expected CoroutineRequiredException outside coroutine');
        } catch (CoroutineRequiredException) {
            self::addToAssertionCount(1);
        }
    }
}
