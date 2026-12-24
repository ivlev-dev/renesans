<?php

declare(strict_types=1);

namespace Renesans\Queue\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\Queue\Exception\QueueDriverException;
use Renesans\Queue\InMemoryQueueDriver;
use Renesans\Queue\QueueOptions;
use Renesans\Queue\Tests\Support\FakeClock;

final class InMemoryQueueDriverTest extends QueueTestCase
{
    #[Test]
    public function reservesInFifoOrderAndAcknowledges(): void
    {
        $driver = new InMemoryQueueDriver(new QueueOptions(), new FakeClock());
        $driver->push($this->message('a', availableAt: 1000));
        $driver->push($this->message('b', availableAt: 1000));
        $driver->push($this->message('c', availableAt: 1000));

        self::assertSame(3, $driver->size('default'));

        $first = $driver->reserve('default', 1000, 30);
        $second = $driver->reserve('default', 1000, 30);
        $third = $driver->reserve('default', 1000, 30);

        self::assertNotNull($first);
        self::assertNotNull($second);
        self::assertNotNull($third);
        self::assertSame('a', $first->message->id);
        self::assertSame('b', $second->message->id);
        self::assertSame('c', $third->message->id);
        self::assertSame(1, $first->attempts);
        self::assertSame(1, $first->message->attempts);
        self::assertSame($first->reservationToken, $first->message->reservationToken);
        self::assertNull($driver->reserve('default', 1000, 30));

        $driver->ack($first->message);
        $driver->ack($second->message);
        $driver->ack($third->message);

        self::assertSame(0, $driver->size('default'));
        self::assertNull($driver->reserve('default', 1000, 30));
    }

    #[Test]
    public function hidesDelayedJobsUntilAvailableAt(): void
    {
        $driver = new InMemoryQueueDriver(new QueueOptions(), new FakeClock());
        $driver->push($this->message('delayed', availableAt: 1010));

        self::assertNull($driver->reserve('default', 1009, 30));
        $reserved = $driver->reserve('default', 1010, 30);

        self::assertNotNull($reserved);
        self::assertSame('delayed', $reserved->message->id);
    }

    #[Test]
    public function keepsReservedJobHiddenUntilVisibilityExpires(): void
    {
        $driver = new InMemoryQueueDriver(new QueueOptions(), new FakeClock());
        $driver->push($this->message('visible', availableAt: 1000));

        $first = $driver->reserve('default', 1000, 5);

        self::assertNotNull($first);
        self::assertNull($driver->reserve('default', 1004, 5));

        $second = $driver->reserve('default', 1005, 5);

        self::assertNotNull($second);
        self::assertSame('visible', $second->message->id);
        self::assertSame(2, $second->attempts);
        self::assertNotSame($first->reservationToken, $second->reservationToken);

        $this->expectException(QueueDriverException::class);
        $driver->ack($first->message);
    }

    #[Test]
    public function renewsLeaseAndRejectsStaleReservationTokens(): void
    {
        $driver = new InMemoryQueueDriver(new QueueOptions(), new FakeClock());
        $driver->push($this->message('renewable', availableAt: 1000));
        $first = $driver->reserve('default', 1000, 5);

        self::assertNotNull($first);
        self::assertNull($driver->reserve('default', 1004, 5));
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
    }

    #[Test]
    public function releasesWithDelayAndIncrementsAttemptsOnReserveAgain(): void
    {
        $driver = new InMemoryQueueDriver(new QueueOptions(), new FakeClock());
        $driver->push($this->message('retry', availableAt: 1000));

        $reserved = $driver->reserve('default', 1000, 30);

        self::assertNotNull($reserved);
        $driver->release($reserved->message, 10, 1000);

        self::assertSame(1, $driver->size('default'));
        self::assertNull($driver->reserve('default', 1009, 30));

        $retried = $driver->reserve('default', 1010, 30);

        self::assertNotNull($retried);
        self::assertSame('retry', $retried->message->id);
        self::assertSame(2, $retried->attempts);
        self::assertSame(1010, $retried->message->availableAt);
    }

    #[Test]
    public function rejectsReleaseWithStaleToken(): void
    {
        $driver = new InMemoryQueueDriver(new QueueOptions(), new FakeClock());
        $driver->push($this->message('retry', availableAt: 1000));
        $first = $driver->reserve('default', 1000, 5);

        self::assertNotNull($first);
        self::assertNull($driver->reserve('default', 1001, 5));
        $second = $driver->reserve('default', 1005, 5);
        self::assertNotNull($second);

        $this->expectException(QueueDriverException::class);
        $driver->release($first->message, 0, 1005);
    }

    #[Test]
    public function movesFailedJobsToDeadLetterStorageAndPurgesThem(): void
    {
        $driver = new InMemoryQueueDriver(new QueueOptions(), new FakeClock());
        $driver->push($this->message('failing', availableAt: 1000, payload: ['secret' => 'x']));
        $reserved = $driver->reserve('default', 1000, 30);

        self::assertNotNull($reserved);
        $driver->fail($reserved->message, 1020, \RuntimeException::class, 'boom');

        self::assertSame(0, $driver->size('default'));
        $failed = $driver->failedJobs('default');

        self::assertCount(1, $failed);
        self::assertSame('failing', $failed[0]->id);
        self::assertSame('default', $failed[0]->queue);
        self::assertSame('test.job', $failed[0]->jobClass);
        self::assertSame(['secret' => 'x'], $failed[0]->payload);
        self::assertSame(1, $failed[0]->attempts);
        self::assertSame(3, $failed[0]->maxAttempts);
        self::assertSame(1020, $failed[0]->failedAt);
        self::assertSame(\RuntimeException::class, $failed[0]->exceptionClass);
        self::assertSame('boom', $failed[0]->exceptionMessage);
        self::assertCount(1, $driver->failedJobs('default:failed'));
        self::assertCount(1, $driver->failedJobs('default', 1));
        self::assertSame(1, $driver->purgeFailed('default'));
        self::assertSame([], $driver->failedJobs('default'));
    }

    #[Test]
    public function clearsQueueJobsButKeepsFailedStorage(): void
    {
        $driver = new InMemoryQueueDriver(new QueueOptions(), new FakeClock());
        $driver->push($this->message('one', availableAt: 1000));
        $driver->push($this->message('two', availableAt: 1010));
        $reserved = $driver->reserve('default', 1000, 30);

        self::assertNotNull($reserved);
        $driver->fail($reserved->message, 1000, \RuntimeException::class, 'boom');
        $driver->push($this->message('three', availableAt: 1000));
        $driver->clear('default');

        self::assertSame(0, $driver->size('default'));
        self::assertNull($driver->reserve('default', 2000, 30));
        self::assertCount(1, $driver->failedJobs('default'));
    }

    #[Test]
    public function deletesJobAndValidatesReservationToken(): void
    {
        $driver = new InMemoryQueueDriver(new QueueOptions(), new FakeClock());
        $driver->push($this->message('deletable', availableAt: 1000));
        $reserved = $driver->reserve('default', 1000, 30);

        self::assertNotNull($reserved);
        $driver->delete($reserved->message);

        self::assertSame(0, $driver->size('default'));
        self::assertSame([], $driver->failedJobs('default'));

        $driver->delete($reserved->message);
        self::assertSame(0, $driver->size('default'));
    }
}
