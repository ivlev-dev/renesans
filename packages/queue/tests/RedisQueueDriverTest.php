<?php

declare(strict_types=1);

namespace Renesans\Queue\Tests;

use PHPUnit\Framework\Attributes\Test;
use Psr\Log\NullLogger;
use Renesans\Coroutine\Future;
use Renesans\Queue\Exception\QueueDriverException;
use Renesans\Queue\HandlerRegistry;
use Renesans\Queue\Queue;
use Renesans\Queue\QueueOptions;
use Renesans\Queue\Tests\Support\FakeClock;
use Renesans\Queue\Worker;

use function Renesans\Coroutine\async;

final class RedisQueueDriverTest extends RedisQueueTestCase
{
    #[Test]
    public function pushesReservesAndAcknowledgesJobs(): void
    {
        $driver = $this->createDriver();

        $this->runCoroutine(function () use ($driver): void {
            $id = $driver->push(new \Renesans\Queue\QueueMessage(
                id: 'job-1',
                queue: 'default',
                jobClass: 'test.job',
                payload: ['value' => 42],
                availableAt: 1000,
                createdAt: 1000,
            ));

            self::assertSame('job-1', $id);
            self::assertSame(1, $driver->size('default'));

            $reserved = $driver->reserve('default', 1000, 30);
            self::assertNotNull($reserved);
            self::assertSame('job-1', $reserved->message->id);
            self::assertSame(['value' => 42], $reserved->message->payload);
            self::assertSame(1, $reserved->attempts);
            self::assertSame(1, $reserved->message->attempts);
            self::assertSame($reserved->reservationToken, $reserved->message->reservationToken);
            self::assertSame(1030, $reserved->reservedUntil);
            self::assertSame(1, $driver->size('default'));
            self::assertNull($driver->reserve('default', 1000, 30));

            $driver->ack($reserved->message);
            self::assertSame(0, $driver->size('default'));
            self::assertNull($driver->reserve('default', 2000, 30));
        });
    }

    #[Test]
    public function handlesDelayedJobsAndVisibilityTimeout(): void
    {
        $driver = $this->createDriver();

        $this->runCoroutine(function () use ($driver): void {
            $driver->push(new \Renesans\Queue\QueueMessage(
                id: 'delayed',
                queue: 'default',
                jobClass: 'test.job',
                availableAt: 1010,
                createdAt: 1000,
            ));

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

            self::assertSame(1, $driver->size('default'));
            $driver->ack($second->message);
            self::assertSame(0, $driver->size('default'));
        });
    }

    #[Test]
    public function renewsLeaseAndRejectsStaleReservationTokens(): void
    {
        $driver = $this->createDriver();

        $this->runCoroutine(function () use ($driver): void {
            $driver->push(new \Renesans\Queue\QueueMessage(
                id: 'renewable',
                queue: 'default',
                jobClass: 'test.job',
                availableAt: 1000,
                createdAt: 1000,
            ));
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
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }

            $driver->ack($second->message);
            self::assertSame(0, $driver->size('default'));
        });
    }

    #[Test]
    public function releasesWithDelayAndRetriesWithIncrementedAttempts(): void
    {
        $driver = $this->createDriver();

        $this->runCoroutine(function () use ($driver): void {
            $driver->push(new \Renesans\Queue\QueueMessage(
                id: 'retry',
                queue: 'default',
                jobClass: 'test.job',
                availableAt: 1000,
                createdAt: 1000,
            ));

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

            try {
                $driver->release($first->message, 0, 1010);
                self::fail('Expected QueueDriverException');
            } catch (QueueDriverException) {
                self::addToAssertionCount(1);
            }

            $driver->ack($third->message);
            self::assertSame(0, $driver->size('default'));
        });
    }

    #[Test]
    public function failsJobsIntoDeadLetterStorageAndSupportsPaginationAndPurge(): void
    {
        $driver = $this->createDriver();

        $this->runCoroutine(function () use ($driver): void {
            $driver->push(new \Renesans\Queue\QueueMessage(
                id: 'fail-1',
                queue: 'default',
                jobClass: 'test.job',
                payload: ['secret' => 'value'],
                availableAt: 1000,
                createdAt: 1000,
            ));
            $reserved = $driver->reserve('default', 1000, 30);
            self::assertNotNull($reserved);

            try {
                $driver->fail(new \Renesans\Queue\QueueMessage(
                    id: 'fail-1',
                    queue: 'default',
                    jobClass: 'test.job',
                    reservationToken: 'wrong',
                ), 1020);
                self::fail('Expected QueueDriverException');
            } catch (QueueDriverException) {
                self::addToAssertionCount(1);
            }

            $driver->fail($reserved->message, 1020, \RuntimeException::class, 'boom');

            self::assertSame(0, $driver->size('default'));
            $failed = $driver->failedJobs('default');
            self::assertCount(1, $failed);
            self::assertSame('fail-1', $failed[0]->id);
            self::assertSame('default', $failed[0]->queue);
            self::assertSame('test.job', $failed[0]->jobClass);
            self::assertSame(['secret' => 'value'], $failed[0]->payload);
            self::assertSame(1, $failed[0]->attempts);
            self::assertSame(1020, $failed[0]->failedAt);
            self::assertSame(\RuntimeException::class, $failed[0]->exceptionClass);
            self::assertSame('boom', $failed[0]->exceptionMessage);
            self::assertCount(1, $driver->failedJobs('default:failed'));
            self::assertCount(1, $driver->failedJobs('default', 1));
            self::assertSame([], $driver->failedJobs('default', 0));
            self::assertSame(1, $driver->purgeFailed('default'));
            self::assertSame([], $driver->failedJobs('default'));
        });
    }

    #[Test]
    public function clearsActiveJobsAndSupportsDelete(): void
    {
        $driver = $this->createDriver();

        $this->runCoroutine(function () use ($driver): void {
            foreach (['one', 'two', 'three'] as $id) {
                $driver->push(new \Renesans\Queue\QueueMessage(
                    id: $id,
                    queue: 'default',
                    jobClass: 'test.job',
                    availableAt: $id === 'two' ? 1020 : 1000,
                    createdAt: 1000,
                ));
            }

            $reserved = $driver->reserve('default', 1000, 30);
            self::assertNotNull($reserved);
            self::assertSame('one', $reserved->message->id);
            $driver->delete($reserved->message);
            self::assertSame(2, $driver->size('default'));

            $driver->clear('default');
            self::assertSame(0, $driver->size('default'));
            self::assertNull($driver->reserve('default', 2000, 30));
        });
    }

    #[Test]
    public function isolatesDriversByPrefix(): void
    {
        $client = $this->createClient();
        $first = $this->createDriver($client, prefix: $this->keyPrefix . 'first:');
        $second = $this->createDriver($client, prefix: $this->keyPrefix . 'second:');

        $this->runCoroutine(function () use ($first, $second): void {
            $first->push(new \Renesans\Queue\QueueMessage(
                id: 'isolated',
                queue: 'default',
                jobClass: 'test.job',
                availableAt: 1000,
                createdAt: 1000,
            ));

            self::assertSame(1, $first->size('default'));
            self::assertSame(0, $second->size('default'));
            $emptyReservation = $second->reserve('default', 1000, 30);
            self::assertNull($emptyReservation);

            $second->push(new \Renesans\Queue\QueueMessage(
                id: 'isolated',
                queue: 'default',
                jobClass: 'test.job',
                availableAt: 1000,
                createdAt: 1000,
            ));
            $first->clear('default');
            self::assertSame(0, $first->size('default'));
            self::assertSame(1, $second->size('default'));
            $reserved = $second->reserve('default', 1000, 30);
            self::assertNotNull($reserved);
            $second->ack($reserved->message);
        });
    }

    #[Test]
    public function appliesPayloadTtlAndRefreshesItOnReserve(): void
    {
        $client = $this->createClient();
        $driverWithTtl = $this->createDriver($client, ttl: 120);
        $driverWithoutTtl = $this->createDriver($client, prefix: $this->keyPrefix . 'no-ttl:');

        $this->runCoroutine(function () use ($client, $driverWithTtl, $driverWithoutTtl): void {
            $driverWithTtl->push(new \Renesans\Queue\QueueMessage(
                id: 'ttl-job',
                queue: 'default',
                jobClass: 'test.job',
                availableAt: 1000,
                createdAt: 1000,
            ));
            $ttl = $client->ttl($driverWithTtl->jobKey('ttl-job'));
            self::assertGreaterThan(0, $ttl);
            self::assertLessThanOrEqual(120, $ttl);

            $reserved = $driverWithTtl->reserve('default', 1000, 30);
            self::assertNotNull($reserved);
            self::assertGreaterThan(0, $client->ttl($driverWithTtl->jobKey('ttl-job')));

            $driverWithoutTtl->push(new \Renesans\Queue\QueueMessage(
                id: 'no-ttl-job',
                queue: 'default',
                jobClass: 'test.job',
                availableAt: 1000,
                createdAt: 1000,
            ));
            self::assertSame(-1, $client->ttl($driverWithoutTtl->jobKey('no-ttl-job')));
        });
    }

    #[Test]
    public function concurrentReservationsAreAtomicAndUnique(): void
    {
        $driver = $this->createDriver();
        $count = 20;

        $this->runCoroutine(function () use ($driver, $count): void {
            for ($index = 0; $index < $count; $index++) {
                $driver->push(new \Renesans\Queue\QueueMessage(
                    id: 'concurrent-' . $index,
                    queue: 'concurrent',
                    jobClass: 'test.job',
                    payload: ['index' => $index],
                    availableAt: 1000,
                    createdAt: 1000,
                ));
            }

            $reservedIds = [];
            $futures = [];

            for ($workerIndex = 0; $workerIndex < 6; $workerIndex++) {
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
                $expected[] = 'concurrent-' . $index;
            }

            $sorted = $reservedIds;
            sort($sorted);
            sort($expected);
            self::assertSame($expected, $sorted);
        });
    }

    #[Test]
    public function retriesFailedJobsByIdAndAll(): void
    {
        $driver = $this->createDriver();

        $this->runCoroutine(function () use ($driver): void {
            foreach (['failed-1', 'failed-2'] as $id) {
                $driver->push(new \Renesans\Queue\QueueMessage(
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

            $reserved = $driver->reserve('default', 1020, 30);
            self::assertNotNull($reserved);
            self::assertSame('failed-1', $reserved->message->id);
            self::assertSame(['id' => 'failed-1'], $reserved->message->payload);
            self::assertSame(1, $reserved->message->attempts);
            $driver->ack($reserved->message);

            self::assertSame(1, $driver->retryFailed('default'));
            self::assertSame([], $driver->failedJobs('default'));
            self::assertSame(1, $driver->size('default'));

            $second = $driver->reserve('default', 1020, 30);
            self::assertNotNull($second);
            self::assertSame('failed-2', $second->message->id);
            $driver->ack($second->message);
            self::assertSame(0, $driver->size('default'));
        });
    }

    #[Test]
    public function workerIntegrationRetriesAndDeadLettersOnRedis(): void
    {
        $clock = new FakeClock(1000);
        $options = new QueueOptions(
            maxAttempts: 2,
            retryBackoff: 5,
            retryBackoffMultiplier: 2.0,
            maxRetryBackoff: 20,
            visibilityTimeout: 30,
        );
        $client = $this->createClient();
        $driver = $this->createDriver($client, $options);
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

        $this->runCoroutine(function () use ($queue, $worker, $clock, $driver): void {
            $id = $queue->push('flaky.job', ['fail' => true]);

            $handled = $worker->run('default', 1);
            self::assertSame(1, $handled);
            self::assertSame(1, $driver->size('default'));
            self::assertNull($driver->reserve('default', 1004, 30));

            $clock->advance(5);
            $handledAgain = $worker->run('default', 1);
            self::assertSame(1, $handledAgain);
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
}
