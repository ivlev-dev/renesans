<?php

declare(strict_types=1);

namespace Renesans\Migrations\Tests;

require_once __DIR__ . '/TestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Application\Application;
use Renesans\Config\Config;
use Renesans\Config\Env;
use Renesans\Bindings\Console\ConsoleKernel;
use Renesans\Console\Output;
use Renesans\Database\ConnectionInterface;
use Renesans\Bindings\Migrations\MigrationServiceProvider;
use Renesans\Migrations\Seeder\SeederRegistry;
use Renesans\Migrations\Seeder\SeederRunner;
use Renesans\Migrations\Tests\Fixtures\AlphaSeeder;
use Renesans\Migrations\Tests\Fixtures\BetaSeeder;
use Renesans\Migrations\Tests\Fixtures\GammaSeeder;
use Renesans\Migrations\Tests\Fixtures\InjectedSeeder;
use Renesans\Migrations\Tests\Fixtures\SeederDependency;
use Renesans\Migrations\Tests\Fixtures\SeederTrace;

final class FreshAndSeedCommandsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        SeederTrace::reset();
    }

    protected function tearDown(): void
    {
        SeederTrace::reset();
        parent::tearDown();
    }

    #[Test]
    public function itRunsFreshResetRefreshAndInstallCommands(): void
    {
        $base = $this->tempDirectory();
        $migrations = $this->tempDirectory();
        $this->writeMigration(
            $migrations,
            '001',
            'Create items',
            ['CREATE TABLE cmd_fresh_items (id INTEGER PRIMARY KEY, name VARCHAR(50))'],
            ['DROP TABLE cmd_fresh_items'],
        );
        $this->writeMigration(
            $migrations,
            '002',
            'Create notes',
            ['CREATE TABLE cmd_fresh_notes (id INTEGER PRIMARY KEY)'],
            ['DROP TABLE cmd_fresh_notes'],
        );
        $connection = $this->sqliteConnection();

        [$code, $stdout, $stderr] = $this->runConsole($base, $connection, $migrations, ['bin', 'migrate']);
        self::assertSame(0, $code, $stderr);
        $this->runCoroutine(fn (): mixed => $connection->execute('CREATE TABLE cmd_stray (id INTEGER)'));

        [$code, $stdout, $stderr] = $this->runConsole($base, $connection, $migrations, ['bin', 'migrate:fresh']);
        self::assertSame(0, $code, $stderr);
        self::assertStringContainsString('Dropped all tables.', $stdout);
        self::assertStringContainsString('[migrated] 001 Create items', $stdout);
        self::assertStringContainsString('[migrated] 002 Create notes', $stdout);
        self::assertNull($this->tableName($connection, 'cmd_stray'));
        self::assertNotNull($this->tableName($connection, 'cmd_fresh_items'));

        [$code, $stdout, $stderr] = $this->runConsole($base, $connection, $migrations, ['bin', 'migrate:reset']);
        self::assertSame(0, $code, $stderr);
        self::assertStringContainsString('[rolled-back] 002 Create notes', $stdout);
        self::assertStringContainsString('[rolled-back] 001 Create items', $stdout);
        self::assertNull($this->tableName($connection, 'cmd_fresh_items'));

        [$code, $stdout] = $this->runConsole($base, $connection, $migrations, ['bin', 'migrate:reset']);
        self::assertSame(0, $code);
        self::assertStringContainsString('Nothing to rollback.', $stdout);

        [$code, $stdout, $stderr] = $this->runConsole($base, $connection, $migrations, ['bin', 'migrate']);
        self::assertSame(0, $code, $stderr);

        [$code, $stdout, $stderr] = $this->runConsole($base, $connection, $migrations, ['bin', 'migrate:refresh']);
        self::assertSame(0, $code, $stderr);
        self::assertStringContainsString('[rolled-back] 002 Create notes', $stdout);
        self::assertStringContainsString('[migrated] 001 Create items', $stdout);
        self::assertNotNull($this->tableName($connection, 'cmd_fresh_notes'));

        $freshBase = $this->tempDirectory();
        $freshConnection = $this->sqliteConnection();
        [$code, $stdout, $stderr] = $this->runConsole(
            $freshBase,
            $freshConnection,
            $migrations,
            ['bin', 'migrate:install'],
        );
        self::assertSame(0, $code, $stderr);
        self::assertStringContainsString("Migration table 'migrations' is ready.", $stdout);
        self::assertNotNull($this->tableName($freshConnection, 'migrations'));
    }

    #[Test]
    public function itRequiresForceForDestructiveCommandsInProduction(): void
    {
        $base = $this->tempDirectory();
        $migrations = $this->tempDirectory();
        $this->writeMigration(
            $migrations,
            '001',
            'Create items',
            ['CREATE TABLE guard_items (id INTEGER)'],
            ['DROP TABLE guard_items'],
        );
        $connection = $this->sqliteConnection();
        $this->runCoroutine(fn (): mixed => $connection->execute('CREATE TABLE preexisting_table (id INTEGER)'));

        foreach (['migrate:fresh', 'migrate:reset', 'migrate:refresh', 'db:seed', 'migrate:seed'] as $command) {
            [$code, $stdout, $stderr] = $this->runConsole(
                $base,
                $connection,
                $migrations,
                ['bin', $command],
                ['app' => ['env' => 'production']],
            );
            self::assertSame(1, $code, $command);
            self::assertSame('', $stdout, $command);
            self::assertStringContainsString('--force', $stderr, $command);
        }

        self::assertNotNull($this->tableName($connection, 'preexisting_table'));

        [$code, $stdout, $stderr] = $this->runConsole(
            $base,
            $connection,
            $migrations,
            ['bin', 'migrate:fresh', '--force'],
            ['app' => ['env' => 'production']],
        );
        self::assertSame(0, $code, $stderr);
        self::assertStringContainsString('Dropped all tables.', $stdout);
    }

    #[Test]
    public function itRunsSeedersViaDbSeedAndMigrateSeedWithClassOption(): void
    {
        $base = $this->tempDirectory();
        $migrations = $this->tempDirectory();
        $connection = $this->sqliteConnection();
        $seederConfig = ['seeders' => ['classes' => [AlphaSeeder::class, GammaSeeder::class]]];

        [$code, $stdout, $stderr] = $this->runConsole(
            $base,
            $connection,
            $migrations,
            ['bin', 'db:seed'],
            $seederConfig,
        );
        self::assertSame(0, $code, $stderr);
        self::assertStringContainsString('Seeding: ' . AlphaSeeder::class, $stdout);
        self::assertStringContainsString('Seeding: ' . BetaSeeder::class, $stdout);
        self::assertStringContainsString('Seeding: ' . GammaSeeder::class, $stdout);
        self::assertStringContainsString('Seeded 4 seeder(s).', $stdout);
        self::assertSame(['beta', 'alpha', 'gamma', 'child', 'gamma-end'], SeederTrace::$events);

        SeederTrace::reset();
        [$code, $stdout, $stderr] = $this->runConsole(
            $base,
            $connection,
            $migrations,
            ['bin', 'db:seed', '--class=' . GammaSeeder::class],
            $seederConfig,
        );
        self::assertSame(0, $code, $stderr);
        self::assertStringContainsString('Seeded 2 seeder(s).', $stdout);
        self::assertSame(['gamma', 'child', 'gamma-end'], SeederTrace::$events);

        SeederTrace::reset();
        [$code, $stdout, $stderr] = $this->runConsole(
            $base,
            $connection,
            $migrations,
            ['bin', 'migrate:seed', '--class=' . BetaSeeder::class, '--force'],
            array_replace_recursive($seederConfig, ['app' => ['env' => 'production']]),
        );
        self::assertSame(0, $code, $stderr);
        self::assertStringContainsString('Seeded 1 seeder(s).', $stdout);
        self::assertSame(['beta'], SeederTrace::$events);

        [$code, $stdout, $stderr] = $this->runConsole(
            $base,
            $connection,
            $migrations,
            ['bin', 'db:seed', '--class=No\\Such\\Seeder'],
            $seederConfig,
        );
        self::assertSame(1, $code);
        self::assertStringContainsString('not found', $stderr);

        [$code, $stdout, $stderr] = $this->runConsole(
            $base,
            $connection,
            $migrations,
            ['bin', 'db:seed', '--class='],
            $seederConfig,
        );
        self::assertSame(1, $code);
        self::assertStringContainsString('--class', $stderr);
    }

    #[Test]
    public function itResolvesSeedersThroughTheContainer(): void
    {
        $base = $this->tempDirectory();
        $migrations = $this->tempDirectory();
        $connection = $this->sqliteConnection();

        [$code, $stdout, $stderr] = $this->runConsole(
            $base,
            $connection,
            $migrations,
            ['bin', 'db:seed'],
            ['seeders' => ['classes' => [InjectedSeeder::class]]],
            [SeederDependency::class => new SeederDependency('from-container')],
        );
        self::assertSame(0, $code, $stderr);
        self::assertSame(['injected:from-container'], SeederTrace::$events);
    }

    #[Test]
    public function itGeneratesSeederClassesAndRespectsForce(): void
    {
        $base = $this->tempDirectory();
        $migrations = $this->tempDirectory();
        $seeders = $this->tempDirectory();
        $connection = $this->sqliteConnection();
        $seederConfig = ['seeders' => ['path' => $seeders]];

        [$code, $stdout, $stderr] = $this->runConsole(
            $base,
            $connection,
            $migrations,
            ['bin', 'make:seeder', 'user_seeder'],
            $seederConfig,
        );
        self::assertSame(0, $code, $stderr);
        $file = $seeders . '/UserSeeder.php';
        self::assertSame($file, trim($stdout));
        self::assertFileExists($file);
        $content = (string) file_get_contents($file);
        self::assertStringContainsString('declare(strict_types=1);', $content);
        self::assertStringContainsString('use Renesans\\Migrations\\Seeder\\Seeder;', $content);
        self::assertStringContainsString('class UserSeeder extends Seeder', $content);
        self::assertStringContainsString('public function run(): void', $content);

        [$code, $stdout, $stderr] = $this->runConsole(
            $base,
            $connection,
            $migrations,
            ['bin', 'make:seeder', 'UserSeeder'],
            $seederConfig,
        );
        self::assertSame(1, $code);
        self::assertStringContainsString('already exists', $stderr);

        [$code, $stdout, $stderr] = $this->runConsole(
            $base,
            $connection,
            $migrations,
            ['bin', 'make:seeder', 'UserSeeder', '--force'],
            $seederConfig,
        );
        self::assertSame(0, $code, $stderr);

        $custom = $this->tempDirectory();
        [$code, $stdout, $stderr] = $this->runConsole(
            $base,
            $connection,
            $migrations,
            ['bin', 'make:seeder', 'App\\Database\\Seeders\\PostSeeder', '--path=' . $custom],
            $seederConfig,
        );
        self::assertSame(0, $code, $stderr);
        $namespacedFile = $custom . '/PostSeeder.php';
        self::assertFileExists($namespacedFile);
        $namespaced = (string) file_get_contents($namespacedFile);
        self::assertStringContainsString('namespace App\\Database\\Seeders;', $namespaced);
        self::assertStringContainsString('class PostSeeder extends Seeder', $namespaced);

        [$code, $stdout, $stderr] = $this->runConsole(
            $base,
            $connection,
            $migrations,
            ['bin', 'make:seeder', '1bad'],
            $seederConfig,
        );
        self::assertSame(1, $code);
        self::assertStringContainsString('Invalid seeder name', $stderr);
    }

    /**
     * @param list<string> $argv
     * @param array<string, mixed> $config
     * @param array<string, mixed> $values
     * @return array{0: int, 1: string, 2: string}
     */
    private function runConsole(
        string $base,
        ConnectionInterface $connection,
        string $migrations,
        array $argv,
        array $config = [],
        array $values = [],
    ): array {
        $fullConfig = array_replace_recursive([
            'app' => ['env' => 'testing'],
            'migrations' => ['paths' => [$migrations]],
        ], $config);
        $app = new Application($base, new Config($fullConfig), new Env());
        $container = $app->getContainer();
        $container->value(ConnectionInterface::class, $connection);

        foreach ($values as $id => $value) {
            $container->value($id, $value);
        }

        $app->register(new MigrationServiceProvider());
        $kernel = new ConsoleKernel($app);
        $stdout = fopen('php://memory', 'r+');
        $stderr = fopen('php://memory', 'r+');
        self::assertIsResource($stdout);
        self::assertIsResource($stderr);
        $output = new Output($stdout, $stderr);
        $code = $kernel->run($argv, $output);
        rewind($stdout);
        rewind($stderr);
        $stdoutContent = (string) stream_get_contents($stdout);
        $stderrContent = (string) stream_get_contents($stderr);
        fclose($stdout);
        fclose($stderr);

        return [$code, $stdoutContent, $stderrContent];
    }

    private function tableName(ConnectionInterface $connection, string $name): ?string
    {
        $value = $this->runCoroutine(fn (): mixed => $connection->query(
            "SELECT name FROM sqlite_master WHERE type = 'table' AND name = ?",
            [$name],
        )->scalar());

        return is_string($value) ? $value : null;
    }
}
