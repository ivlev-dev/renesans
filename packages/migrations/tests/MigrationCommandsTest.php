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
use Renesans\Bindings\Migrations\Command\MakeMigrationCommand;
use Renesans\Bindings\Migrations\Command\MigrateCommand;
use Renesans\Bindings\Migrations\Command\MigrateDiffCommand;
use Renesans\Bindings\Migrations\Command\MigrateRollbackCommand;
use Renesans\Bindings\Migrations\Command\MigrateStatusCommand;
use Renesans\Migrations\AbstractMigration;
use Renesans\Migrations\MigrationLoader;
use Renesans\Migrations\MigrationRepository;
use Renesans\Bindings\Migrations\MigrationServiceProvider;
use Renesans\Migrations\Tests\Fixtures\DiffEntityV1;
use Renesans\Migrations\Tests\Fixtures\DiffTag;
use Renesans\Migrations\Tests\Fixtures\DiffUser;
use Renesans\Orm\EntityManager;

final class MigrationCommandsTest extends TestCase
{
    /**
     * @return list<string>
     */
    private function commandClasses(): array
    {
        return [
            MigrateCommand::class,
            MigrateRollbackCommand::class,
            MigrateStatusCommand::class,
            MakeMigrationCommand::class,
            MigrateDiffCommand::class,
        ];
    }

    #[Test]
    public function itRunsMigrateStatusAndRollbackCommands(): void
    {
        $base = $this->tempDirectory();
        $migrations = $this->tempDirectory();
        $this->writeMigration(
            $migrations,
            '001',
            'Create items',
            ['CREATE TABLE cmd_items (id INTEGER PRIMARY KEY, name VARCHAR(50))'],
            ['DROP TABLE cmd_items'],
        );
        $connection = $this->sqliteConnection();

        [$code, $stdout, $stderr] = $this->runConsole($base, $connection, $migrations, ['bin', 'migrate']);
        self::assertSame(0, $code, $stderr);
        self::assertStringContainsString('[migrated] 001 Create items', $stdout);
        self::assertSame(
            'ready',
            $this->runCoroutine(fn (): mixed => $connection->query("SELECT 'ready'")->scalar()),
        );

        [$code, $stdout] = $this->runConsole($base, $connection, $migrations, ['bin', 'migrate:status']);
        self::assertSame(0, $code);
        self::assertStringContainsString('[applied] 001 Create items [batch=1]', $stdout);

        [$code, $stdout] = $this->runConsole($base, $connection, $migrations, ['bin', 'migrate']);
        self::assertSame(0, $code);
        self::assertStringContainsString('Nothing to migrate.', $stdout);

        [$code, $stdout] = $this->runConsole($base, $connection, $migrations, ['bin', 'migrate:rollback', '--dry-run']);
        self::assertSame(0, $code);
        self::assertStringContainsString('[dry-run] 001 Create items', $stdout);
        self::assertStringContainsString('DROP TABLE cmd_items', $stdout);
        self::assertNotNull($this->runCoroutine(
            fn (): mixed => $connection->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'cmd_items'")->scalar(),
        ));

        [$code, $stdout] = $this->runConsole($base, $connection, $migrations, ['bin', 'migrate:rollback']);
        self::assertSame(0, $code);
        self::assertStringContainsString('[rolled-back] 001 Create items', $stdout);
        self::assertNull($this->runCoroutine(
            fn (): mixed => $connection->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'cmd_items'")->scalar(),
        ));

        [$code, $stdout] = $this->runConsole($base, $connection, $migrations, ['bin', 'migrate:rollback']);
        self::assertSame(0, $code);
        self::assertStringContainsString('Nothing to rollback.', $stdout);

        [$code, $stdout] = $this->runConsole($base, $connection, $migrations, ['bin', 'migrate:status']);
        self::assertSame(0, $code);
        self::assertStringContainsString('[pending] 001 Create items', $stdout);
    }

    #[Test]
    public function itRunsDryRunAndLimitOptionsAndReportsErrors(): void
    {
        $base = $this->tempDirectory();
        $migrations = $this->tempDirectory();
        $this->writeMigration($migrations, '001', 'One', ['CREATE TABLE dry_cmd (id INTEGER)'], ['DROP TABLE dry_cmd']);
        $this->writeMigration($migrations, '002', 'Two', ['DROP TABLE dry_cmd'], []);
        $connection = $this->sqliteConnection();

        [$code, $stdout, $stderr] = $this->runConsole($base, $connection, $migrations, ['bin', 'migrate', '--dry-run']);
        self::assertSame(0, $code, $stderr);
        self::assertStringContainsString('[dry-run] 001 One', $stdout);
        self::assertStringContainsString('[dry-run] 002 Two', $stdout);
        self::assertStringContainsString('CREATE TABLE dry_cmd', $stdout);
        self::assertFalse($this->runCoroutine(
            static fn (): bool => (new MigrationRepository($connection))->exists(),
        ));

        [$code, $stdout] = $this->runConsole($base, $connection, $migrations, ['bin', 'migrate', '--limit=1']);
        self::assertSame(0, $code);
        self::assertStringContainsString('[migrated] 001 One', $stdout);
        self::assertStringNotContainsString('002', $stdout);

        [$code, $stdout] = $this->runConsole($base, $connection, $migrations, ['bin', 'migrate:rollback', '--steps=1']);
        self::assertSame(0, $code);
        self::assertStringContainsString('[rolled-back] 001 One', $stdout);

        [$code, $stdout, $stderr] = $this->runConsole($base, $connection, $migrations, ['bin', 'migrate', '--limit=abc']);
        self::assertSame(1, $code);
        self::assertSame('', $stdout);
        self::assertStringContainsString('Limit', $stderr);

        [$code, $stdout, $stderr] = $this->runConsole($base, $connection, $migrations, ['bin', 'migrate', '--limit=-1']);
        self::assertSame(1, $code);
        self::assertStringContainsString('Limit', $stderr);
    }

    #[Test]
    public function itReportsMissingConnectionAndListsCommandsWithoutDatabase(): void
    {
        $base = $this->tempDirectory();
        $migrations = $this->tempDirectory();

        [$code, $stdout, $stderr] = $this->runConsole($base, null, $migrations, ['bin', 'list']);
        self::assertSame(0, $code, $stderr);
        self::assertStringContainsString('migrate', $stdout);
        self::assertStringContainsString('make:migration', $stdout);
        self::assertStringContainsString('migrate:diff', $stdout);

        [$code, $stdout, $stderr] = $this->runConsole($base, null, $migrations, ['bin', 'help', 'migrate']);
        self::assertSame(0, $code, $stderr);
        self::assertStringContainsString('--dry-run', $stdout);
        self::assertStringContainsString('--limit', $stdout);

        [$code, $stdout, $stderr] = $this->runConsole($base, null, $migrations, ['bin', 'migrate']);
        self::assertSame(1, $code);
        self::assertSame('', $stdout);
        self::assertStringContainsString('connection', strtolower($stderr));
    }

    #[Test]
    public function itCreatesMigrationFiles(): void
    {
        $base = $this->tempDirectory();
        $this->runConsoleWithConfig($base, null, ['bin', 'make:migration', 'create_users']);

        $defaultDir = $base . '/migrations';
        self::assertDirectoryExists($defaultDir);
        $files = glob($defaultDir . '/*.php');
        self::assertIsArray($files);
        self::assertCount(1, $files);
        self::assertStringEndsWith('_create_users.php', $files[0]);
        $content = (string) file_get_contents($files[0]);
        self::assertStringContainsString('declare(strict_types=1);', $content);
        self::assertStringContainsString('extends AbstractMigration', $content);
        self::assertStringContainsString('upSql()', $content);
        self::assertStringContainsString('downSql()', $content);

        $loaded = (new MigrationLoader([$defaultDir]))->load();
        self::assertCount(1, $loaded);
        $generated = array_values($loaded)[0];
        self::assertInstanceOf(AbstractMigration::class, $generated);
        self::assertSame([], $generated->upSql());

        [$code, $stdout] = $this->runConsoleWithConfig($base, null, ['bin', 'make:migration', 'CreateUsers']);
        self::assertSame(0, $code);
        $files = glob($defaultDir . '/*.php');
        self::assertIsArray($files);
        self::assertCount(2, $files);
        self::assertNotSame($files[0], $files[1]);

        $custom = $this->tempDirectory();
        [$code, $stdout] = $this->runConsoleWithConfig(
            $base,
            null,
            ['bin', 'make:migration', 'add_column', '--path=' . $custom],
        );
        self::assertSame(0, $code);
        self::assertStringContainsString('_add_column.php', $stdout);
        self::assertCount(1, glob($custom . '/*.php') ?: []);

        [$code, $stdout, $stderr] = $this->runConsoleWithConfig($base, null, ['bin', 'make:migration', '1bad']);
        self::assertSame(1, $code);
        self::assertStringContainsString('Invalid migration name', $stderr);
    }

    #[Test]
    public function itGeneratesAppliesAndDetectsNoChangesWithMigrateDiff(): void
    {
        $base = $this->tempDirectory();
        $migrations = $this->tempDirectory();
        $connection = $this->sqliteConnection();
        $entityManager = new EntityManager($connection);
        $classes = [DiffEntityV1::class, DiffUser::class, DiffTag::class];
        $extraValues = [EntityManager::class => $entityManager];
        $extraConfig = ['orm' => ['classes' => $classes]];

        [$code, $stdout, $stderr] = $this->runConsole(
            $base,
            $connection,
            $migrations,
            ['bin', 'migrate:diff', '--dry-run', '--name=schema_diff'],
            $extraConfig,
            $extraValues,
        );
        self::assertSame(0, $code, $stderr);
        self::assertStringContainsString('CREATE TABLE', $stdout);
        self::assertStringContainsString('diff_entities', $stdout);
        self::assertStringContainsString('diff_users_tags', $stdout);
        self::assertStringContainsString('Down:', $stdout);
        self::assertSame([], glob($migrations . '/*.php') ?: []);

        [$code, $stdout, $stderr] = $this->runConsole(
            $base,
            $connection,
            $migrations,
            ['bin', 'migrate:diff', '--name=schema_diff'],
            $extraConfig,
            $extraValues,
        );
        self::assertSame(0, $code, $stderr);
        $files = glob($migrations . '/*.php');
        self::assertIsArray($files);
        self::assertCount(1, $files);
        self::assertStringEndsWith('_schema_diff.php', $files[0]);
        self::assertStringContainsString($files[0], $stdout);
        $loaded = (new MigrationLoader([$migrations]))->load();
        self::assertCount(1, $loaded);
        $migration = array_values($loaded)[0];
        self::assertInstanceOf(AbstractMigration::class, $migration);
        self::assertCount(4, $migration->upSql());
        self::assertCount(4, $migration->downSql());

        [$code, $stdout, $stderr] = $this->runConsole(
            $base,
            $connection,
            $migrations,
            ['bin', 'migrate'],
            $extraConfig,
            $extraValues,
        );
        self::assertSame(0, $code, $stderr);
        self::assertStringContainsString('[migrated]', $stdout);

        [$code, $stdout, $stderr] = $this->runConsole(
            $base,
            $connection,
            $migrations,
            ['bin', 'migrate:diff', '--dry-run'],
            $extraConfig,
            $extraValues,
        );
        self::assertSame(0, $code, $stderr);
        self::assertStringContainsString('No schema changes detected.', $stdout);

        $this->runCoroutine(fn (): mixed => $connection->execute('CREATE TABLE stray_cmd_table (id INTEGER)'));

        [$code, $stdout, $stderr] = $this->runConsole(
            $base,
            $connection,
            $migrations,
            ['bin', 'migrate:diff', '--dry-run'],
            $extraConfig,
            $extraValues,
        );
        self::assertSame(0, $code, $stderr);
        self::assertStringContainsString('Warning:', $stdout);
        self::assertStringContainsString('stray_cmd_table', $stdout);

        [$code, $stdout, $stderr] = $this->runConsole(
            $base,
            $connection,
            $migrations,
            ['bin', 'migrate:diff', '--dry-run'],
            [],
            $extraValues,
        );
        self::assertSame(1, $code);
        self::assertStringContainsString('orm.classes', $stderr);
    }

    #[Test]
    public function itReportsNoMigrationsForStatus(): void
    {
        $base = $this->tempDirectory();
        $migrations = $this->tempDirectory();
        $connection = $this->sqliteConnection();

        [$code, $stdout, $stderr] = $this->runConsole($base, $connection, $migrations, ['bin', 'migrate:status']);
        self::assertSame(0, $code, $stderr);
        self::assertStringContainsString('No migrations found.', $stdout);
    }

    /**
     * @param list<string> $argv
     * @param array<string, mixed> $extraConfig
     * @param array<string, mixed> $extraValues
     * @return array{0: int, 1: string, 2: string}
     */
    private function runConsole(
        string $base,
        ?ConnectionInterface $connection,
        string $migrations,
        array $argv,
        array $extraConfig = [],
        array $extraValues = [],
    ): array {
        $config = array_replace_recursive([
            'console' => ['commands' => $this->commandClasses()],
            'migrations' => ['paths' => [$migrations]],
        ], $extraConfig);

        return $this->runConsoleWithConfig($base, $connection, $argv, $config, $extraValues);
    }

    /**
     * @param list<string> $argv
     * @param array<string, mixed>|null $config
     * @param array<string, mixed> $extraValues
     * @return array{0: int, 1: string, 2: string}
     */
    private function runConsoleWithConfig(
        string $base,
        ?ConnectionInterface $connection,
        array $argv,
        ?array $config = null,
        array $extraValues = [],
    ): array {
        $config ??= [
            'console' => ['commands' => $this->commandClasses()],
        ];
        $app = new Application($base, new Config($config), new Env());
        $container = $app->getContainer();

        if ($connection !== null) {
            $container->value(ConnectionInterface::class, $connection);
        }

        foreach ($extraValues as $id => $value) {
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
}
