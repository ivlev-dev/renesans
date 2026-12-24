<?php

declare(strict_types=1);

namespace Renesans\Queue\Tests;

use PHPUnit\Framework\Attributes\Test;
use InvalidArgumentException;
use Psr\Log\NullLogger;
use Renesans\Coroutine\Future;
use Renesans\Queue\Exception\QueueDriverException;
use Renesans\Queue\HandlerRegistry;
use Renesans\Queue\Queue;
use Renesans\Queue\QueueMessage;
use Renesans\Queue\QueueOptions;
use Renesans\Queue\QueueSchema;
use Renesans\Queue\Tests\Support\FakeClock;
use Renesans\Queue\Worker;
use Renesans\Queue\DatabaseQueueDriver;

use function Renesans\Coroutine\async;

abstract class DatabaseQueueDriverContract extends AbstractDatabaseQueueTestCase
{
    #[Test]
    public function schemaIsIdempotentAndPrefixesAreIsolated(): void
    {
        $extraDriver = $this->createExtraDriver();
        $connection = $this->connection;
        $schema = $this->schema;

        $this->runCoroutine(static function () use ($connection, $schema, $extraDriver): void {
            $schema->create($connection);

            self::assertSame(0, $extraDriver->size('default'));

            $extraDriver->push(new QueueMessage(
                id: 'shared-id',
                queue: 'default',
                jobClass: 'test.job',
                payload: ['source' => 'extra'],
                availableAt: 1000,
                createdAt: 1000,
            ));

            self::assertSame(0, $extraDriver->size('isolated'));
            self::assertNull($extraDriver->reserve('isolated', 1000, 30));
        });

        $this->runCoroutine(function () use ($extraDriver): void {
            $this->driver->push(new QueueMessage(
                id: 'shared-id',
                queue: 'default',
                jobClass: 'test.job',
                payload: ['source' => 'main'],
                availableAt: 1000,
                createdAt: 1000,
            ));

            self::assertSame(1, $this->driver->size('default'));
            self::assertSame(1, $extraDriver->size('default'));
            $main = $this->driver->reserve('default', 1000, 30);
            $extra = $extraDriver->reserve('default', 1000, 30);
            self::assertNotNull($main);
            self::assertNotNull($extra);
            self::assertSame(['source' => 'main'], $main->message->payload);
            self::assertSame(['source' => 'extra'], $extra->message->payload);
            $this->driver->ack($main->message);
            $extraDriver->ack($extra->message);
            self::assertSame(0, $this->driver->size('default'));
            self::assertSame(0, $extraDriver->size('default'));
        });
    }

    #[Test]
    public function pushesReservesAndAcknowledgesJobs(): void
    {
        $this->runCoroutine(function (): void {
            $driver = $this->driver;
            $id = $driver->push(new QueueMessage(
                id: 'db-job-1',
                queue: 'default',
                jobClass: 'test.job',
                payload: ['value' => 42],
                availableAt: 1000,
                createdAt: 1000,
                timeout: 15.5,
                uniqueId: 'unique-db-1',
            ));

            self::assertSame('db-job-1', $id);
            self::assertSame(1, $driver->size('default'));

            $reserved = $driver->reserve('default', 1000, 30);
            self::assertNotNull($reserved);
            self::assertSame('db-job-1', $reserved->message->id);
            self::assertSame(['value' => 42], $reserved->message->payload);
            self::assertSame(1, $reserved->attempts);
            self::assertSame(1, $reserved->message->attempts);
            self::assertSame($reserved->reservationToken, $reserved->message->reservationToken);
            self::assertSame(1030, $reserved->reservedUntil);
            self::assertSame(15.5, $reserved->message->timeout);
            self::assertSame('unique-db-1', $reserved->message->uniqueId);
            self::assertSame(1, $driver->size('default'));
            self::assertNull($driver->reserve('default', 1000, 30));

            $driver->ack($reserved->message);
            self::assertSame(0, $driver->size('default'));
            self::assertNull($driver->reserve('default', 2000, 30));
            $driver->ack($reserved->message);
        });
    }

    #[Test]
    public function handlesDelayVisibilityAndRejectsStaleTokens(): void
    {
        $this->runCoroutine(function (): void {
            $driver = $this->driver;
            $driver->push($this->message('delayed', availableAt: 1010));

            self::assertNull($driver->reserve('default', 1009, 30));
            $first = $driver->reserve('default', 1010, 5);
            self::assertNotNull($first);
            self::assertSame('delayed', $first->message->id);
            self::assertNull($driver->reserve('default', 1014, 5));

            $second = $driver->reserve('default', 1015, 5);
            self::assertNotNull($second);
            self::assertSame('delayed', $second->message->id);
            self::assertSame(2, $second->attempts);
            self::assertNotSame($first->reservationToken, $second->reservationToken);

            try {
                $driver->ack($first->message);
                self::fail('Expected QueueDriverException');
            } catch (QueueDriverException) {
                self::addToAssertionCount(1);
            }

            try {
                $driver->release($first->message, 0, 1015);
                self::fail('Expected QueueDriverException');
            } catch (QueueDriverException) {
                self::addToAssertionCount(1);
            }

            try {
                $driver->fail($first->message, 1015, \RuntimeException::class, 'stale');
                self::fail('Expected QueueDriverException');
            } catch (QueueDriverException) {
                self::addToAssertionCount(1);
            }

            self::assertSame(1, $driver->size('default'));
            $driver->ack($second->message);
            self::assertSame(0, $driver->size('default'));
        });
    }

    #[Test]
    public function renewsLeaseAndRejectsStaleReservationTokens(): void
    {
        $this->runCoroutine(function (): void {
            $driver = $this->driver;
            $driver->push($this->message('renewable', availableAt: 1000));
            $first = $driver->reserve('default', 1000, 5);

            self::assertNotNull($first);
            self::assertSame(1009, $driver->renew($first->message, 1004, 5));
            self::assertNull($driver->reserve('default', 1008, 5));

            $second = $driver->reserve('default', 1009, 5);

            self::assertNotNull($second);
            self::assertSame(2, $second->attempts);

            try {
                $driver->renew($first->message, 1009, 5);
                self::fail('Expected QueueDriverException');
            } catch (QueueDriverException) {
                self::addToAssertionCount(1);
            }

            try {
                $driver->renew($second->message, 1009, 0);
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }

            $driver->ack($second->message);
            self::assertSame(0, $driver->size('default'));
        });
    }

    #[Test]
    public function releasesWithDelayAndRetriesWithIncrementedAttempts(): void
    {
        $this->runCoroutine(function (): void {
            $driver = $this->driver;
            $driver->push($this->message('retry', availableAt: 1000));

            $first = $driver->reserve('default', 1000, 30);
            self::assertNotNull($first);
            $driver->release($first->message, 10, 1000);

            self::assertSame(1, $driver->size('default'));
            self::assertNull($driver->reserve('default', 1009, 30));

            $second = $driver->reserve('default', 1010, 30);
            self::assertNotNull($second);
            self::assertSame('retry', $second->message->id);
            self::assertSame(2, $second->attempts);
            self::assertSame(1010, $second->message->availableAt);

            $driver->release($second->message, 0, 1010);
            $third = $driver->reserve('default', 1010, 30);
            self::assertNotNull($third);
            self::assertSame(3, $third->attempts);
            $driver->ack($third->message);
            self::assertSame(0, $driver->size('default'));
        });
    }

    #[Test]
    public function failsJobsIntoFailedStorageWithPaginationAndPurge(): void
    {
        $this->runCoroutine(function (): void {
            $driver = $this->driver;
            $driver->push(new QueueMessage(
                id: 'failing-1',
                queue: 'default',
                jobClass: 'test.job',
                payload: ['secret' => 'value'],
                availableAt: 1000,
                createdAt: 1000,
            ));
            $reserved = $driver->reserve('default', 1000, 30);
            self::assertNotNull($reserved);

            $wrongToken = $reserved->message->withReservationToken('wrong');

            try {
                $driver->fail($wrongToken, 1020, \RuntimeException::class, 'wrong');
                self::fail('Expected QueueDriverException');
            } catch (QueueDriverException) {
                self::addToAssertionCount(1);
            }

            $driver->fail($reserved->message, 1020, \RuntimeException::class, 'boom');
            self::assertSame(0, $driver->size('default'));

            $failed = $driver->failedJobs('default');
            self::assertCount(1, $failed);
            self::assertSame('failing-1', $failed[0]->id);
            self::assertSame('default', $failed[0]->queue);
            self::assertSame('test.job', $failed[0]->jobClass);
            self::assertSame(['secret' => 'value'], $failed[0]->payload);
            self::assertSame(1, $failed[0]->attempts);
            self::assertSame(3, $failed[0]->maxAttempts);
            self::assertSame(1020, $failed[0]->failedAt);
            self::assertSame(\RuntimeException::class, $failed[0]->exceptionClass);
            self::assertSame('boom', $failed[0]->exceptionMessage);
            self::assertSame(1000, $failed[0]->createdAt);
            self::assertCount(1, $driver->failedJobs('default:failed'));
            self::assertCount(1, $driver->failedJobs('default', 1));
            self::assertSame([], $driver->failedJobs('default', 0));
            self::assertSame(1, $driver->purgeFailed('default'));
            self::assertSame([], $driver->failedJobs('default'));
        });
    }

    #[Test]
    public function deletesJobsClearsQueueAndReportsSize(): void
    {
        $this->runCoroutine(function (): void {
            $driver = $this->driver;
            $driver->push($this->message('one', availableAt: 1000));
            $driver->push($this->message('two', availableAt: 1000));
            $driver->push($this->message('three', availableAt: 1020));

            $reserved = $driver->reserve('default', 1000, 30);
            self::assertNotNull($reserved);
            self::assertSame('one', $reserved->message->id);
            $driver->delete($reserved->message);
            self::assertSame(2, $driver->size('default'));
            $driver->delete($reserved->message);

            $next = $driver->reserve('default', 1000, 30);
            self::assertNotNull($next);
            self::assertSame('two', $next->message->id);
            $driver->ack($next->message);

            $driver->clear('default');
            self::assertSame(0, $driver->size('default'));
            self::assertNull($driver->reserve('default', 2000, 30));
        });
    }

    #[Test]
    public function concurrentReservationsAreAtomicAndUnique(): void
    {
        $pool = $this->createPool(static::DRIVER);
        $driver = new DatabaseQueueDriver($pool, new QueueOptions(), $this->tablePrefix);
        $count = 12;

        $this->runCoroutine(static function () use ($driver, $count): void {
            for ($index = 0; $index < $count; $index++) {
                $driver->push(new QueueMessage(
                    id: 'db-concurrent-' . $index,
                    queue: 'concurrent',
                    jobClass: 'test.job',
                    payload: ['index' => $index],
                    availableAt: 1000,
                    createdAt: 1000,
                ));
            }

            $reservedIds = [];
            $futures = [];

            for ($workerIndex = 0; $workerIndex < 4; $workerIndex++) {
                $futures[] = async(static function () use ($driver, &$reservedIds): void {
                    while (($job = $driver->reserve('concurrent', 1000, 30)) !== null) {
                        $reservedIds[] = $job->message->id;
                        $driver->ack($job->message);
                    }
                });
            }

            Future::all($futures)->await();

            self::assertCount($count, $reservedIds);
            self::assertCount($count, array_unique($reservedIds));
            self::assertSame(0, $driver->size('concurrent'));

            $expected = [];

            for ($index = 0; $index < $count; $index++) {
                $expected[] = 'db-concurrent-' . $index;
            }

            $sorted = $reservedIds;
            sort($sorted);
            sort($expected);
            self::assertSame($expected, $sorted);
        });
    }

    #[Test]
    public function workerIntegrationProcessesRetriesAndDeadLetters(): void
    {
        $clock = new FakeClock(1000);
        $options = new QueueOptions(
            maxAttempts: 2,
            retryBackoff: 5,
            retryBackoffMultiplier: 2.0,
            maxRetryBackoff: 20,
            visibilityTimeout: 30,
        );
        $driver = new DatabaseQueueDriver($this->connection, $options, $this->tablePrefix);
        $registry = new HandlerRegistry();
        $attempts = 0;
        $registry->register('flaky.job', static function (array $payload) use (&$attempts): void {
            $attempts++;

            if (($payload['fail'] ?? false) === true) {
                throw new \RuntimeException('flaky failure');
            }
        });
        $queue = new Queue($driver, $registry, $options, null, $clock);
        $worker = new Worker($driver, $registry, $options, new NullLogger(), $clock);

        $this->runCoroutine(static function () use ($queue, $worker, $clock, $driver): void {
            $id = $queue->push('flaky.job', ['fail' => true]);

            self::assertSame(1, $worker->run('default', 1));
            self::assertSame(1, $driver->size('default'));
            self::assertNull($driver->reserve('default', 1004, 30));

            $clock->advance(5);
            self::assertSame(1, $worker->run('default', 1));
            self::assertSame(0, $driver->size('default'));

            $failed = $driver->failedJobs('default');
            self::assertCount(1, $failed);
            self::assertSame($id, $failed[0]->id);
            self::assertSame(2, $failed[0]->attempts);
            self::assertSame(\RuntimeException::class, $failed[0]->exceptionClass);
            self::assertSame('flaky failure', $failed[0]->exceptionMessage);

            $queue->push('flaky.job', ['fail' => false]);
            $clock->advance(5);
            self::assertSame(1, $worker->run('default', 1));
            self::assertSame(0, $driver->size('default'));
        });

        self::assertSame(3, $attempts);
    }

    #[Test]
    public function retriesFailedJobsByIdAndAll(): void
    {
        $this->runCoroutine(function (): void {
            $driver = $this->driver;

            foreach (['failed-1', 'failed-2'] as $id) {
                $driver->push(new QueueMessage(
                    id: $id,
                    queue: 'default',
                    jobClass: 'test.job',
                    payload: ['id' => $id],
                    availableAt: 1000,
                    createdAt: 1000,
                ));
                $reserved = $driver->reserve('default', 1000, 30);
                self::assertNotNull($reserved);
                $driver->fail($reserved->message, 1020, \RuntimeException::class, 'boom');
            }

            self::assertCount(2, $driver->failedJobs('default'));
            self::assertSame(1, $driver->retryFailed('default', 'failed-1'));
            self::assertCount(1, $driver->failedJobs('default'));
            self::assertSame(1, $driver->size('default'));
            self::assertSame(0, $driver->retryFailed('default', 'missing'));

            $reserved = $driver->reserve('default', 2000, 30);
            self::assertNotNull($reserved);
            self::assertSame('failed-1', $reserved->message->id);
            self::assertSame(['id' => 'failed-1'], $reserved->message->payload);
            self::assertSame(1, $reserved->message->attempts);
            $driver->ack($reserved->message);

            self::assertSame(1, $driver->retryFailed('default'));
            self::assertSame([], $driver->failedJobs('default'));
            self::assertSame(1, $driver->size('default'));

            $second = $driver->reserve('default', 2000, 30);
            self::assertNotNull($second);
            self::assertSame('failed-2', $second->message->id);
            $driver->ack($second->message);
            self::assertSame(0, $driver->size('default'));
        });
    }

    #[Test]
    public function reserveHandlesEmptyQueuePresetTokensAndArgumentValidation(): void
    {
        $this->runCoroutine(function (): void {
            $driver = $this->driver;
            self::assertNull($driver->reserve('empty', 1000, 30));

            $driver->push(new QueueMessage(
                id: 'preset-token',
                queue: 'default',
                jobClass: 'test.job',
                payload: ['value' => 1],
                availableAt: 1000,
                createdAt: 1000,
                reservationToken: 'preset',
            ));
            $reserved = $driver->reserve('default', 1000, 30);

            self::assertNotNull($reserved);
            self::assertNotSame('preset', $reserved->reservationToken);
            self::assertSame($reserved->reservationToken, $reserved->message->reservationToken);
            self::assertSame(1, $reserved->attempts);
            $driver->ack($reserved->message);

            $cases = [
                static fn () => $driver->reserve('  ', 1000, 30),
                static fn () => $driver->reserve('default', 1000, 0),
                static fn () => $driver->release($reserved->message, -1, 1000),
                static fn () => $driver->failedJobs('default', -1),
            ];

            foreach ($cases as $case) {
                try {
                    $case();
                    self::fail('Expected InvalidArgumentException');
                } catch (InvalidArgumentException) {
                    self::addToAssertionCount(1);
                }
            }

            self::assertSame([], $driver->failedJobs('default', 0));
            self::assertSame(0, $driver->size('default'));
        });
    }
}
