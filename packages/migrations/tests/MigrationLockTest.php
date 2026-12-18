<?php

declare(strict_types=1);

namespace Renesans\Migrations\Tests;

require_once __DIR__ . '/TestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Migrations\MigrationLock;

final class MigrationLockTest extends TestCase
{
    #[Test]
    public function itAcquiresAndReleasesFileLockIdempotently(): void
    {
        $this->runCoroutine(function (): void {
            $connection = $this->sqliteConnection();
            $directory = $this->tempDirectory();
            $lock = new MigrationLock($directory);

            $lock->acquire($connection, 'first');
            $lock->acquire($connection, 'first');
            $lock->acquire($connection, 'second');
            $lock->release($connection, 'first');
            $lock->release($connection, 'first');
            $lock->release($connection, 'second');

            self::assertFileExists($directory . '/renesans-migrations-' . sha1('first') . '.lock');
        });
    }

    #[Test]
    public function itCreatesLockDirectory(): void
    {
        $this->runCoroutine(function (): void {
            $connection = $this->sqliteConnection();
            $directory = $this->tempDirectory() . '/nested/locks';
            $lock = new MigrationLock($directory);
            $lock->acquire($connection, 'nested');
            $lock->release($connection, 'nested');
            self::assertDirectoryExists($directory);
        });
    }

    #[Test]
    public function itRejectsEmptyLockKey(): void
    {
        $this->runCoroutine(function (): void {
            $connection = $this->sqliteConnection();
            $lock = new MigrationLock($this->tempDirectory());
            $this->expectException(\Renesans\Migrations\Exception\MigrationException::class);
            $lock->acquire($connection, '');
        });
    }

    #[Test]
    public function itAcquiresAndReleasesAdvisoryLockOnPostgres(): void
    {
        $this->runCoroutine(function (): void {
            $connection = $this->connectionForDriver('pgsql');
            $lock = new MigrationLock();
            $key = 'renesans_test_' . bin2hex(random_bytes(4));
            $lock->acquire($connection, $key);
            $lock->acquire($connection, $key);
            $lock->release($connection, $key);
            $lock->release($connection, $key);
            self::assertSame('pgsql', $connection->getDriverName());
        });
    }

    #[Test]
    public function itAcquiresAndReleasesNamedLockOnMysql(): void
    {
        $this->runCoroutine(function (): void {
            $connection = $this->connectionForDriver('mysql');
            $lock = new MigrationLock();
            $key = 'renesans_test_' . bin2hex(random_bytes(4));
            $lock->acquire($connection, $key);
            $lock->acquire($connection, $key);
            $lock->release($connection, $key);
            $lock->release($connection, $key);
            self::assertSame('mysql', $connection->getDriverName());
        });
    }
}
