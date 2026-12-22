<?php

declare(strict_types=1);

namespace Renesans\Queue\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Renesans\Queue\DefaultJobSerializer;
use Renesans\Queue\Exception\InvalidQueueMessageException;
use Renesans\Queue\Exception\QueueDriverException;
use Renesans\Queue\FailedJob;
use Renesans\Queue\HandlerRegistry;
use Renesans\Queue\InMemoryQueueDriver;
use Renesans\Queue\JobResult;
use Renesans\Queue\JobStatus;
use Renesans\Queue\Queue;
use Renesans\Queue\QueueMessage;
use Renesans\Queue\QueueOptions;
use Renesans\Queue\QueueSchema;
use Renesans\Queue\Tests\Support\FakeClock;
use Renesans\Queue\Tests\Support\NoopHandler;
use Renesans\Queue\Worker;

final class QueueOptimizationTest extends QueueTestCase
{
    #[Test]
    public function inMemoryPreservesFifoForReadyAndDelayedJobs(): void
    {
        $driver = new InMemoryQueueDriver(new QueueOptions(), new FakeClock());
        $driver->push($this->message('late', availableAt: 1010));
        $driver->push($this->message('ready-1', availableAt: 1000));
        $driver->push($this->message('ready-2', availableAt: 1000));

        $first = $driver->reserve('default', 1000, 30);
        $second = $driver->reserve('default', 1000, 30);

        self::assertNotNull($first);
        self::assertNotNull($second);
        self::assertSame('ready-1', $first->message->id);
        self::assertSame('ready-2', $second->message->id);
        self::assertNull($driver->reserve('default', 1000, 30));

        $third = $driver->reserve('default', 1010, 30);

        self::assertNotNull($third);
        self::assertSame('late', $third->message->id);
        $driver->ack($first->message);
        $driver->ack($second->message);
        $driver->ack($third->message);
        self::assertSame(0, $driver->size('default'));
    }

    #[Test]
    public function inMemoryHandlesVisibilityReleaseDeadLetterAndLimitEdges(): void
    {
        $driver = new InMemoryQueueDriver(new QueueOptions(), new FakeClock());
        $driver->push($this->message('job-1', availableAt: 1000));

        self::assertNull($driver->reserve('default', 999, 30));
        $first = $driver->reserve('default', 1000, 5);

        self::assertNotNull($first);
        self::assertSame(1, $first->attempts);
        self::assertNull($driver->reserve('default', 1004, 5));

        $second = $driver->reserve('default', 1005, 5);

        self::assertNotNull($second);
        self::assertSame(2, $second->attempts);

        foreach ([
            static fn () => $driver->ack($first->message),
            static fn () => $driver->release($first->message, 0, 1005),
            static fn () => $driver->fail($first->message, 1005),
        ] as $action) {
            try {
                $action();
                self::fail('Expected QueueDriverException');
            } catch (QueueDriverException) {
                self::addToAssertionCount(1);
            }
        }

        $driver->release($second->message, 5, 1005);
        self::assertNull($driver->reserve('default', 1009, 30));

        $third = $driver->reserve('default', 1010, 30);

        self::assertNotNull($third);
        self::assertSame(3, $third->attempts);
        $driver->fail($third->message, 1020, \RuntimeException::class, 'boom');

        self::assertSame(0, $driver->size('default'));
        self::assertSame([], $driver->failedJobs('default', 0));
        self::assertCount(1, $driver->failedJobs('default', 1));
        self::assertCount(1, $driver->failedJobs('default:failed'));
        self::assertSame(1, $driver->purgeFailed('default:failed'));
        self::assertSame(0, $driver->purgeFailed('default'));

        $duplicate = $this->message('dup');
        $driver->push($duplicate);

        $cases = [
            static fn () => $driver->reserve('default', 1000, 0),
            static fn () => $driver->release($third->message, -1, 1000),
            static fn () => $driver->failedJobs('default', -1),
            static fn () => $driver->push($duplicate),
        ];

        foreach ($cases as $case) {
            try {
                $case();
                self::fail('Expected InvalidArgumentException or QueueDriverException');
            } catch (InvalidArgumentException|QueueDriverException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function inMemoryDeleteHandlesMissingStaleAndUnreservedTokens(): void
    {
        $driver = new InMemoryQueueDriver(new QueueOptions(), new FakeClock());
        $driver->delete($this->message('missing'));
        $driver->push($this->message('deletable', availableAt: 1000));
        $reserved = $driver->reserve('default', 1000, 30);

        self::assertNotNull($reserved);

        try {
            $driver->delete($reserved->message->withReservationToken('stale'));
            self::fail('Expected QueueDriverException');
        } catch (QueueDriverException) {
            self::addToAssertionCount(1);
        }

        $driver->delete($reserved->message);
        self::assertSame(0, $driver->size('default'));

        $driver->push($this->message('manual', availableAt: 1000));
        $driver->delete($this->message('manual'));
        self::assertSame(0, $driver->size('default'));
    }

    #[Test]
    public function serializerUsesJsonObjectEncodingAndValidatesInput(): void
    {
        $serializer = new DefaultJobSerializer();
        $message = new QueueMessage(
            id: 'unicode-1',
            queue: 'emails',
            jobClass: 'mail.send',
            payload: ['url' => 'https://example.com/a/b', 'title' => 'Привет'],
            attempts: 2,
            maxAttempts: 5,
            availableAt: 100,
            createdAt: 90,
            timeout: null,
        );

        $encoded = $serializer->encode($message);
        $decodedData = json_decode($encoded, true, 512, JSON_THROW_ON_ERROR);

        self::assertIsArray($decodedData);
        self::assertSame($message->toArray(), $decodedData);
        self::assertStringContainsString('https://example.com/a/b', $encoded);
        self::assertStringContainsString('Привет', $encoded);
        self::assertSame($message->toArray(), $serializer->decode($encoded)->toArray());

        $cases = [
            static fn () => $serializer->decode('{"id":"x","queue":"q"}'),
            static fn () => QueueMessage::fromArray(['id' => 'x', 'queue' => 'q', 'jobClass' => 'j', 'payload' => 'bad']),
            static fn () => QueueMessage::fromArray(['id' => 'x', 'queue' => 'q', 'jobClass' => 'j', 'attempts' => '1']),
            static fn () => FailedJob::fromArray(['id' => 'x', 'queue' => 'q', 'jobClass' => 'j', 'exceptionClass' => 5]),
        ];

        foreach ($cases as $case) {
            try {
                $case();
                self::fail('Expected InvalidQueueMessageException');
            } catch (InvalidQueueMessageException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function handlerRegistryTracksDuplicateCallablesAndFreshInstances(): void
    {
        $registry = new HandlerRegistry();
        $first = static function (): void {
        };
        $second = static function (): void {
        };
        $registry->register('one', $first);
        $registry->register('two', $first);

        self::assertSame('one', $registry->nameFor($first));

        $registry->register('one', $second);

        self::assertSame('one', $registry->nameFor($second));
        self::assertSame('two', $registry->nameFor($first));
        self::assertSame($second, $registry->resolve('one'));
        self::assertSame($first, $registry->resolve('two'));

        $auto = new HandlerRegistry(true);
        $instanceA = $auto->resolve(NoopHandler::class);
        $instanceB = $auto->resolve(NoopHandler::class);

        self::assertInstanceOf(NoopHandler::class, $instanceA);
        self::assertInstanceOf(NoopHandler::class, $instanceB);
        self::assertNotSame($instanceA, $instanceB);
    }

    #[Test]
    public function retryBackoffHandlesZeroAttemptsAndCaps(): void
    {
        $options = new QueueOptions(retryBackoff: 5, retryBackoffMultiplier: 3.0, maxRetryBackoff: 100);

        self::assertSame(5, $options->retryBackoffFor(0));
        self::assertSame(5, $options->retryBackoffFor(1));
        self::assertSame(15, $options->retryBackoffFor(2));
        self::assertSame(45, $options->retryBackoffFor(3));
        self::assertSame(100, $options->retryBackoffFor(4));
        self::assertSame(0, (new QueueOptions(retryBackoff: 0))->retryBackoffFor(5));
    }

    #[Test]
    public function workerProcessesJobsWithoutLoggerAndNotifiesCallbacks(): void
    {
        $clock = new FakeClock(1000);
        $driver = new InMemoryQueueDriver(new QueueOptions(), $clock);
        $registry = new HandlerRegistry();
        $count = 0;
        $registry->register('ok.job', static function () use (&$count): void {
            $count++;
        });
        $queue = new Queue($driver, $registry, null, null, $clock);
        $queue->push('ok.job');
        $queue->push('ok.job');
        $processed = [];
        $failed = [];
        $worker = new Worker(
            $driver,
            $registry,
            null,
            null,
            $clock,
            null,
            static function (JobResult $result) use (&$processed): void {
                $processed[] = $result;
            },
            static function (JobResult $result) use (&$failed): void {
                $failed[] = $result;
            },
        );
        $handled = $this->runCoroutine(static fn (): int => $worker->run('default', 2));

        self::assertSame(2, $handled);
        self::assertSame(2, $count);
        self::assertCount(2, $processed);
        self::assertSame([], $failed);
        self::assertSame(JobStatus::Done, $processed[0]->status);
        self::assertSame('max_jobs', $worker->getStopReason());
        self::assertSame(0, $driver->size('default'));
    }

    #[Test]
    public function queueSchemaCachesAliasesAndNormalizesDrivers(): void
    {
        $schema = new QueueSchema('bench_');

        self::assertSame($schema->toSql('pgsql'), $schema->statements('postgresql'));
        self::assertSame($schema->toSql('pgsql'), $schema->toSql(' PostgreSQL '));
        self::assertSame($schema->toSql('sqlite'), $schema->toSql('sqlite3'));
        self::assertSame($schema->toSql('mysql'), $schema->toSql('MariaDB'));
        self::assertSame($schema->dropSql('pgsql'), $schema->dropSql('postgres'));
        self::assertSame('pgsql', QueueSchema::normalizeDriver('pgsql'));
        self::assertSame('mysql', QueueSchema::normalizeDriver('mysql'));
        self::assertSame('sqlite', QueueSchema::normalizeDriver('sqlite'));

        $this->expectException(InvalidArgumentException::class);
        QueueSchema::normalizeDriver('oracle');
    }
}
