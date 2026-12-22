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
use Renesans\Bindings\Migrations\MigrationServiceProvider;
use Renesans\Migrations\Migrator;
use Renesans\Migrations\Seeder\SeederRegistry;
use Renesans\Migrations\Seeder\SeederRunner;
use Renesans\Migrations\Tests\Fixtures\AlphaSeeder;
use Renesans\Migrations\Tests\Fixtures\GammaSeeder;
use Renesans\Migrations\Tests\Fixtures\SeederTrace;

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

    #[Test]
    public function itRegistersSeederServicesAndConsoleCommands(): void
    {
        $base = $this->tempDirectory();
        $migrations = $this->tempDirectory();
        $connection = $this->sqliteConnection();
        SeederTrace::reset();
        $app = new Application($base, new Config([
            'migrations' => ['paths' => [$migrations]],
            'seeders' => ['classes' => [AlphaSeeder::class, GammaSeeder::class]],
        ]), new Env());
        $app->getContainer()->value(ConnectionInterface::class, $connection);
        $app->register(new MigrationServiceProvider());
        $app->boot();

        $registry = $app->get(SeederRegistry::class);
        self::assertInstanceOf(SeederRegistry::class, $registry);
        self::assertSame($registry, $app->get(SeederRegistry::class));
        self::assertTrue($registry->has(AlphaSeeder::class));
        self::assertInstanceOf(SeederRunner::class, $app->get(SeederRunner::class));
        self::assertSame($app->get(SeederRunner::class), $app->get(SeederRunner::class));

        $commands = $app->config('console.commands');
        self::assertIsArray($commands);
        $commandNames = [];

        foreach ($commands as $command) {
            self::assertIsString($command);
            $resolved = $app->get($command);
            self::assertInstanceOf(\Renesans\Console\CommandInterface::class, $resolved);
            $commandNames[] = $resolved->name();
        }

        self::assertContains('migrate:fresh', $commandNames);
        self::assertContains('migrate:reset', $commandNames);
        self::assertContains('migrate:refresh', $commandNames);
        self::assertContains('migrate:install', $commandNames);
        self::assertContains('make:seeder', $commandNames);
        self::assertContains('db:seed', $commandNames);
        self::assertContains('migrate:seed', $commandNames);

        $runner = $app->get(SeederRunner::class);

        if ($runner instanceof SeederRunner) {
            $runner->run();
        }

        self::assertSame(['beta', 'alpha', 'gamma', 'child', 'gamma-end'], SeederTrace::$events);
        SeederTrace::reset();
    }

    #[Test]
    public function itRejectsInvalidSeederConfiguration(): void
    {
        $base = $this->tempDirectory();
        $app = new Application($base, new Config([
            'seeders' => ['classes' => 123],
        ]), new Env());

        $app->register(new MigrationServiceProvider());
        $this->expectException(MigrationException::class);
        $app->boot();
    }

    #[Test]
    public function itRejectsMissingSeederClass(): void
    {
        $base = $this->tempDirectory();
        $app = new Application($base, new Config([
            'seeders' => ['classes' => ['No\\Such\\Seeder']],
        ]), new Env());

        $app->register(new MigrationServiceProvider());
        $this->expectException(MigrationException::class);
        $app->boot();
    }
}
