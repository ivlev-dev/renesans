<?php

declare(strict_types=1);

namespace Renesans\Queue\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Renesans\Queue\Exception\QueueDriverException;
use Renesans\Queue\QueueMessage;

final class RedisQueueDriverEdgeCaseTest extends RedisQueueTestCase
{
    #[Test]
    public function deleteRejectsStaleReservationTokenAndAllowsUnreservedDelete(): void
    {
        $driver = $this->createDriver();

        $this->runCoroutine(function () use ($driver): void {
            $driver->push(new QueueMessage(
                id: 'delete-edge',
                queue: 'default',
                jobClass: 'test.job',
                availableAt: 1000,
                createdAt: 1000,
            ));

            $reserved = $driver->reserve('default', 1000, 30);
            self::assertNotNull($reserved);

            try {
                $driver->delete($reserved->message->withReservationToken('stale'));
                self::fail('Expected QueueDriverException');
            } catch (QueueDriverException) {
                self::addToAssertionCount(1);
            }

            self::assertSame(1, $driver->size('default'));
            $driver->delete($reserved->message);
            self::assertSame(0, $driver->size('default'));

            $driver->push(new QueueMessage(
                id: 'delete-unreserved',
                queue: 'default',
                jobClass: 'test.job',
                availableAt: 1000,
                createdAt: 1000,
            ));
            $driver->delete(new QueueMessage(
                id: 'delete-unreserved',
                queue: 'default',
                jobClass: 'test.job',
                availableAt: 1000,
                createdAt: 1000,
            ));
            self::assertSame(0, $driver->size('default'));
        });
    }

    #[Test]
    public function purgeFailedHandlesDeadLetterAliasEmptyQueueAndLimitValidation(): void
    {
        $driver = $this->createDriver();

        $this->runCoroutine(function () use ($driver): void {
            self::assertSame(0, $driver->purgeFailed('default'));
            self::assertSame([], $driver->failedJobs('default', 0));

            try {
                $driver->failedJobs('default', -1);
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }

            $driver->push(new QueueMessage(
                id: 'purge-edge',
                queue: 'default',
                jobClass: 'test.job',
                availableAt: 1000,
                createdAt: 1000,
            ));
            $reserved = $driver->reserve('default', 1000, 30);
            self::assertNotNull($reserved);
            $driver->fail($reserved->message, 1020, \RuntimeException::class, 'boom');

            self::assertSame(1, $driver->purgeFailed('default:failed'));
            self::assertSame(0, $driver->purgeFailed('default'));
            self::assertSame([], $driver->failedJobs('default'));
        });
    }

    #[Test]
    public function releaseRefreshesPayloadTtlAndZeroDelayIsImmediatelyReservable(): void
    {
        $client = $this->createClient();
        $driver = $this->createDriver($client, ttl: 120);

        $this->runCoroutine(function () use ($client, $driver): void {
            $driver->push(new QueueMessage(
                id: 'ttl-release',
                queue: 'default',
                jobClass: 'test.job',
                availableAt: 1000,
                createdAt: 1000,
            ));
            $first = $driver->reserve('default', 1000, 30);
            self::assertNotNull($first);

            $driver->release($first->message, 0, 1000);
            self::assertGreaterThan(0, $client->ttl($driver->jobKey('ttl-release')));

            $second = $driver->reserve('default', 1000, 30);
            self::assertNotNull($second);
            self::assertSame(2, $second->attempts);
            $driver->ack($second->message);
            self::assertSame(0, $driver->size('default'));
        });
    }

    #[Test]
    public function corruptJobIsDeadLetteredAndDoesNotBlockQueue(): void
    {
        $client = $this->createClient();
        $driver = $this->createDriver($client);

        $this->runCoroutine(function () use ($client, $driver): void {
            foreach (['corrupt', 'healthy'] as $id) {
                $driver->push(new QueueMessage(
                    id: $id,
                    queue: 'default',
                    jobClass: 'test.job',
                    availableAt: 1000,
                    createdAt: 1000,
                ));
            }

            $client->set($driver->jobKey('corrupt'), '{broken-json');

            $reserved = $driver->reserve('default', 1000, 30);
            self::assertNotNull($reserved);
            self::assertSame('healthy', $reserved->message->id);

            $failed = $driver->failedJobs('default');
            self::assertCount(1, $failed);
            self::assertSame('corrupt', $failed[0]->id);
            self::assertSame('CorruptJobException', $failed[0]->exceptionClass);
            $driver->ack($reserved->message);
        });
    }

    #[Test]
    public function expiredPayloadIsDeadLetteredInsteadOfSilentlyLost(): void
    {
        $client = $this->createClient();
        $driver = $this->createDriver($client, ttl: 60);

        $this->runCoroutine(function () use ($client, $driver): void {
            $driver->push(new QueueMessage(
                id: 'expired-job',
                queue: 'default',
                jobClass: 'test.job',
                availableAt: 1000,
                createdAt: 1000,
            ));
            $client->del($driver->jobKey('expired-job'));

            self::assertNull($driver->reserve('default', 1000, 30));
            $failed = $driver->failedJobs('default');
            self::assertCount(1, $failed);
            self::assertSame('expired-job', $failed[0]->id);
            self::assertSame('ExpiredJobException', $failed[0]->exceptionClass);
        });
    }

    #[Test]
    public function uniqueIdDeduplicatesRedisJobsUntilCompletion(): void
    {
        $driver = $this->createDriver();

        $this->runCoroutine(function () use ($driver): void {
            $first = $driver->push(new QueueMessage(
                id: 'unique-a',
                queue: 'default',
                jobClass: 'test.job',
                availableAt: 1000,
                createdAt: 1000,
                uniqueId: 'key-1',
            ));
            $second = $driver->push(new QueueMessage(
                id: 'unique-b',
                queue: 'default',
                jobClass: 'test.job',
                availableAt: 1000,
                createdAt: 1000,
                uniqueId: 'key-1',
            ));

            self::assertSame('unique-a', $first);
            self::assertSame('unique-a', $second);
            self::assertSame(1, $driver->size('default'));

            $reserved = $driver->reserve('default', 1000, 30);
            self::assertNotNull($reserved);
            $driver->ack($reserved->message);

            $third = $driver->push(new QueueMessage(
                id: 'unique-c',
                queue: 'default',
                jobClass: 'test.job',
                availableAt: 1000,
                createdAt: 1000,
                uniqueId: 'key-1',
            ));
            self::assertSame('unique-c', $third);
            self::assertSame(1, $driver->size('default'));
            $next = $driver->reserve('default', 1000, 30);
            self::assertNotNull($next);
            $driver->ack($next->message);
        });
    }
}
