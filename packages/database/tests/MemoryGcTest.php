<?php

declare(strict_types=1);

namespace Renesans\Database\Tests;

require_once __DIR__ . '/DatabaseTestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Database\ConnectionOptions;
use Renesans\Database\ConnectionPool;
use Renesans\Database\Exception\ConnectionException;
use Renesans\Database\PoolOptions;
use Renesans\Database\Tests\Fixtures\FakeDriver;

use function Renesans\Coroutine\async;

final class MemoryGcTest extends DatabaseTestCase
{
    private FakeDriver $driver;

    private ConnectionOptions $options;

    protected function setUp(): void
    {
        parent::setUp();
        $this->driver = new FakeDriver();
        $this->options = new ConnectionOptions('fake', database: 'test');
    }

    #[Test]
    public function closingPoolReleasesIdleConnections(): void
    {
        $pool = new ConnectionPool($this->driver, $this->options, new PoolOptions(maxConnections: 2), $this->loop);
        $this->runInCoroutine(static fn (): mixed => $pool->query('select 1')->scalar());
        $connection = $this->driver->connections[0];
        $this->driver->connections = [];
        $weak = \WeakReference::create($connection);
        unset($connection);
        $this->assertNotNull($weak->get());
        $pool->close();
        $this->assertNull($weak->get());
        $this->assertSame(
            ['created' => 0, 'idle' => 0, 'active' => 0, 'waiting' => 0, 'closed' => true],
            $pool->stats(),
        );
    }

    #[Test]
    public function longQueryChurnLeavesNoCollectableCycles(): void
    {
        \gc_collect_cycles();
        $pool = new ConnectionPool($this->driver, $this->options, new PoolOptions(maxConnections: 2, maxIdle: 2), $this->loop);
        $lastScalar = null;
        $this->runInCoroutine(static function () use ($pool, &$lastScalar): void {
            for ($i = 0; $i < 3_000; $i++) {
                $lastScalar = $pool->query('select 1')->scalar();
            }
        });
        self::assertSame(1, $lastScalar);
        $this->assertSame(1, $this->driver->connectCalls);
        $this->assertSame(1, $pool->stats()['idle']);
        $pool->close();
        $this->assertSame(0, \gc_collect_cycles());
    }

    #[Test]
    public function closingPoolReleasesPendingWaiters(): void
    {
        $pool = new ConnectionPool($this->driver, $this->options, new PoolOptions(maxConnections: 1), $this->loop);
        $this->driver->onConnection = static function ($connection): void {
            $connection->onQuery = static function (): void {
                \Renesans\Coroutine\delay(0.05);
            };
        };
        $first = async(static fn (): mixed => $pool->query('select 1')->scalar());
        $second = async(static fn (): mixed => $pool->query('select 2')->scalar());
        $deadline = \hrtime(true) + 1_000_000_000;

        while ($pool->stats()['waiting'] === 0) {
            if (\hrtime(true) >= $deadline) {
                $this->fail('Pool waiter was not registered in time');
            }

            $this->loop->runOnce(\Time\Duration::fromMilliseconds(1));
        }

        $pool->close();

        try {
            $this->awaitFuture($second);
            $this->fail('Expected ConnectionException');
        } catch (ConnectionException) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame(1, $this->awaitFuture($first));
        unset($first, $second);
        $this->assertSame(0, $pool->stats()['waiting']);
        $this->assertSame(0, \gc_collect_cycles());
    }
}
