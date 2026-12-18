<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\EventLoop\EventLoop;
use Renesans\Http\Client\HttpClientOptions;
use Renesans\Http\Client\Internal\Connection;
use Renesans\Http\Client\Internal\ConnectionPool;
use Renesans\Http\Client\Internal\Origin;
use Renesans\Http\Client\Internal\TimeoutManager;

final class ConnectionPoolTest extends TestCase
{
    private EventLoop $loop;

    private TimeoutManager $timeouts;

    /** @var list<array{0: resource, 1: resource}> */
    private array $pairs = [];

    protected function setUp(): void
    {
        $this->loop = new EventLoop();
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
    }

    private function createConnection(): Connection
    {
        $pair = \stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        $this->assertIsArray($pair);
        $this->pairs[] = $pair;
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
}
