<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Coroutine\Future;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Http\Client\HttpClientOptions;
use Renesans\Http\Client\Internal\Connection;
use Renesans\Http\Client\Internal\ConnectionPool;
use Renesans\Http\Client\Internal\Origin;
use Renesans\Http\Client\Internal\TimeoutManager;
use Renesans\Http\Client\Internal\TransportException;
use Time\Duration;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\await;
use function Renesans\Coroutine\delay;

final class ConnectionPoolTest extends TestCase
{
    private EventLoop $loop;

    private TimeoutManager $timeouts;

    /** @var list<array{0: resource, 1: resource}> */
    private array $pairs = [];

    protected function setUp(): void
    {
        $this->loop = new EventLoop();
        Loop::set($this->loop);
        $this->timeouts = new TimeoutManager($this->loop);
    }

    protected function tearDown(): void
    {
        foreach ($this->pairs as $pair) {
            if (\is_resource($pair[0])) {
                \fclose($pair[0]);
            }

            if (\is_resource($pair[1])) {
                \fclose($pair[1]);
            }
        }

        $this->pairs = [];
        Loop::reset();
    }

    /**
     * @template T
     * @param Future<T> $future
     * @return T
     */
    private function resolveFuture(Future $future, float $timeout = 2.0): mixed
    {
        $deadline = hrtime(true) + (int) ($timeout * 1_000_000_000);

        while (!$future->isSettled()) {
            if (hrtime(true) >= $deadline) {
                $this->fail('Future was not settled in time');
            }

            $this->loop->runOnce(Duration::fromMilliseconds(5));
        }

        return await($future);
    }

    private function driveFor(float $seconds): void
    {
        $deadline = hrtime(true) + (int) ($seconds * 1_000_000_000);

        while (hrtime(true) < $deadline) {
            $remaining = max(1, (int) (($deadline - hrtime(true)) / 1000));
            $this->loop->runOnce(Duration::fromMicroseconds(min(10_000, $remaining)));
        }
    }

    private function createConnection(): Connection
    {
        $pair = \stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        $this->assertIsArray($pair);
        $this->assertCount(2, $pair);
        $this->pairs[] = [$pair[0], $pair[1]];
        $reflection = new \ReflectionClass(Connection::class);
        $connection = $reflection->newInstanceWithoutConstructor();
        $constructor = $reflection->getConstructor();
        $this->assertNotNull($constructor);
        $constructor->invoke($connection, $pair[0], $this->loop, $this->timeouts);

        return $connection;
    }

    #[Test]
    public function releaseAndAcquireReuseConnectionsPerOrigin(): void
    {
        $pool = new ConnectionPool(new HttpClientOptions());
        $originA = new Origin('http', '127.0.0.1', 8080);
        $originB = new Origin('http', '127.0.0.1', 8081);
        $first = $this->createConnection();
        $second = $this->createConnection();
        $pool->track($first);
        $pool->track($second);
        $pool->release($originA, $first);
        $pool->release($originB, $second);
        $this->assertSame($first, $pool->acquire($originA));
        $this->assertSame($second, $pool->acquire($originB));
        $this->assertNull($pool->acquire($originA));
        $pool->close();
    }

    #[Test]
    public function maxIdleEvictsOldestConnectionOfOrigin(): void
    {
        $pool = new ConnectionPool(new HttpClientOptions(maxIdleConnectionsPerOrigin: 2));
        $origin = new Origin('http', '127.0.0.1', 8080);
        $connections = [];

        for ($i = 0; $i < 3; $i++) {
            $connection = $this->createConnection();
            $pool->track($connection);
            $connections[] = $connection;
        }

        $weak = \WeakReference::create($connections[0]);
        $pool->release($origin, $connections[0]);
        $pool->release($origin, $connections[1]);
        $pool->release($origin, $connections[2]);
        unset($connections[0]);
        $this->assertNull($weak->get());
        $this->assertSame($connections[2], $pool->acquire($origin));
        $this->assertSame($connections[1], $pool->acquire($origin));
        $this->assertNull($pool->acquire($origin));
        $pool->close();
    }

    #[Test]
    public function discardRemovesOnlyTargetedConnectionAndReleasesIt(): void
    {
        $pool = new ConnectionPool(new HttpClientOptions());
        $originA = new Origin('http', '127.0.0.1', 8080);
        $originB = new Origin('http', '127.0.0.1', 8081);
        $first = $this->createConnection();
        $second = $this->createConnection();
        $pool->track($first);
        $pool->track($second);
        $pool->release($originA, $first);
        $pool->release($originB, $second);
        $weak = \WeakReference::create($first);
        $pool->discard($originA, $first);
        unset($first);
        $this->assertNull($weak->get());
        $this->assertNull($pool->acquire($originA));
        $this->assertSame($second, $pool->acquire($originB));
        $pool->close();
    }

    #[Test]
    public function expiredIdleConnectionIsClosedOnAcquire(): void
    {
        $pool = new ConnectionPool(new HttpClientOptions(idleTimeout: 0.001));
        $origin = new Origin('http', '127.0.0.1', 8080);
        $connection = $this->createConnection();
        $pool->track($connection);
        $pool->release($origin, $connection);
        \usleep(3_000);
        $this->assertNull($pool->acquire($origin));
        $this->assertTrue($connection->isClosed());
        $pool->close();
    }

    #[Test]
    public function perOriginLimitWaitsForRelease(): void
    {
        $pool = new ConnectionPool(
            new HttpClientOptions(maxConnectionsPerOrigin: 1, maxConnectionsTotal: 2),
            $this->loop,
        );
        $origin = new Origin('http', '127.0.0.1', 8080);
        $this->assertTrue($pool->tryReserve($origin));
        $this->assertFalse($pool->tryReserve($origin));

        $this->loop->delay(0.01, static function () use ($pool, $origin): void {
            $pool->releaseReservation($origin);
        });

        $future = async(static function () use ($pool, $origin): bool {
            $pool->waitForAvailability($origin, null);

            return $pool->tryReserve($origin);
        });

        $this->assertTrue($this->resolveFuture($future));
        $pool->releaseReservation($origin);
        $pool->close();
    }

    #[Test]
    public function waitersAreWokenInFifoOrderWithSingleSlot(): void
    {
        $pool = new ConnectionPool(
            new HttpClientOptions(maxConnectionsPerOrigin: 1, maxConnectionsTotal: 1),
            $this->loop,
        );
        $origin = new Origin('http', '127.0.0.1', 8080);
        self::assertTrue($pool->tryReserve($origin));
        $order = [];
        $futures = [];

        for ($index = 1; $index <= 3; $index++) {
            $futures[] = async(function () use ($pool, $origin, &$order, $index): void {
                $pool->waitForAvailability($origin, null);

                if (!$pool->tryReserve($origin)) {
                    throw new \RuntimeException('Waiter woke without available slot');
                }

                $order[] = $index;
                delay(0.005);
                $pool->releaseReservation($origin);
            });
        }

        $this->loop->delay(0.01, static function () use ($pool, $origin): void {
            $pool->releaseReservation($origin);
        });

        foreach ($futures as $future) {
            $this->resolveFuture($future);
        }

        self::assertSame([1, 2, 3], $order);
        $pool->close();
    }

    #[Test]
    public function waitingForConnectionCapacityTimesOut(): void
    {
        $pool = new ConnectionPool(
            new HttpClientOptions(maxConnectionsPerOrigin: 1),
            $this->loop,
        );
        $origin = new Origin('http', '127.0.0.1', 8080);
        $this->assertTrue($pool->tryReserve($origin));
        $future = async(static function () use ($pool, $origin): void {
            $pool->waitForAvailability($origin, hrtime(true) + 20_000_000);
        });

        try {
            $this->resolveFuture($future);
            $this->fail('Expected timeout while waiting for connection capacity');
        } catch (TransportException $error) {
            $this->assertTrue($error->isTimeout());
        }

        $pool->releaseReservation($origin);
        $pool->close();
    }

    #[Test]
    public function totalLimitEvictsIdleConnectionOfOtherOrigin(): void
    {
        $pool = new ConnectionPool(
            new HttpClientOptions(
                maxConnectionsPerOrigin: 1,
                maxConnectionsTotal: 1,
                idleSweepInterval: 0.0,
            ),
            $this->loop,
        );
        $originA = new Origin('http', '127.0.0.1', 8080);
        $originB = new Origin('http', '127.0.0.1', 8081);
        $connection = $this->createConnection();
        $this->assertTrue($pool->tryReserve($originA));
        $pool->trackReserved($connection, $originA);
        $pool->release($originA, $connection);

        $this->assertTrue($pool->tryReserve($originB));
        $this->assertTrue($connection->isClosed());
        $this->assertNull($pool->acquire($originA));
        $pool->releaseReservation($originB);
        $pool->close();
    }

    #[Test]
    public function sweepClosesExpiredIdleConnectionsAndCancelsTimerOnClose(): void
    {
        $pool = new ConnectionPool(
            new HttpClientOptions(
                idleTimeout: 0.02,
                idleSweepInterval: 0.01,
                maxConnectionsPerOrigin: 1,
            ),
            $this->loop,
        );
        $origin = new Origin('http', '127.0.0.1', 8080);
        $connection = $this->createConnection();
        $this->assertTrue($pool->tryReserve($origin));
        $pool->trackReserved($connection, $origin);
        $pool->release($origin, $connection);
        $this->assertFalse($this->loop->isIdle());

        $this->driveFor(0.08);
        $this->assertTrue($connection->isClosed());
        $this->assertTrue($pool->tryReserve($origin));
        $pool->releaseReservation($origin);

        $connection2 = $this->createConnection();
        $this->assertTrue($pool->tryReserve($origin));
        $pool->trackReserved($connection2, $origin);
        $pool->release($origin, $connection2);
        $this->assertFalse($this->loop->isIdle());
        $pool->close();
        $this->assertTrue($this->loop->isIdle());
        $this->assertTrue($connection2->isClosed());
    }
}
