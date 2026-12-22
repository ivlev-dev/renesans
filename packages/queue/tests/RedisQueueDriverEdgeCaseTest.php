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

        $this->runCoroutine(static function () use ($driver): void {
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

        $this->runCoroutine(static function () use ($driver): void {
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

        $this->runCoroutine(static function () use ($client, $driver): void {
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
}
