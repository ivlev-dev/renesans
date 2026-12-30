<?php

declare(strict_types=1);

namespace Renesans\Database\Tests;

require_once __DIR__ . '/DatabaseTestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Coroutine\Deferred;
use Renesans\Coroutine\Future;
use Renesans\Database\ConnectionOptions;
use Renesans\Database\ConnectionPool;
use Renesans\Database\Exception\ConnectionException;
use Renesans\Database\Exception\CoroutineRequiredException;
use Renesans\Database\Exception\PoolTimeoutException;
use Renesans\Database\PoolOptions;
use Renesans\Database\Tests\Fixtures\FakeConnection;
use Renesans\Database\Tests\Fixtures\FakeDriver;
use Time\Duration;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\delay;

final class ConnectionPoolTest extends DatabaseTestCase
{
    private FakeDriver $driver;

    private ConnectionOptions $options;

    protected function setUp(): void
    {
        parent::setUp();
        $this->driver = new FakeDriver();
        $this->options = new ConnectionOptions('fake', database: 'test');
    }

    private function createPool(?PoolOptions $poolOptions = null): ConnectionPool
    {
        return new ConnectionPool($this->driver, $this->options, $poolOptions, $this->loop);
    }

    #[Test]
    public function itRequiresCoroutineForQuery(): void
    {
        $pool = $this->createPool();

        $this->expectException(CoroutineRequiredException::class);
        $pool->query('select 1');
    }

    #[Test]
    public function itRequiresCoroutineForTransactions(): void
    {
        $pool = $this->createPool();

        $this->expectException(CoroutineRequiredException::class);
        $pool->beginTransaction();
    }

    #[Test]
    public function itReusesIdleConnection(): void
    {
        $pool = $this->createPool();

        $first = $this->runInCoroutine(static fn (): mixed => $pool->query('select 1')->scalar());
        $second = $this->runInCoroutine(static fn (): mixed => $pool->query('select 2')->scalar());

        self::assertSame(1, $first);
        self::assertSame(1, $second);
        self::assertSame(1, $this->driver->connectCalls);
        self::assertSame(1, $this->driver->connections[0]->getId());
        self::assertCount(2, $this->driver->connections[0]->queries);
        self::assertSame(
            ['created' => 1, 'idle' => 1, 'active' => 0, 'waiting' => 0, 'closed' => false],
            $pool->stats(),
        );
    }

    #[Test]
    public function itExecutesStatementsAndExposesLastInsertId(): void
    {
        $pool = $this->createPool();

        $result = $this->runInCoroutine(static fn (): \Renesans\Database\Result => $pool->execute('insert into t values (?)', [1]));

        self::assertSame(1, $result->affectedRows());
        self::assertSame('id-1', $pool->lastInsertId());
        self::assertSame('id-1', $result->lastInsertId());
        self::assertSame('fake', $pool->getDriverName());
    }

    #[Test]
    public function itIsolatesLastInsertIdPerCoroutine(): void
    {
        $pool = $this->createPool(new PoolOptions(maxConnections: 2));
        $firstStarted = new Deferred($this->loop);
        $secondExecuted = new Deferred($this->loop);

        $this->driver->onConnection = static function (FakeConnection $connection) use (
            $firstStarted,
            $secondExecuted,
        ): void {
            $connection->onExecute = static function (FakeConnection $conn, string $sql) use (
                $firstStarted,
                $secondExecuted,
            ): void {
                if ($sql !== 'insert into a values (1)') {
                    $secondExecuted->resolve();

                    return;
                }

                $firstStarted->resolve();
                $secondExecuted->getFuture()->await();
            };
        };

        $first = async(static function () use ($pool): array {
            $result = $pool->execute('insert into a values (1)');

            return [$result->lastInsertId(), $pool->lastInsertId()];
        });
        $second = async(static function () use ($pool, $firstStarted): array {
            $firstStarted->getFuture()->await();

            $result = $pool->execute('insert into b values (2)');

            return [$result->lastInsertId(), $pool->lastInsertId()];
        });

        [$firstIds, $secondIds] = $this->awaitFuture(Future::all([$first, $second]));

        self::assertSame(['id-1', 'id-1'], $firstIds);
        self::assertSame(['id-2', 'id-2'], $secondIds);
        self::assertSame(2, $this->driver->connectCalls);
        self::assertSame(2, $pool->stats()['idle']);
    }

    #[Test]
    public function itDoesNotLeakLastInsertIdBetweenCoroutinesAndKeepsOutsideFallback(): void
    {
        $pool = $this->createPool();

        $this->runInCoroutine(static function () use ($pool): void {
            $result = $pool->execute('insert into t values (1)');

            self::assertSame('id-1', $result->lastInsertId());
            self::assertSame('id-1', $pool->lastInsertId());
        });

        self::assertSame('id-1', $pool->lastInsertId());

        $this->runInCoroutine(static function () use ($pool): void {
            self::assertNull($pool->lastInsertId());
        });
    }

    #[Test]
    public function itReturnsPoolAsDriverNameWhenDriverNameIsEmpty(): void
    {
        $this->driver = new FakeDriver('');
        $pool = $this->createPool();

        self::assertSame('pool', $pool->getDriverName());
    }

    #[Test]
    public function itWaitsWhenMaxConnectionsReachedAndReleasesWaiter(): void
    {
        $pool = $this->createPool(new PoolOptions(maxConnections: 1));
        $queryCalls = 0;
        $this->driver->onConnection = static function (FakeConnection $connection) use (&$queryCalls): void {
            $connection->onQuery = static function () use (&$queryCalls): void {
                $queryCalls++;

                if ($queryCalls === 1) {
                    delay(0.05);
                }
            };
        };

        $first = async(static fn (): mixed => $pool->query('select 1')->scalar());
        $second = async(static fn (): mixed => $pool->query('select 2')->scalar());
        $maxWaiting = 0;

        $results = $this->awaitFutureWithProbe(
            Future::all([$first, $second]),
            static function () use ($pool, &$maxWaiting): void {
                $maxWaiting = max($maxWaiting, $pool->stats()['waiting']);
            },
        );

        self::assertSame([1, 1], array_values($results));
        self::assertGreaterThanOrEqual(1, $maxWaiting);
        self::assertSame(1, $this->driver->connectCalls);
        self::assertSame(
            ['created' => 1, 'idle' => 1, 'active' => 0, 'waiting' => 0, 'closed' => false],
            $pool->stats(),
        );
    }

    #[Test]
    public function itThrowsPoolTimeoutWhenAcquireTimesOut(): void
    {
        $pool = $this->createPool(new PoolOptions(maxConnections: 1, acquireTimeout: 0.05));
        $queryCalls = 0;
        $this->driver->onConnection = static function (FakeConnection $connection) use (&$queryCalls): void {
            $connection->onQuery = static function () use (&$queryCalls): void {
                $queryCalls++;

                if ($queryCalls === 1) {
                    delay(0.25);
                }
            };
        };

        $first = async(static fn (): mixed => $pool->query('select 1')->scalar());
        $second = async(static fn (): mixed => $pool->query('select 2')->scalar());

        try {
            $this->awaitFuture($second);
            self::fail('Expected PoolTimeoutException');
        } catch (PoolTimeoutException) {
            self::addToAssertionCount(1);
        }

        $value = $this->awaitFuture($first);
        self::assertSame(1, $value);
        self::assertSame(0, $pool->stats()['waiting']);
        self::assertSame(1, $pool->stats()['idle']);
    }

    #[Test]
    public function itGivesDifferentConnectionsToParallelTransactions(): void
    {
        $pool = $this->createPool(new PoolOptions(maxConnections: 2));

        $runTransaction = static function () use ($pool): int {
            return $pool->transaction(static function (ConnectionPool $transactionPool): int {
                $first = $transactionPool->query('select conn')->scalar();
                delay(0.02);
                $second = $transactionPool->query('select conn')->scalar();
                self::assertSame($first, $second);

                return (int) $first;
            });
        };

        $first = async($runTransaction);
        $second = async($runTransaction);
        $ids = $this->awaitFuture(Future::all([$first, $second]));

        self::assertNotSame($ids[0], $ids[1]);
        self::assertSame(2, $this->driver->connectCalls);
        self::assertSame(2, $pool->stats()['idle']);
        self::assertSame(0, $pool->stats()['active']);
    }

    #[Test]
    public function itCommitsAndReleasesConnection(): void
    {
        $pool = $this->createPool();

        $result = $this->runInCoroutine(static function () use ($pool): string {
            return $pool->transaction(static function (ConnectionPool $transactionPool): string {
                self::assertTrue($transactionPool->inTransaction());
                $transactionPool->execute('insert into t values (?)', [1]);

                return 'done';
            });
        });

        self::assertSame('done', $result);
        $connection = $this->driver->connections[0];
        self::assertSame(['begin', 'execute:insert into t values (?)', 'commit'], $connection->calls);
        self::assertSame(
            ['created' => 1, 'idle' => 1, 'active' => 0, 'waiting' => 0, 'closed' => false],
            $pool->stats(),
        );

        $this->runInCoroutine(static function () use ($pool): void {
            self::assertFalse($pool->inTransaction());
        });
    }

    #[Test]
    public function itRollsBackOnExceptionAndReleasesConnection(): void
    {
        $pool = $this->createPool();

        try {
            $this->runInCoroutine(static function () use ($pool): void {
                $pool->transaction(static function (ConnectionPool $transactionPool): void {
                    $transactionPool->query('select 1');
                    throw new \RuntimeException('boom');
                });
            });
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException $error) {
            self::assertSame('boom', $error->getMessage());
        }

        $connection = $this->driver->connections[0];
        self::assertSame(['begin', 'query:select 1', 'rollback'], $connection->calls);
        self::assertSame(1, $pool->stats()['idle']);
        self::assertSame(0, $pool->stats()['active']);
        self::assertSame(1, $this->driver->connectCalls);

        $this->runInCoroutine(static function () use ($pool): void {
            self::assertFalse($pool->inTransaction());
        });
    }

    #[Test]
    public function itUsesSamePinnedConnectionForNestedTransactions(): void
    {
        $pool = $this->createPool();

        $result = $this->runInCoroutine(static function () use ($pool): string {
            return $pool->transaction(static function (ConnectionPool $transactionPool): string {
                $transactionPool->query('outer');

                return $transactionPool->transaction(static function (ConnectionPool $innerPool): string {
                    $innerPool->execute('inner');

                    return 'nested';
                });
            });
        });

        self::assertSame('nested', $result);
        self::assertSame(1, $this->driver->connectCalls);
        $connection = $this->driver->connections[0];
        self::assertSame(
            ['begin', 'query:outer', 'begin', 'execute:inner', 'commit', 'commit'],
            $connection->calls,
        );
        self::assertSame(1, $pool->stats()['idle']);
        self::assertSame(0, $pool->stats()['active']);
    }

    #[Test]
    public function itManagesFacadeTransactionDepth(): void
    {
        $pool = $this->createPool();

        $this->runInCoroutine(static function () use ($pool): void {
            $pool->beginTransaction();
            self::assertTrue($pool->inTransaction());
            $pool->beginTransaction();
            $pool->execute('update t set a = 1');
            $pool->rollBack();
            self::assertTrue($pool->inTransaction());
            $pool->rollBack();
            self::assertFalse($pool->inTransaction());
        });

        $connection = $this->driver->connections[0];
        self::assertSame(
            ['begin', 'begin', 'execute:update t set a = 1', 'rollback', 'rollback'],
            $connection->calls,
        );
        self::assertSame(1, $pool->stats()['idle']);
        self::assertSame(0, $pool->stats()['active']);
    }

    #[Test]
    public function itRecreatesConnectionAfterIdleTimeout(): void
    {
        $pool = $this->createPool(new PoolOptions(maxConnections: 1, idleTimeout: 0.02));

        [$firstId, $secondId] = $this->runInCoroutine(static function () use ($pool): array {
            $first = $pool->query('select 1')->scalar();
            delay(0.05);
            $second = $pool->query('select 2')->scalar();

            return [$first, $second];
        });

        self::assertSame(1, $firstId);
        self::assertSame(2, $secondId);
        self::assertSame(2, $this->driver->connectCalls);
        self::assertTrue($this->driver->connections[0]->isClosed());
        self::assertFalse($this->driver->connections[1]->isClosed());
        self::assertSame(1, $pool->stats()['created']);
        self::assertSame(1, $pool->stats()['idle']);
    }

    #[Test]
    public function itRecreatesConnectionAfterMaxLifetime(): void
    {
        $pool = $this->createPool(new PoolOptions(maxConnections: 1, idleTimeout: 60.0, maxLifetime: 0.02));

        [$firstId, $secondId] = $this->runInCoroutine(static function () use ($pool): array {
            $first = $pool->query('select 1')->scalar();
            delay(0.05);
            $second = $pool->query('select 2')->scalar();

            return [$first, $second];
        });

        self::assertSame(1, $firstId);
        self::assertSame(2, $secondId);
        self::assertSame(2, $this->driver->connectCalls);
        self::assertTrue($this->driver->connections[0]->isClosed());
        self::assertSame(1, $pool->stats()['created']);
    }

    #[Test]
    public function itEnforcesMaxIdleConnections(): void
    {
        $pool = $this->createPool(new PoolOptions(maxConnections: 3, maxIdle: 1));

        $results = $this->runInCoroutine(static function () use ($pool): array {
            $futures = [
                async(static fn (): mixed => $pool->transaction(static function (ConnectionPool $p): mixed {
                    delay(0.02);

                    return $p->query('select 1')->scalar();
                })),
                async(static fn (): mixed => $pool->transaction(static function (ConnectionPool $p): mixed {
                    delay(0.02);

                    return $p->query('select 2')->scalar();
                })),
            ];

            return Future::all($futures)->await();
        });

        self::assertCount(2, $results);
        self::assertSame(2, $this->driver->connectCalls);
        self::assertSame(1, $pool->stats()['idle']);
        self::assertSame(1, $pool->stats()['created']);
        $closedCount = 0;

        foreach ($this->driver->connections as $connection) {
            if ($connection->isClosed()) {
                $closedCount++;
            }
        }

        self::assertSame(1, $closedCount);
    }

    #[Test]
    public function itClosesIdleConnectionsAndRejectsFurtherOperations(): void
    {
        $pool = $this->createPool();
        $this->runInCoroutine(static fn (): mixed => $pool->query('select 1'));

        $connection = $this->driver->connections[0];
        $pool->close();
        $pool->close();

        self::assertTrue($pool->isClosed());
        self::assertTrue($connection->isClosed());
        self::assertSame(
            ['created' => 0, 'idle' => 0, 'active' => 0, 'waiting' => 0, 'closed' => true],
            $pool->stats(),
        );

        try {
            $this->runInCoroutine(static fn (): mixed => $pool->query('select 2'));
            self::fail('Expected ConnectionException');
        } catch (ConnectionException) {
            self::addToAssertionCount(1);
        }
    }

    #[Test]
    public function itClosesPinnedConnectionsAndClearsPinsOnPoolClose(): void
    {
        $pool = $this->createPool();

        $this->runInCoroutine(static function () use ($pool): void {
            $pool->beginTransaction();
            $pool->query('select 1');
            self::assertTrue($pool->inTransaction());
            self::assertSame(1, $pool->stats()['active']);

            $pool->close();

            self::assertFalse($pool->inTransaction());
            self::assertSame(
                ['created' => 0, 'idle' => 0, 'active' => 0, 'waiting' => 0, 'closed' => true],
                $pool->stats(),
            );
        });

        $connection = $this->driver->connections[0];
        self::assertTrue($connection->isClosed());
        self::assertSame(['begin', 'query:select 1', 'close'], $connection->calls);

        $pool->close();
        self::assertSame(
            ['created' => 0, 'idle' => 0, 'active' => 0, 'waiting' => 0, 'closed' => true],
            $pool->stats(),
        );
    }

    #[Test]
    public function itReleasesPinnedTransactionWhenPoolClosedConcurrently(): void
    {
        $pool = $this->createPool(new PoolOptions(maxConnections: 1));
        $release = new Deferred($this->loop);

        $future = async(static function () use ($pool, $release): string {
            $pool->beginTransaction();
            $pool->query('select 1');
            self::assertTrue($pool->inTransaction());
            $release->getFuture()->await();

            try {
                $pool->commit();
            } catch (ConnectionException $error) {
                return $error->getMessage();
            }

            return 'committed';
        });

        $deadline = hrtime(true) + 1_000_000_000;

        while ($pool->stats()['active'] === 0) {
            if (hrtime(true) >= $deadline) {
                self::fail('Pool did not pin a transaction connection in time');
            }

            $this->loop->runOnce(Duration::fromMilliseconds(2));
        }

        self::assertSame(1, $pool->stats()['active']);

        $pool->close();
        self::assertSame(
            ['created' => 0, 'idle' => 0, 'active' => 0, 'waiting' => 0, 'closed' => true],
            $pool->stats(),
        );
        self::assertTrue($this->driver->connections[0]->isClosed());

        $release->resolve();
        self::assertSame('Connection pool is closed', $this->awaitFuture($future));
        self::assertSame(['begin', 'query:select 1', 'close'], $this->driver->connections[0]->calls);
    }

    #[Test]
    public function itClosesActiveConnectionWhenReleasedAfterPoolClose(): void
    {
        $pool = $this->createPool(new PoolOptions(maxConnections: 1));
        $this->driver->onConnection = static function (FakeConnection $connection): void {
            $connection->onQuery = static function (): void {
                delay(0.05);
            };
        };

        $future = async(static fn (): mixed => $pool->query('select 1')->scalar());
        $deadline = hrtime(true) + 1_000_000_000;

        while ($pool->stats()['active'] === 0) {
            if (hrtime(true) >= $deadline) {
                self::fail('Pool did not acquire a connection in time');
            }

            $this->loop->runOnce(Duration::fromMilliseconds(2));
        }

        $pool->close();
        self::assertSame(1, $pool->stats()['active']);
        self::assertSame(0, $pool->stats()['idle']);

        self::assertSame(1, $this->awaitFuture($future));
        self::assertTrue($this->driver->connections[0]->isClosed());
        self::assertSame(
            ['created' => 0, 'idle' => 0, 'active' => 0, 'waiting' => 0, 'closed' => true],
            $pool->stats(),
        );
    }

    #[Test]
    public function itReplacesClosedConnectionOnAcquire(): void
    {
        $pool = $this->createPool();
        $this->runInCoroutine(static fn (): mixed => $pool->query('select 1'));
        $this->driver->connections[0]->close();

        $value = $this->runInCoroutine(static fn (): mixed => $pool->query('select 2')->scalar());

        self::assertSame(2, $value);
        self::assertSame(2, $this->driver->connectCalls);
        self::assertSame(1, $pool->stats()['created']);
    }

    #[Test]
    public function itDiscardsConnectionWhenQueryThrowsConnectionException(): void
    {
        $pool = $this->createPool();
        $this->driver->onConnection = static function (FakeConnection $connection): void {
            $connection->failQueryWith = new ConnectionException('connection lost');
        };

        try {
            $this->runInCoroutine(static fn (): mixed => $pool->query('select 1'));
            self::fail('Expected ConnectionException');
        } catch (ConnectionException $error) {
            self::assertSame('connection lost', $error->getMessage());
        }

        self::assertSame(
            ['created' => 0, 'idle' => 0, 'active' => 0, 'waiting' => 0, 'closed' => false],
            $pool->stats(),
        );
        self::assertTrue($this->driver->connections[0]->isClosed());

        $this->driver->onConnection = null;
        $second = $this->runInCoroutine(static fn (): mixed => $pool->query('select 2')->scalar());
        self::assertSame(2, $second);
        self::assertSame(2, $this->driver->connectCalls);
    }

    #[Test]
    public function itDiscardsPinnedConnectionWhenQueryThrowsConnectionException(): void
    {
        $pool = $this->createPool();
        $this->driver->onConnection = static function (FakeConnection $connection): void {
            $connection->failQueryWith = new ConnectionException('connection lost');
        };

        try {
            $this->runInCoroutine(static function () use ($pool): void {
                $pool->transaction(static function (ConnectionPool $transactionPool): void {
                    $transactionPool->query('select 1');
                });
            });
            self::fail('Expected ConnectionException');
        } catch (ConnectionException $error) {
            self::assertSame('connection lost', $error->getMessage());
        }

        self::assertTrue($this->driver->connections[0]->isClosed());
        self::assertSame(
            ['created' => 0, 'idle' => 0, 'active' => 0, 'waiting' => 0, 'closed' => false],
            $pool->stats(),
        );

        $this->runInCoroutine(static function () use ($pool): void {
            self::assertFalse($pool->inTransaction());
        });
    }

    #[Test]
    public function itWrapsConnectErrorsIntoConnectionException(): void
    {
        $pool = $this->createPool();
        $this->driver->connectError = new \RuntimeException('refused');

        try {
            $this->runInCoroutine(static fn (): mixed => $pool->query('select 1'));
            self::fail('Expected ConnectionException');
        } catch (ConnectionException $error) {
            self::assertStringContainsString('refused', $error->getMessage());
            self::assertInstanceOf(\RuntimeException::class, $error->getPrevious());
        }

        self::assertSame(0, $pool->stats()['created']);
    }

    #[Test]
    public function itPinsExclusiveConnectionUntilUnpin(): void
    {
        $pool = $this->createPool(new PoolOptions(maxConnections: 1, maxIdle: 0));
        $pinnedIds = [];

        $first = async(function () use ($pool, &$pinnedIds): int {
            $pool->pin();

            try {
                $pinnedIds[] = (int) $pool->query('select first')->scalar();
                self::assertSame(1, $pool->stats()['active']);
                self::assertSame(1, $pool->stats()['created']);
                self::assertFalse($this->driver->connections[0]->isClosed());
                delay(0.05);
                $pinnedIds[] = (int) $pool->query('select second')->scalar();
                self::assertSame(1, $this->driver->connectCalls);

                return $pinnedIds[1];
            } finally {
                $pool->unpin();
            }
        });
        $second = async(function () use ($pool): int {
            delay(0.01);

            return (int) $pool->query('select queued')->scalar();
        });

        [$firstId, $waiterId] = array_values($this->awaitFuture(Future::all([$first, $second])));

        self::assertSame([1, 1], $pinnedIds);
        self::assertSame(1, $firstId);
        self::assertSame(1, $waiterId);
        self::assertSame(1, $this->driver->connectCalls);
        self::assertTrue($this->driver->connections[0]->isClosed());
        self::assertSame(
            ['created' => 0, 'idle' => 0, 'active' => 0, 'waiting' => 0, 'closed' => false],
            $pool->stats(),
        );
    }

    #[Test]
    public function itReferenceCountsPinsAndReleasesAfterTransaction(): void
    {
        $pool = $this->createPool(new PoolOptions(maxIdle: 0));
        $transactionResult = [];

        $this->runInCoroutine(function () use ($pool, &$transactionResult): void {
            $pool->pin();
            $pool->pin();
            self::assertSame(1, $pool->stats()['active']);

            $pool->unpin();
            self::assertSame(1, $pool->stats()['active']);

            $pool->transaction(static function (ConnectionPool $transactionPool) use (&$transactionResult): void {
                $transactionResult = [
                    (int) $transactionPool->query('select inside')->scalar(),
                    $transactionPool->inTransaction(),
                ];
            });

            self::assertSame([1, true], $transactionResult);
            self::assertSame(1, $pool->stats()['active']);
            self::assertSame(1, $this->driver->connectCalls);
            self::assertFalse($this->driver->connections[0]->isClosed());

            $pool->unpin();
            self::assertSame(0, $pool->stats()['active']);
            self::assertTrue($this->driver->connections[0]->isClosed());
        });
    }

    #[Test]
    public function itWakesWaitersWithErrorWhenClosed(): void
    {
        $pool = $this->createPool(new PoolOptions(maxConnections: 1, acquireTimeout: 5.0));
        $queryCalls = 0;
        $this->driver->onConnection = static function (FakeConnection $connection) use (&$queryCalls): void {
            $connection->onQuery = static function () use (&$queryCalls): void {
                $queryCalls++;

                if ($queryCalls === 1) {
                    delay(0.1);
                }
            };
        };

        $first = async(static fn (): mixed => $pool->query('select 1')->scalar());
        $second = async(static fn (): mixed => $pool->query('select 2')->scalar());

        $deadline = hrtime(true) + 1_000_000_000;

        while ($pool->stats()['waiting'] === 0) {
            if (hrtime(true) >= $deadline) {
                self::fail('Waiter did not register in time');
            }

            $this->loop->runOnce(Duration::fromMilliseconds(2));
        }

        $pool->close();

        try {
            $this->awaitFuture($second);
            self::fail('Expected ConnectionException');
        } catch (ConnectionException) {
            self::addToAssertionCount(1);
        }

        $this->awaitFuture($first);
        self::assertSame(0, $pool->stats()['waiting']);
        self::assertSame(0, $pool->stats()['idle']);
        self::assertSame(0, $pool->stats()['active']);
    }
}
