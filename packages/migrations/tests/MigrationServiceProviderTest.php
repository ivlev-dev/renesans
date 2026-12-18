<?php

declare(strict_types=1);

namespace Renesans\Migrations\Tests;

require_once __DIR__ . '/TestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Application\Application;
use Renesans\Config\Config;
use Renesans\Config\Env;
use Renesans\Database\ConnectionInterface;
use Renesans\Migrations\Exception\MigrationException;
use Renesans\Migrations\MigrationLoader;
use Renesans\Migrations\MigrationLock;
use Renesans\Migrations\MigrationLockInterface;
use Renesans\Migrations\MigrationRepository;
use Renesans\Migrations\MigrationServiceProvider;
use Renesans\Migrations\Migrator;

final class MigrationServiceProviderTest extends TestCase
{
    #[Test]
    public function itRegistersMigrationServicesLazily(): void
    {
        $base = $this->tempDirectory();
        $migrations = $this->tempDirectory();
        $connection = $this->sqliteConnection();
        $app = new Application($base, new Config([
            'migrations' => [
                'paths' => $migrations,
                'table' => 'custom_migrations',
                'lock_key' => 'custom_lock',
            ],
        ]), new Env());
        $app->getContainer()->value(ConnectionInterface::class, $connection);
        $app->register(new MigrationServiceProvider());
        $app->boot();

        $repository = $app->get(MigrationRepository::class);
        self::assertInstanceOf(MigrationRepository::class, $repository);
        self::assertSame('custom_migrations', $repository->table());
        self::assertSame($repository, $app->get(MigrationRepository::class));
        self::assertInstanceOf(MigrationLock::class, $app->get(MigrationLock::class));
        self::assertInstanceOf(MigrationLockInterface::class, $app->get(MigrationLockInterface::class));
        self::assertInstanceOf(MigrationLoader::class, $app->get(MigrationLoader::class));
        self::assertInstanceOf(Migrator::class, $app->get(Migrator::class));
        self::assertSame($app->get(Migrator::class), $app->get(Migrator::class));
    }

    #[Test]
    public function itThrowsWhenConnectionIsMissing(): void
    {
        $base = $this->tempDirectory();
        $app = new Application($base, new Config([
            'migrations' => ['paths' => []],
        ]), new Env());
        $app->register(new MigrationServiceProvider());
        $app->boot();

        $this->expectException(MigrationException::class);
        $app->get(Migrator::class);
    }

    #[Test]
    public function itRejectsInvalidPathsType(): void
    {
        $base = $this->tempDirectory();
        $app = new Application($base, new Config([
            'migrations' => ['paths' => 123],
        ]), new Env());
        $app->register(new MigrationServiceProvider());

        $this->expectException(MigrationException::class);
        $app->boot();
    }

    #[Test]
    public function itRejectsInvalidTableType(): void
    {
        $base = $this->tempDirectory();
        $app = new Application($base, new Config([
            'migrations' => ['table' => ['bad']],
        ]), new Env());
        $app->register(new MigrationServiceProvider());

        $this->expectException(MigrationException::class);
        $app->boot();
    }

    #[Test]
    public function itUsesDefaultPathsWhenDirectoryIsMissing(): void
    {
        $base = $this->tempDirectory();
        $app = new Application($base, new Config([]), new Env());
        $app->register(new MigrationServiceProvider());
        $app->boot();

        $loader = $app->get(MigrationLoader::class);
        self::assertInstanceOf(MigrationLoader::class, $loader);
        self::assertSame([], $loader->load());
    }

    #[Test]
    public function itUsesExistingDefaultMigrationsDirectory(): void
    {
        $base = $this->tempDirectory();
        $directory = $base . '/migrations';
        mkdir($directory, 0777, true);
        $this->writeMigration($directory, '001', 'Default dir', [], []);
        $app = new Application($base, new Config([]), new Env());
        $app->register(new MigrationServiceProvider());
        $app->boot();

        $loader = $app->get(MigrationLoader::class);
        self::assertInstanceOf(MigrationLoader::class, $loader);
        self::assertArrayHasKey('001', $loader->load());
    }
}
