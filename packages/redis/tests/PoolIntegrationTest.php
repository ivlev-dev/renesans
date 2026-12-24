<?php

declare(strict_types=1);

namespace Renesans\Redis\Tests;

require_once __DIR__ . '/RedisTestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Redis\Exception\CommandException;
use Renesans\Redis\Exception\ConnectionException;
use Renesans\Redis\Exception\CoroutineRequiredException;
use Renesans\Redis\Exception\PoolTimeoutException;
use Renesans\Redis\RedisConnection;
use Renesans\Redis\RedisPool;
use Renesans\Redis\RedisPoolOptions;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\delay;

final class PoolIntegrationTest extends RedisTestCase
{
    /**
     * @param array<string, mixed>|null $options
     */
    private function createPool(?RedisPoolOptions $poolOptions = null, ?array $options = null): RedisPool
    {
        return $this->trackPool(
            new RedisPool($this->redisOptions($options ?? []), $poolOptions ?? new RedisPoolOptions(), $this->loop),
        );
    }

    #[Test]
    public function poolOperationsRequireCoroutine(): void
    {
        $pool = $this->createPool();

        try {
            $pool->acquire();
            self::fail('Expected CoroutineRequiredException for acquire');
        } catch (CoroutineRequiredException) {
            self::addToAssertionCount(1);
        }

        try {
            $pool->withConnection(static fn (): mixed => null);
            self::fail('Expected CoroutineRequiredException for withConnection');
        } catch (CoroutineRequiredException) {
            self::addToAssertionCount(1);
        }

        try {
            self::assertFalse($pool->stats()['closed']);
            $pool->close();
            $pool->acquire();
            self::fail('Expected CoroutineRequiredException after close');
        } catch (CoroutineRequiredException) {
            self::addToAssertionCount(1);
        }
    }

    #[Test]
    public function reusesIdleConnection(): void
    {
        $pool = $this->createPool(new RedisPoolOptions(maxConnections: 2));
        $key = $this->key('reuse');

        $first = $this->runInCoroutine(function () use ($pool, $key): RedisConnection {
            $connection = $pool->acquire();
            $connection->command('SET', $key, 'value');
            $pool->release($connection);

            return $connection;
        });

        self::assertSame(
            ['created' => 1, 'idle' => 1, 'active' => 0, 'waiting' => 0, 'closed' => false],
            $pool->stats(),
        );

        $second = $this->runInCoroutine(function () use ($pool, $key): array {
            $connection = $pool->acquire();
            $value = $connection->command('GET', $key);
            $pool->release($connection);

            return ['connection' => $connection, 'value' => $value];
        });

        self::assertSame($first, $second['connection']);
        self::assertSame('value', $second['value']);
        self::assertSame(1, $pool->stats()['created']);
        self::assertSame(1, $pool->stats()['idle']);
    }

    #[Test]
    public function waitsForFreeConnectionWhenLimitReached(): void
    {
        $pool = $this->createPool(new RedisPoolOptions(maxConnections: 1));
        $held = $this->runInCoroutine(fn (): RedisConnection => $pool->acquire());

        $initialStats = $pool->stats();
        self::assertSame(
            ['created' => 1, 'idle' => 0, 'active' => 1, 'waiting' => 0, 'closed' => false],
            $initialStats,
        );

        $waiter = async(fn (): RedisConnection => $pool->acquire());
        $this->pumpUntil(static function () use ($pool): bool {
            $stats = $pool->stats();

            return $stats['waiting'] === 1;
        });

        $this->runInCoroutine(function () use ($pool, $held): void {
            $connection = $held;
            $connection->command('PING');
            $pool->release($connection);
        });

        $acquired = $this->awaitFuture($waiter, 2.0);

        self::assertSame($held, $acquired);
        self::assertTrue($pool->stats()['active'] === 1);
        self::assertSame(0, $pool->stats()['waiting']);

        $this->runInCoroutine(function () use ($pool, $acquired): void {
            $pool->release($acquired);
        });

        self::assertSame(
            ['created' => 1, 'idle' => 1, 'active' => 0, 'waiting' => 0, 'closed' => false],
            $pool->stats(),
        );
    }

    #[Test]
    public function throwsPoolTimeoutExceptionWhenNoConnectionBecomesFree(): void
    {
        $pool = $this->createPool(new RedisPoolOptions(maxConnections: 1, acquireTimeout: 0.2));
        $held = $this->runInCoroutine(fn (): RedisConnection => $pool->acquire());
        $startedAt = hrtime(true);
        $waiter = async(fn (): RedisConnection => $pool->acquire());

        try {
            $this->awaitFuture($waiter, 2.0);
            self::fail('Expected PoolTimeoutException');
        } catch (PoolTimeoutException) {
            self::addToAssertionCount(1);
        }

        $elapsed = (hrtime(true) - $startedAt) / 1_000_000_000;
        self::assertGreaterThanOrEqual(0.15, $elapsed);
        self::assertLessThan(1.5, $elapsed);
        self::assertSame(0, $pool->stats()['waiting']);
        self::assertSame(1, $pool->stats()['active']);

        $this->runInCoroutine(function () use ($pool, $held): void {
            $pool->release($held);
        });

        self::assertSame(1, $pool->stats()['idle']);
    }

    #[Test]
    public function withConnectionReleasesConnectionOnSuccessAndCommandError(): void
    {
        $pool = $this->createPool(new RedisPoolOptions(maxConnections: 1));
        $key = $this->key('with');

        $value = $this->runInCoroutine(
            static fn (): mixed => $pool->withConnection(
                static fn (\Renesans\Redis\RedisConnection $connection): mixed => $connection->command('SET', $key, 'v'),
            ),
        );
        self::assertSame('OK', $value);

        try {
            $this->runInCoroutine(
                static fn (): mixed => $pool->withConnection(
                    static fn (\Renesans\Redis\RedisConnection $connection): mixed => $connection->command('NOSUCHCOMMAND_XYZ'),
                ),
            );
            self::fail('Expected CommandException');
        } catch (CommandException) {
            self::addToAssertionCount(1);
        }

        self::assertSame(1, $pool->stats()['created']);
        self::assertSame(1, $pool->stats()['idle']);

        $this->runInCoroutine(static function () use ($pool, $key): void {
            $value = $pool->withConnection(
                static fn (\Renesans\Redis\RedisConnection $connection): mixed => $connection->command('GET', $key),
            );
            self::assertSame('v', $value);
        });
    }

    #[Test]
    public function withConnectionDiscardsConnectionOnConnectionFailure(): void
    {
        $pool = $this->createPool(new RedisPoolOptions(maxConnections: 1), ['command_timeout' => 0.25]);

        try {
            $this->runInCoroutine(
                static fn (): mixed => $pool->withConnection(
                    static fn (\Renesans\Redis\RedisConnection $connection): mixed => $connection->command(
                        'BLPOP',
                        'renesans:redis:test:missing:list',
                        5,
                    ),
                ),
            );
            self::fail('Expected connection failure');
        } catch (ConnectionException) {
            self::addToAssertionCount(1);
        }

        self::assertSame(
            ['created' => 0, 'idle' => 0, 'active' => 0, 'waiting' => 0, 'closed' => false],
            $pool->stats(),
        );

        $result = $this->runInCoroutine(
            static fn (): mixed => $pool->withConnection(
                static fn (\Renesans\Redis\RedisConnection $connection): mixed => $connection->command('PING'),
            ),
        );
        self::assertSame('PONG', $result);
        self::assertSame(1, $pool->stats()['created']);
    }

    #[Test]
    public function expiresIdleConnectionsAfterIdleTimeout(): void
    {
        $pool = $this->createPool(new RedisPoolOptions(maxConnections: 2, idleTimeout: 0.05));

        $first = $this->runInCoroutine(function () use ($pool): \Renesans\Redis\RedisConnection {
            $connection = $pool->acquire();
            $connection->command('PING');
            $pool->release($connection);

            return $connection;
        });

        $this->runInCoroutine(static function (): void {
            delay(0.12);
        });

        $second = $this->runInCoroutine(function () use ($pool): \Renesans\Redis\RedisConnection {
            $connection = $pool->acquire();
            $connection->command('PING');
            $pool->release($connection);

            return $connection;
        });

        self::assertNotSame($first, $second);
        self::assertTrue($first->isClosed());
        self::assertFalse($second->isClosed());
        self::assertSame(1, $pool->stats()['created']);
        self::assertSame(1, $pool->stats()['idle']);
    }

    #[Test]
    public function evictsIdleConnectionsAboveMaxIdle(): void
    {
        $pool = $this->createPool(new RedisPoolOptions(maxConnections: 3, maxIdle: 1));

        $connections = $this->runInCoroutine(function () use ($pool): array {
            $first = $pool->acquire();
            $first->command('PING');
            $second = $pool->acquire();
            $second->command('PING');
            $pool->release($first);
            $pool->release($second);

            return [$first, $second];
        });

        self::assertSame(
            ['created' => 1, 'idle' => 1, 'active' => 0, 'waiting' => 0, 'closed' => false],
            $pool->stats(),
        );
        self::assertTrue($connections[0]->isClosed());
        self::assertFalse($connections[1]->isClosed());
    }

    #[Test]
    public function closeClosesIdleConnectionsAndRejectsNewAcquires(): void
    {
        $pool = $this->createPool();

        $this->runInCoroutine(static function () use ($pool): void {
            $connection = $pool->acquire();
            $connection->command('PING');
            $pool->release($connection);
        });

        self::assertSame(1, $pool->stats()['idle']);
        $pool->close();

        self::assertSame(
            ['created' => 0, 'idle' => 0, 'active' => 0, 'waiting' => 0, 'closed' => true],
            $pool->stats(),
        );

        try {
            $this->runInCoroutine(static fn (): mixed => $pool->acquire());
            self::fail('Expected ConnectionException after pool close');
        } catch (ConnectionException) {
            self::addToAssertionCount(1);
        }
    }

    #[Test]
    public function closeFailsWaitingCoroutinesAndClosesActiveOnRelease(): void
    {
        $pool = $this->createPool(new RedisPoolOptions(maxConnections: 1));
        $held = $this->runInCoroutine(fn (): \Renesans\Redis\RedisConnection => $pool->acquire());
        $waiter = async(fn (): \Renesans\Redis\RedisConnection => $pool->acquire());
        $this->pumpUntil(static fn (): bool => $pool->stats()['waiting'] === 1);

        $pool->close();

        try {
            $this->awaitFuture($waiter, 2.0);
            self::fail('Expected ConnectionException for waiter');
        } catch (ConnectionException) {
            self::addToAssertionCount(1);
        }

        self::assertSame(0, $pool->stats()['waiting']);
        self::assertTrue($pool->stats()['closed']);

        $this->runInCoroutine(static function () use ($pool, $held): void {
            $pool->release($held);
        });

        self::assertTrue($held->isClosed());
        self::assertSame(0, $pool->stats()['created']);
        self::assertSame(0, $pool->stats()['active']);
    }

    #[Test]
    public function doubleReleaseDoesNotDuplicateIdleEntriesOrDecrementActive(): void
    {
        $pool = $this->createPool(new RedisPoolOptions(maxConnections: 2));

        $connections = $this->runInCoroutine(function () use ($pool): array {
            $first = $pool->acquire();
            $second = $pool->acquire();
            $pool->release($first);
            $pool->release($first);

            return [$first, $second];
        });

        self::assertSame(
            ['created' => 2, 'idle' => 1, 'active' => 1, 'waiting' => 0, 'closed' => false],
            $pool->stats(),
        );

        $this->runInCoroutine(function () use ($pool, $connections): void {
            $pool->release($connections[1]);
        });

        self::assertSame(
            ['created' => 2, 'idle' => 2, 'active' => 0, 'waiting' => 0, 'closed' => false],
            $pool->stats(),
        );

        $acquired = $this->runInCoroutine(fn (): RedisConnection => $pool->acquire());
        self::assertTrue($acquired === $connections[0] || $acquired === $connections[1]);
        $this->runInCoroutine(function () use ($pool, $acquired): void {
            $pool->release($acquired);
        });
        self::assertSame(2, $pool->stats()['idle']);
    }

    #[Test]
    public function doubleReleaseWhileWaiterIsWaitingHandsOffConnectionOnce(): void
    {
        $pool = $this->createPool(new RedisPoolOptions(maxConnections: 1));
        $held = $this->runInCoroutine(fn (): RedisConnection => $pool->acquire());
        $waiter = async(fn (): RedisConnection => $pool->acquire());
        $this->pumpUntil(static fn (): bool => $pool->stats()['waiting'] === 1);

        $this->runInCoroutine(function () use ($pool, $held): void {
            $pool->release($held);
            $pool->release($held);
        });

        $acquired = $this->awaitFuture($waiter, 2.0);
        self::assertSame($held, $acquired);
        self::assertSame(
            ['created' => 1, 'idle' => 0, 'active' => 1, 'waiting' => 0, 'closed' => false],
            $pool->stats(),
        );

        $this->runInCoroutine(function () use ($pool, $acquired): void {
            self::assertSame('PONG', $acquired->command('PING'));
            $pool->release($acquired);
        });

        self::assertSame(
            ['created' => 1, 'idle' => 1, 'active' => 0, 'waiting' => 0, 'closed' => false],
            $pool->stats(),
        );
    }

    #[Test]
    public function parallelAcquireReturnsDistinctConnectionsAfterDoubleRelease(): void
    {
        $pool = $this->createPool(new RedisPoolOptions(maxConnections: 2));
        $this->runInCoroutine(function () use ($pool): void {
            $connection = $pool->acquire();
            $pool->release($connection);
            $pool->release($connection);
        });

        $firstFuture = async(fn (): RedisConnection => $pool->acquire());
        $secondFuture = async(fn (): RedisConnection => $pool->acquire());
        $first = $this->awaitFuture($firstFuture, 2.0);
        $second = $this->awaitFuture($secondFuture, 2.0);

        self::assertNotSame($first, $second);
        self::assertSame(
            ['created' => 2, 'idle' => 0, 'active' => 2, 'waiting' => 0, 'closed' => false],
            $pool->stats(),
        );

        $this->runInCoroutine(function () use ($pool, $first, $second): void {
            $pool->release($first);
            $pool->release($second);
        });

        self::assertSame(
            ['created' => 2, 'idle' => 2, 'active' => 0, 'waiting' => 0, 'closed' => false],
            $pool->stats(),
        );
    }

    #[Test]
    public function releaseIgnoresForeignAndUnownedConnections(): void
    {
        $owner = $this->createPool(new RedisPoolOptions(maxConnections: 1));
        $foreign = $this->createPool(new RedisPoolOptions(maxConnections: 1));
        $connection = $this->runInCoroutine(fn (): RedisConnection => $owner->acquire());

        $this->runInCoroutine(function () use ($foreign, $connection): void {
            $foreign->release($connection);
        });

        self::assertFalse($connection->isClosed());
        self::assertSame(
            ['created' => 0, 'idle' => 0, 'active' => 0, 'waiting' => 0, 'closed' => false],
            $foreign->stats(),
        );
        self::assertSame('PONG', $this->runInCoroutine(fn (): mixed => $connection->command('PING')));

        $this->runInCoroutine(function () use ($owner, $connection): void {
            $owner->release($connection);
            $owner->release($connection);
        });

        self::assertSame(
            ['created' => 1, 'idle' => 1, 'active' => 0, 'waiting' => 0, 'closed' => false],
            $owner->stats(),
        );
    }
}
