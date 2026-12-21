# Пакет `renesans/migrations`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\Migrations`, `Renesans\Migrations\Command`, `Renesans\Migrations\Exception`, `Renesans\Migrations\Seeder`. Публичных типов: 29.

## `Renesans\Migrations\AbstractMigration`

**abstract class** · namespace `Renesans\Migrations`

- Реализует: `Renesans\Migrations\MigrationInterface`

**Methods**

- `public function down(Renesans\Database\ConnectionInterface $connection): void`
- `public function downSql(): array`
- `public function getDescription(): string`
- `public function up(Renesans\Database\ConnectionInterface $connection): void`
- `public function upSql(): array`

## `Renesans\Migrations\Command\CommandUtils`

**final class** · namespace `Renesans\Migrations\Command`

**Methods**

- `public static function assertForceInProduction(Renesans\Application\Application $app, Renesans\Console\Input $input, string $command): void`
- `public static function escapeSingleQuoted(string $value): string`
- `public static function exportList(array $statements): string`
- `public static function humanize(string $snakeName): string`
- `public static function migrationDirectory(Renesans\Application\Application $app, ?string $override = null): string`
- `public static function normalizeName(string $name): string`
- `public static function parseSeederName(string $name): array`
- `public static function renderCreateMigration(string $snakeName): string`
- `public static function renderDiffMigration(string $snakeName, array $up, array $down): string`
- `public static function renderSeeder(string $namespace, string $className): string`
- `public static function seederDirectory(Renesans\Application\Application $app, ?string $override = null): string`
- `public static function writeMigration(string $directory, string $snakeName, string $content): string`
- `public static function writeSeeder(string $directory, string $className, string $content, bool $force = false): string`

## `Renesans\Migrations\Command\MakeMigrationCommand`

**final class** · namespace `Renesans\Migrations\Command`

- Наследует: `Renesans\Console\AbstractCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function __construct(Renesans\Application\Application $app)`
- `public function configure(Renesans\Console\InputDefinition $definition): void`
- `public function description(): string`
- `public function execute(Renesans\Console\Input $input, Renesans\Console\Output $output): int`
- `public function name(): string`

## `Renesans\Migrations\Command\MakeSeederCommand`

**final class** · namespace `Renesans\Migrations\Command`

- Наследует: `Renesans\Console\AbstractCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function __construct(Renesans\Application\Application $app)`
- `public function configure(Renesans\Console\InputDefinition $definition): void`
- `public function description(): string`
- `public function execute(Renesans\Console\Input $input, Renesans\Console\Output $output): int`
- `public function name(): string`

## `Renesans\Migrations\Command\MigrateCommand`

**final class** · namespace `Renesans\Migrations\Command`

- Наследует: `Renesans\Console\AbstractCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function __construct(Renesans\Application\Application $app)`
- `public function configure(Renesans\Console\InputDefinition $definition): void`
- `public function description(): string`
- `public function execute(Renesans\Console\Input $input, Renesans\Console\Output $output): int`
- `public function name(): string`

## `Renesans\Migrations\Command\MigrateDiffCommand`

**final class** · namespace `Renesans\Migrations\Command`

- Наследует: `Renesans\Console\AbstractCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function __construct(Renesans\Application\Application $app)`
- `public function configure(Renesans\Console\InputDefinition $definition): void`
- `public function description(): string`
- `public function execute(Renesans\Console\Input $input, Renesans\Console\Output $output): int`
- `public function name(): string`

## `Renesans\Migrations\Command\MigrateFreshCommand`

**final class** · namespace `Renesans\Migrations\Command`

- Наследует: `Renesans\Console\AbstractCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function __construct(Renesans\Application\Application $app)`
- `public function configure(Renesans\Console\InputDefinition $definition): void`
- `public function description(): string`
- `public function execute(Renesans\Console\Input $input, Renesans\Console\Output $output): int`
- `public function name(): string`

## `Renesans\Migrations\Command\MigrateInstallCommand`

**final class** · namespace `Renesans\Migrations\Command`

- Наследует: `Renesans\Console\AbstractCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function __construct(Renesans\Application\Application $app)`
- `public function description(): string`
- `public function execute(Renesans\Console\Input $input, Renesans\Console\Output $output): int`
- `public function name(): string`

## `Renesans\Migrations\Command\MigrateRefreshCommand`

**final class** · namespace `Renesans\Migrations\Command`

- Наследует: `Renesans\Console\AbstractCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function __construct(Renesans\Application\Application $app)`
- `public function configure(Renesans\Console\InputDefinition $definition): void`
- `public function description(): string`
- `public function execute(Renesans\Console\Input $input, Renesans\Console\Output $output): int`
- `public function name(): string`

## `Renesans\Migrations\Command\MigrateResetCommand`

**final class** · namespace `Renesans\Migrations\Command`

- Наследует: `Renesans\Console\AbstractCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function __construct(Renesans\Application\Application $app)`
- `public function configure(Renesans\Console\InputDefinition $definition): void`
- `public function description(): string`
- `public function execute(Renesans\Console\Input $input, Renesans\Console\Output $output): int`
- `public function name(): string`

## `Renesans\Migrations\Command\MigrateRollbackCommand`

**final class** · namespace `Renesans\Migrations\Command`

- Наследует: `Renesans\Console\AbstractCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function __construct(Renesans\Application\Application $app)`
- `public function configure(Renesans\Console\InputDefinition $definition): void`
- `public function description(): string`
- `public function execute(Renesans\Console\Input $input, Renesans\Console\Output $output): int`
- `public function name(): string`

## `Renesans\Migrations\Command\MigrateSeedCommand`

**final class** · namespace `Renesans\Migrations\Command`

- Наследует: `Renesans\Migrations\Command\SeedCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function description(): string`
- `public function name(): string`

## `Renesans\Migrations\Command\MigrateStatusCommand`

**final class** · namespace `Renesans\Migrations\Command`

- Наследует: `Renesans\Console\AbstractCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function __construct(Renesans\Application\Application $app)`
- `public function description(): string`
- `public function execute(Renesans\Console\Input $input, Renesans\Console\Output $output): int`
- `public function name(): string`

## `Renesans\Migrations\Command\SeedCommand`

**class** · namespace `Renesans\Migrations\Command`

- Наследует: `Renesans\Console\AbstractCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function __construct(Renesans\Application\Application $app)`
- `public function configure(Renesans\Console\InputDefinition $definition): void`
- `public function description(): string`
- `public function execute(Renesans\Console\Input $input, Renesans\Console\Output $output): int`
- `public function name(): string`

## `Renesans\Migrations\Exception\MigrationException`

**final class** · namespace `Renesans\Migrations\Exception`

- Наследует: `RuntimeException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Migrations\MigrationInterface`

**interface** · namespace `Renesans\Migrations`

**Methods**

- `public function down(Renesans\Database\ConnectionInterface $connection): void`
- `public function up(Renesans\Database\ConnectionInterface $connection): void`

## `Renesans\Migrations\MigrationLoader`

**final class** · namespace `Renesans\Migrations`

**Methods**

- `public function __construct(array $paths = [])`
- `public function load(): array`

## `Renesans\Migrations\MigrationLock`

**final class** · namespace `Renesans\Migrations`

- Реализует: `Renesans\Migrations\MigrationLockInterface`

**Methods**

- `public function __construct(?string $lockDirectory = null)`
- `public function acquire(Renesans\Database\ConnectionInterface $connection, string $key): void`
- `public function release(Renesans\Database\ConnectionInterface $connection, string $key): void`

## `Renesans\Migrations\MigrationLockInterface`

**interface** · namespace `Renesans\Migrations`

**Methods**

- `public function acquire(Renesans\Database\ConnectionInterface $connection, string $key): void`
- `public function release(Renesans\Database\ConnectionInterface $connection, string $key): void`

## `Renesans\Migrations\MigrationRepository`

**final class** · namespace `Renesans\Migrations`

**Methods**

- `public function __construct(Renesans\Database\ConnectionInterface $connection, string $table = 'migrations')`
- `public function ensureTable(): void`
- `public function exists(): bool`
- `public function getByBatch(int $batch): array`
- `public function getLastBatch(): ?int`
- `public function getNextBatch(): int`
- `public function getPending(array $knownVersions): array`
- `public function getRan(): array`
- `public function has(string $version): bool`
- `public function log(string $version, string $name, int $batch, int $executionMs, ?string $appliedAt = null): void`
- `public function loggedVersions(): array`
- `public function remove(string $version): void`
- `public function table(): string`

## `Renesans\Migrations\MigrationServiceProvider`

**final class** · namespace `Renesans\Migrations`

- Реализует: `Renesans\Application\ServiceProviderInterface`

**Methods**

- `public function boot(Renesans\Application\Application $app): void`
- `public function register(Renesans\Application\Application $app): void`

## `Renesans\Migrations\Migrator`

**final class** · namespace `Renesans\Migrations`

**Methods**

- `public function __construct(Renesans\Database\ConnectionInterface $connection, Renesans\Migrations\MigrationLoader $loader, ?Renesans\Migrations\MigrationRepository $repository = null, ?Renesans\Migrations\MigrationLockInterface $lock = null, ?string $lockKey = 'renesans_migrations')`
- `public function fresh(): array` — Drops the whole schema and runs all migrations again.
- `public function getLoader(): Renesans\Migrations\MigrationLoader`
- `public function getRepository(): Renesans\Migrations\MigrationRepository`
- `public function install(): void` — Ensures the migrations journal table exists.
- `public function migrate(?int $limit = null, bool $dryRun = false): array`
- `public function pending(): array`
- `public function refresh(): array` — Rolls back every applied migration and runs all migrations again.
- `public function reset(): array` — Rolls back every applied migration regardless of its batch.
- `public function rollback(?int $steps = null, bool $dryRun = false): array`
- `public function status(): array`
- `public function wipe(): array` — Drops all user tables and views in the current schema.

## `Renesans\Migrations\OrmSchemaDiffer`

**final class** · namespace `Renesans\Migrations`

**Methods**

- `public function __construct(Renesans\Orm\EntityManager $entityManager, array $classes)`
- `public function diff(bool $dropExtraColumns = false): array`

## `Renesans\Migrations\SchemaWiper`

**final class** · namespace `Renesans\Migrations`

**Methods**

- `public function __construct(Renesans\Database\ConnectionInterface $connection)`
- `public function wipe(): array` — Drops all user tables, views and materialized views in the current schema.

## `Renesans\Migrations\Seeder\DatabaseSeeder`

**class** · namespace `Renesans\Migrations\Seeder`

Default application seeder entry point. Extend it and register the subclass in configuration under \`seeders.classes\`.

- Наследует: `Renesans\Migrations\Seeder\Seeder`
- Реализует: `Renesans\Migrations\Seeder\SeederInterface`

**Methods**

- `public function run(): void`

## `Renesans\Migrations\Seeder\Seeder`

**abstract class** · namespace `Renesans\Migrations\Seeder`

- Реализует: `Renesans\Migrations\Seeder\SeederInterface`

**Methods**

- `public function attachRunner(Renesans\Migrations\Seeder\SeederRunner $runner, ?callable $logger = null): void`
- `public function dependencies(): array` — Seeders that must run before this seeder.

## `Renesans\Migrations\Seeder\SeederInterface`

**interface** · namespace `Renesans\Migrations\Seeder`

**Methods**

- `public function run(): void`

## `Renesans\Migrations\Seeder\SeederRegistry`

**final class** · namespace `Renesans\Migrations\Seeder`

**Methods**

- `public function __construct(?callable $resolver = null)`
- `public function add(Renesans\Migrations\Seeder\SeederInterface|string $seeder): void`
- `public function all(): array`
- `public function has(string $class): bool`
- `public function resolve(string $class): Renesans\Migrations\Seeder\SeederInterface`

## `Renesans\Migrations\Seeder\SeederRunner`

**final class** · namespace `Renesans\Migrations\Seeder`

**Methods**

- `public function __construct(Renesans\Migrations\Seeder\SeederRegistry $registry)`
- `public function call(array|string $seeders): void` — Runs seeders from within an active run, skipping seeders already executed.
- `public function getRegistry(): Renesans\Migrations\Seeder\SeederRegistry`
- `public function run(?array $classes = null, ?callable $logger = null): array` — Runs the requested seeders and their dependencies in dependency order.

