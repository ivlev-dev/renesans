<?php

declare(strict_types=1);

namespace Renesans\Migrations\Tests;

require_once __DIR__ . '/TestCase.php';
require_once __DIR__ . '/Fixtures/AdvisoryLockFixtures.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Database\ConnectionOptions;
use Renesans\Database\ConnectionPool;
use Renesans\Database\PoolOptions;
use Renesans\Migrations\Exception\MigrationException;
use Renesans\Migrations\MigrationLock;
use Renesans\Migrations\Tests\Fixtures\AdvisoryLockDriver;
use Renesans\Migrations\Tests\Fixtures\AdvisoryLockServer;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\delay;

final class MigrationLockPinningTest extends TestCase
{
    #[Test]
    public function itPinsPoolConnectionForAdvisoryLocksUntilRelease(): void
    {
        $this->runCoroutine(function (): void {
            foreach (['pgsql', 'mysql'] as $driverName) {
                $server = new AdvisoryLockServer();
                $driver = new AdvisoryLockDriver($driverName, $server);
                $pool = new ConnectionPool(
                    $driver,
                    new ConnectionOptions($driverName, database: 'test'),
                    new PoolOptions(maxConnections: 1, maxIdle: 0),
                    $this->loop,
                );
                $lock = new MigrationLock();
                $key = $driverName . '_pin_' . bin2hex(random_bytes(4));

                $lock->acquire($pool, $key);
                self::assertSame(1, $pool->stats()['active']);
                self::assertSame(1, $pool->stats()['created']);
                self::assertFalse($pool->inTransaction());
                self::assertSame(1, (int) $pool->query('SELECT current_connection')->scalar());
                self::assertSame(1, $driver->connectCalls);
                self::assertCount(1, $server->owners);

                $lock->release($pool, $key);
                self::assertSame([], $server->owners);
                self::assertSame(0, $pool->stats()['active']);
                self::assertSame(0, $pool->stats()['created']);
                self::assertTrue($driver->connections[0]->isClosed());
                self::assertCount(2, $server->events);
                self::assertSame(1, $server->events[0]['connection']);
                self::assertSame(1, $server->events[1]['connection']);
                self::assertSame('acquire', $server->events[0]['action']);
                self::assertSame('release', $server->events[1]['action']);
                self::assertTrue($server->events[1]['result']);
            }
        });
    }

    #[Test]
    public function itKeepsPinnedConnectionBusyForCompetingCoroutinesUntilRelease(): void
    {
        $this->runCoroutine(function (): void {
            $server = new AdvisoryLockServer();
            $driver = new AdvisoryLockDriver('pgsql', $server);
            $pool = new ConnectionPool(
                $driver,
                new ConnectionOptions('pgsql', database: 'test'),
                new PoolOptions(maxConnections: 1, maxIdle: 0),
                $this->loop,
            );
            $lock = new MigrationLock();
            $lock->acquire($pool, 'competition_key');

            $waiter = async(static fn (): int => (int) $pool->query('SELECT queued')->scalar());
            delay(0.03);

            self::assertSame(1, $pool->stats()['active']);
            self::assertSame(1, $pool->stats()['waiting']);
            self::assertSame(1, $driver->connectCalls);

            $lock->release($pool, 'competition_key');
            self::assertSame(1, $waiter->await());
            self::assertSame(1, $driver->connectCalls);
            self::assertSame(0, $pool->stats()['active']);
            self::assertSame([], $server->owners);
        });
    }

    #[Test]
    public function itReferenceCountsMultipleKeysOnTheSamePinnedConnection(): void
    {
        $this->runCoroutine(function (): void {
            $server = new AdvisoryLockServer();
            $driver = new AdvisoryLockDriver('mysql', $server);
            $pool = new ConnectionPool(
                $driver,
                new ConnectionOptions('mysql', database: 'test'),
                new PoolOptions(maxConnections: 1, maxIdle: 1),
                $this->loop,
            );
            $lock = new MigrationLock();

            $lock->acquire($pool, 'first');
            $lock->acquire($pool, 'second');
            self::assertSame(1, $pool->stats()['active']);
            self::assertSame(1, $driver->connectCalls);
            self::assertCount(2, $server->owners);

            $lock->release($pool, 'first');
            self::assertSame(1, $pool->stats()['active']);
            self::assertCount(1, $server->owners);

            $lock->release($pool, 'second');
            self::assertSame(0, $pool->stats()['active']);
            self::assertSame([], $server->owners);
            self::assertSame(1, $pool->stats()['idle']);
            self::assertSame(1, $driver->connectCalls);
        });
    }

    #[Test]
    public function itReleasesPinnedConnectionWhenAcquireFails(): void
    {
        $this->runCoroutine(function (): void {
            $server = new AdvisoryLockServer();
            $driver = new AdvisoryLockDriver('pgsql', $server);
            $driver->failQueryContaining = 'pg_advisory_lock';
            $driver->failure = new \RuntimeException('lock failed');
            $pool = new ConnectionPool(
                $driver,
                new ConnectionOptions('pgsql', database: 'test'),
                new PoolOptions(maxConnections: 1, maxIdle: 0),
                $this->loop,
            );
            $lock = new MigrationLock();

            try {
                $lock->acquire($pool, 'failing');
                self::fail('Expected MigrationException');
            } catch (MigrationException $error) {
                self::assertStringContainsString('lock failed', $error->getMessage());
            }

            self::assertSame(0, $pool->stats()['active']);
            self::assertSame(0, $pool->stats()['created']);
            self::assertTrue($driver->connections[0]->isClosed());

            $driver->failQueryContaining = null;
            $lock->acquire($pool, 'after_failure');
            self::assertSame(1, $pool->stats()['active']);
            $lock->release($pool, 'after_failure');
            self::assertSame(0, $pool->stats()['active']);
        });
    }

    #[Test]
    public function itRejectsUnavailableMysqlLockAndReleasesPin(): void
    {
        $this->runCoroutine(function (): void {
            $server = new AdvisoryLockServer();
            $server->owners['mysql:taken'] = 99;
            $driver = new AdvisoryLockDriver('mysql', $server);
            $pool = new ConnectionPool(
                $driver,
                new ConnectionOptions('mysql', database: 'test'),
                new PoolOptions(maxConnections: 1, maxIdle: 0),
                $this->loop,
            );
            $lock = new MigrationLock();

            try {
                $lock->acquire($pool, 'taken');
                self::fail('Expected MigrationException');
            } catch (MigrationException) {
                self::addToAssertionCount(1);
            }

            self::assertSame(0, $pool->stats()['active']);
            self::assertSame(0, $pool->stats()['created']);
            self::assertTrue($driver->connections[0]->isClosed());
        });
    }

    #[Test]
    public function itReleasesPinWhenUnlockQueryFailsAndClearsHeldState(): void
    {
        $this->runCoroutine(function (): void {
            $server = new AdvisoryLockServer();
            $driver = new AdvisoryLockDriver('pgsql', $server);
            $pool = new ConnectionPool(
                $driver,
                new ConnectionOptions('pgsql', database: 'test'),
                new PoolOptions(maxConnections: 1, maxIdle: 0),
                $this->loop,
            );
            $lock = new MigrationLock();
            $lock->acquire($pool, 'unlock_failure');
            $driver->failQueryContaining = 'pg_advisory_unlock';
            $driver->failure = new \RuntimeException('unlock failed');

            try {
                $lock->release($pool, 'unlock_failure');
                self::fail('Expected MigrationException');
            } catch (MigrationException $error) {
                self::assertStringContainsString('unlock failed', $error->getMessage());
            }

            self::assertSame(0, $pool->stats()['active']);
            self::assertSame(0, $pool->stats()['created']);
            self::assertTrue($driver->connections[0]->isClosed());

            $driver->failQueryContaining = null;
            $lock->release($pool, 'unlock_failure');
            self::assertSame(0, $pool->stats()['active']);
        });
    }

    #[Test]
    public function itRejectsFalseUnlockResultAndReleasesPin(): void
    {
        $this->runCoroutine(function (): void {
            $server = new AdvisoryLockServer();
            $driver = new AdvisoryLockDriver('mysql', $server);
            $pool = new ConnectionPool(
                $driver,
                new ConnectionOptions('mysql', database: 'test'),
                new PoolOptions(maxConnections: 1, maxIdle: 0),
                $this->loop,
            );
            $lock = new MigrationLock();
            $lock->acquire($pool, 'lost_lock');
            $server->owners = [];

            try {
                $lock->release($pool, 'lost_lock');
                self::fail('Expected MigrationException');
            } catch (MigrationException $error) {
                self::assertStringContainsString('release', strtolower($error->getMessage()));
            }

            self::assertSame(0, $pool->stats()['active']);
            self::assertSame(0, $pool->stats()['created']);
            self::assertTrue($driver->connections[0]->isClosed());
        });
    }
}
