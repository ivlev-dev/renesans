# Пакет `renesans/application-bindings`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\Bindings\Cache`, `Renesans\Bindings\Console`, `Renesans\Bindings\Console\Command`, `Renesans\Bindings\Console\Generator`, `Renesans\Bindings\Csrf`, `Renesans\Bindings\Events`, `Renesans\Bindings\Features`, `Renesans\Bindings\Filesystem`, `Renesans\Bindings\Logger`, `Renesans\Bindings\Mailer`, `Renesans\Bindings\Migrations`, `Renesans\Bindings\Migrations\Command`, `Renesans\Bindings\Observability`, `Renesans\Bindings\Orm`, `Renesans\Bindings\Orm\Command`, `Renesans\Bindings\Queue`, `Renesans\Bindings\Queue\Command`, `Renesans\Bindings\RateLimit`, `Renesans\Bindings\Scheduler`, `Renesans\Bindings\Scheduler\Command`, `Renesans\Bindings\Security`, `Renesans\Bindings\Session`, `Renesans\Bindings\WebSocket`, `Renesans\Bindings\Webhooks`. Публичных типов: 52.

## `Renesans\Bindings\Cache\CacheServiceProvider`

**final class** · namespace `Renesans\Bindings\Cache`

- Реализует: `Renesans\Application\ServiceProviderInterface`

**Methods**

- `public function boot(Renesans\Application\Application $app): void`
- `public function register(Renesans\Application\Application $app): void`

## `Renesans\Bindings\Console\Command\AboutCommand`

**final class** · namespace `Renesans\Bindings\Console\Command`

- Наследует: `Renesans\Console\AbstractCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function __construct(Renesans\Application\Application $app)`
- `public function configure(Renesans\Console\InputDefinition $definition): void`
- `public function description(): string`
- `public function execute(Renesans\Console\Input $input, Renesans\Console\Output $output): int`
- `public function name(): string`

## `Renesans\Bindings\Console\Command\MakeCommandCommand`

**final class** · namespace `Renesans\Bindings\Console\Command`

- Наследует: `Renesans\Bindings\Console\Generator\AbstractGeneratorCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function description(): string`
- `public function name(): string`

## `Renesans\Bindings\Console\Command\MakeControllerCommand`

**final class** · namespace `Renesans\Bindings\Console\Command`

- Наследует: `Renesans\Bindings\Console\Generator\AbstractGeneratorCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function description(): string`
- `public function name(): string`

## `Renesans\Bindings\Console\Command\MakeMiddlewareCommand`

**final class** · namespace `Renesans\Bindings\Console\Command`

- Наследует: `Renesans\Bindings\Console\Generator\AbstractGeneratorCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function description(): string`
- `public function name(): string`

## `Renesans\Bindings\Console\Command\MakeProviderCommand`

**final class** · namespace `Renesans\Bindings\Console\Command`

- Наследует: `Renesans\Bindings\Console\Generator\AbstractGeneratorCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function description(): string`
- `public function name(): string`

## `Renesans\Bindings\Console\Command\MakeRequestCommand`

**final class** · namespace `Renesans\Bindings\Console\Command`

- Наследует: `Renesans\Bindings\Console\Generator\AbstractGeneratorCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function description(): string`
- `public function name(): string`

## `Renesans\Bindings\Console\Command\MakeTestCommand`

**final class** · namespace `Renesans\Bindings\Console\Command`

- Наследует: `Renesans\Bindings\Console\Generator\AbstractGeneratorCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function description(): string`
- `public function name(): string`

## `Renesans\Bindings\Console\Command\RouteListCommand`

**final class** · namespace `Renesans\Bindings\Console\Command`

- Наследует: `Renesans\Console\AbstractCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function __construct(Renesans\Application\Application $app)`
- `public function configure(Renesans\Console\InputDefinition $definition): void`
- `public function description(): string`
- `public function execute(Renesans\Console\Input $input, Renesans\Console\Output $output): int`
- `public function name(): string`

## `Renesans\Bindings\Console\ConsoleKernel`

**final class** · namespace `Renesans\Bindings\Console`

**Methods**

- `public function __construct(Renesans\Application\Application $app, ?Renesans\Console\Console $console = null)`
- `public function getConsole(): Renesans\Console\Console`
- `public function run(?array $argv = null, ?Renesans\Console\Output $output = null, ?Renesans\Console\Interaction $interaction = null): int`

## `Renesans\Bindings\Console\Generator\AbstractGeneratorCommand`

**abstract class** · namespace `Renesans\Bindings\Console\Generator`

- Наследует: `Renesans\Console\AbstractCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function __construct(Renesans\Application\Application $app)`
- `public function configure(Renesans\Console\InputDefinition $definition): void`
- `public function execute(Renesans\Console\Input $input, Renesans\Console\Output $output): int`

## `Renesans\Bindings\Csrf\CsrfServiceProvider`

**final class** · namespace `Renesans\Bindings\Csrf`

- Реализует: `Renesans\Application\ServiceProviderInterface`

**Methods**

- `public function boot(Renesans\Application\Application $app): void`
- `public function register(Renesans\Application\Application $app): void`

## `Renesans\Bindings\Events\EventServiceProvider`

**final class** · namespace `Renesans\Bindings\Events`

- Реализует: `Renesans\Application\ServiceProviderInterface`

**Methods**

- `public function __construct()`
- `public function boot(Renesans\Application\Application $app): void`
- `public function register(Renesans\Application\Application $app): void`

## `Renesans\Bindings\Features\FeaturesServiceProvider`

**final class** · namespace `Renesans\Bindings\Features`

- Реализует: `Renesans\Application\ServiceProviderInterface`

**Methods**

- `public function boot(Renesans\Application\Application $app): void`
- `public function register(Renesans\Application\Application $app): void`

## `Renesans\Bindings\Filesystem\FilesystemServiceProvider`

**final class** · namespace `Renesans\Bindings\Filesystem`

- Реализует: `Renesans\Application\ServiceProviderInterface`

**Methods**

- `public function boot(Renesans\Application\Application $app): void`
- `public function register(Renesans\Application\Application $app): void`

## `Renesans\Bindings\Logger\LoggerServiceProvider`

**final class** · namespace `Renesans\Bindings\Logger`

- Реализует: `Renesans\Application\ServiceProviderInterface`

**Methods**

- `public function boot(Renesans\Application\Application $app): void`
- `public function register(Renesans\Application\Application $app): void`

## `Renesans\Bindings\Mailer\MailerServiceProvider`

**final class** · namespace `Renesans\Bindings\Mailer`

- Реализует: `Renesans\Application\ServiceProviderInterface`

**Methods**

- `public function boot(Renesans\Application\Application $app): void`
- `public function register(Renesans\Application\Application $app): void`

## `Renesans\Bindings\Migrations\Command\CommandUtils`

**final class** · namespace `Renesans\Bindings\Migrations\Command`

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

## `Renesans\Bindings\Migrations\Command\MakeMigrationCommand`

**final class** · namespace `Renesans\Bindings\Migrations\Command`

- Наследует: `Renesans\Console\AbstractCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function __construct(Renesans\Application\Application $app)`
- `public function configure(Renesans\Console\InputDefinition $definition): void`
- `public function description(): string`
- `public function execute(Renesans\Console\Input $input, Renesans\Console\Output $output): int`
- `public function name(): string`

## `Renesans\Bindings\Migrations\Command\MakeSeederCommand`

**final class** · namespace `Renesans\Bindings\Migrations\Command`

- Наследует: `Renesans\Console\AbstractCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function __construct(Renesans\Application\Application $app)`
- `public function configure(Renesans\Console\InputDefinition $definition): void`
- `public function description(): string`
- `public function execute(Renesans\Console\Input $input, Renesans\Console\Output $output): int`
- `public function name(): string`

## `Renesans\Bindings\Migrations\Command\MigrateCommand`

**final class** · namespace `Renesans\Bindings\Migrations\Command`

- Наследует: `Renesans\Console\AbstractCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function __construct(Renesans\Application\Application $app)`
- `public function configure(Renesans\Console\InputDefinition $definition): void`
- `public function description(): string`
- `public function execute(Renesans\Console\Input $input, Renesans\Console\Output $output): int`
- `public function name(): string`

## `Renesans\Bindings\Migrations\Command\MigrateDiffCommand`

**final class** · namespace `Renesans\Bindings\Migrations\Command`

- Наследует: `Renesans\Console\AbstractCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function __construct(Renesans\Application\Application $app)`
- `public function configure(Renesans\Console\InputDefinition $definition): void`
- `public function description(): string`
- `public function execute(Renesans\Console\Input $input, Renesans\Console\Output $output): int`
- `public function name(): string`

## `Renesans\Bindings\Migrations\Command\MigrateFreshCommand`

**final class** · namespace `Renesans\Bindings\Migrations\Command`

- Наследует: `Renesans\Console\AbstractCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function __construct(Renesans\Application\Application $app)`
- `public function configure(Renesans\Console\InputDefinition $definition): void`
- `public function description(): string`
- `public function execute(Renesans\Console\Input $input, Renesans\Console\Output $output): int`
- `public function name(): string`

## `Renesans\Bindings\Migrations\Command\MigrateInstallCommand`

**final class** · namespace `Renesans\Bindings\Migrations\Command`

- Наследует: `Renesans\Console\AbstractCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function __construct(Renesans\Application\Application $app)`
- `public function description(): string`
- `public function execute(Renesans\Console\Input $input, Renesans\Console\Output $output): int`
- `public function name(): string`

## `Renesans\Bindings\Migrations\Command\MigrateRefreshCommand`

**final class** · namespace `Renesans\Bindings\Migrations\Command`

- Наследует: `Renesans\Console\AbstractCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function __construct(Renesans\Application\Application $app)`
- `public function configure(Renesans\Console\InputDefinition $definition): void`
- `public function description(): string`
- `public function execute(Renesans\Console\Input $input, Renesans\Console\Output $output): int`
- `public function name(): string`

## `Renesans\Bindings\Migrations\Command\MigrateResetCommand`

**final class** · namespace `Renesans\Bindings\Migrations\Command`

- Наследует: `Renesans\Console\AbstractCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function __construct(Renesans\Application\Application $app)`
- `public function configure(Renesans\Console\InputDefinition $definition): void`
- `public function description(): string`
- `public function execute(Renesans\Console\Input $input, Renesans\Console\Output $output): int`
- `public function name(): string`

## `Renesans\Bindings\Migrations\Command\MigrateRollbackCommand`

**final class** · namespace `Renesans\Bindings\Migrations\Command`

- Наследует: `Renesans\Console\AbstractCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function __construct(Renesans\Application\Application $app)`
- `public function configure(Renesans\Console\InputDefinition $definition): void`
- `public function description(): string`
- `public function execute(Renesans\Console\Input $input, Renesans\Console\Output $output): int`
- `public function name(): string`

## `Renesans\Bindings\Migrations\Command\MigrateSeedCommand`

**final class** · namespace `Renesans\Bindings\Migrations\Command`

- Наследует: `Renesans\Bindings\Migrations\Command\SeedCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function description(): string`
- `public function name(): string`

## `Renesans\Bindings\Migrations\Command\MigrateStatusCommand`

**final class** · namespace `Renesans\Bindings\Migrations\Command`

- Наследует: `Renesans\Console\AbstractCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function __construct(Renesans\Application\Application $app)`
- `public function description(): string`
- `public function execute(Renesans\Console\Input $input, Renesans\Console\Output $output): int`
- `public function name(): string`

## `Renesans\Bindings\Migrations\Command\SeedCommand`

**class** · namespace `Renesans\Bindings\Migrations\Command`

- Наследует: `Renesans\Console\AbstractCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function __construct(Renesans\Application\Application $app)`
- `public function configure(Renesans\Console\InputDefinition $definition): void`
- `public function description(): string`
- `public function execute(Renesans\Console\Input $input, Renesans\Console\Output $output): int`
- `public function name(): string`

## `Renesans\Bindings\Migrations\MigrationServiceProvider`

**final class** · namespace `Renesans\Bindings\Migrations`

- Реализует: `Renesans\Application\ServiceProviderInterface`

**Methods**

- `public function boot(Renesans\Application\Application $app): void`
- `public function register(Renesans\Application\Application $app): void`

## `Renesans\Bindings\Observability\ObservabilityServiceProvider`

**final class** · namespace `Renesans\Bindings\Observability`

- Реализует: `Renesans\Application\ServiceProviderInterface`

**Methods**

- `public function boot(Renesans\Application\Application $app): void`
- `public function register(Renesans\Application\Application $app): void`

## `Renesans\Bindings\Orm\Command\MakeEntityCommand`

**final class** · namespace `Renesans\Bindings\Orm\Command`

- Наследует: `Renesans\Console\AbstractCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function __construct(Renesans\Application\Application $app)`
- `public function configure(Renesans\Console\InputDefinition $definition): void`
- `public function description(): string`
- `public function execute(Renesans\Console\Input $input, Renesans\Console\Output $output): int`
- `public function name(): string`

## `Renesans\Bindings\Orm\Command\SchemaCreateCommand`

**final class** · namespace `Renesans\Bindings\Orm\Command`

- Наследует: `Renesans\Console\AbstractCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function __construct(Renesans\Application\Application $app)`
- `public function configure(Renesans\Console\InputDefinition $definition): void`
- `public function description(): string`
- `public function execute(Renesans\Console\Input $input, Renesans\Console\Output $output): int`
- `public function name(): string`

## `Renesans\Bindings\Orm\Command\SchemaDropCommand`

**final class** · namespace `Renesans\Bindings\Orm\Command`

- Наследует: `Renesans\Console\AbstractCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function __construct(Renesans\Application\Application $app)`
- `public function configure(Renesans\Console\InputDefinition $definition): void`
- `public function description(): string`
- `public function execute(Renesans\Console\Input $input, Renesans\Console\Output $output): int`
- `public function name(): string`

## `Renesans\Bindings\Orm\OrmServiceProvider`

**final class** · namespace `Renesans\Bindings\Orm`

- Реализует: `Renesans\Application\ServiceProviderInterface`

**Methods**

- `public function boot(Renesans\Application\Application $app): void`
- `public function register(Renesans\Application\Application $app): void`

## `Renesans\Bindings\Queue\Command\CommandUtils`

**final class** · namespace `Renesans\Bindings\Queue\Command`

**Methods**

- `public static function connectionOption(Renesans\Console\Input $input): ?string`
- `public static function manager(Renesans\Application\Application $app): Renesans\Queue\QueueManager`
- `public static function nullableFloatOption(Renesans\Console\Input $input, string $name): ?float`
- `public static function nullableIntOption(Renesans\Console\Input $input, string $name): ?int`
- `public static function queueOption(Renesans\Console\Input $input, Renesans\Queue\QueueManager $manager, ?string $connection): string`
- `public static function runInCoroutine(Renesans\Application\Application $app, callable $callback): mixed`

## `Renesans\Bindings\Queue\Command\QueueFailedCommand`

**final class** · namespace `Renesans\Bindings\Queue\Command`

- Наследует: `Renesans\Console\AbstractCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function __construct(Renesans\Application\Application $app)`
- `public function configure(Renesans\Console\InputDefinition $definition): void`
- `public function description(): string`
- `public function execute(Renesans\Console\Input $input, Renesans\Console\Output $output): int`
- `public function name(): string`

## `Renesans\Bindings\Queue\Command\QueueFlushCommand`

**final class** · namespace `Renesans\Bindings\Queue\Command`

- Наследует: `Renesans\Console\AbstractCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function __construct(Renesans\Application\Application $app)`
- `public function configure(Renesans\Console\InputDefinition $definition): void`
- `public function description(): string`
- `public function execute(Renesans\Console\Input $input, Renesans\Console\Output $output): int`
- `public function name(): string`

## `Renesans\Bindings\Queue\Command\QueueRetryCommand`

**final class** · namespace `Renesans\Bindings\Queue\Command`

- Наследует: `Renesans\Console\AbstractCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function __construct(Renesans\Application\Application $app)`
- `public function configure(Renesans\Console\InputDefinition $definition): void`
- `public function description(): string`
- `public function execute(Renesans\Console\Input $input, Renesans\Console\Output $output): int`
- `public function name(): string`

## `Renesans\Bindings\Queue\Command\QueueWorkCommand`

**final class** · namespace `Renesans\Bindings\Queue\Command`

- Наследует: `Renesans\Console\AbstractCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function __construct(Renesans\Application\Application $app)`
- `public function configure(Renesans\Console\InputDefinition $definition): void`
- `public function description(): string`
- `public function execute(Renesans\Console\Input $input, Renesans\Console\Output $output): int`
- `public function name(): string`

## `Renesans\Bindings\Queue\QueueServiceProvider`

**final class** · namespace `Renesans\Bindings\Queue`

- Реализует: `Renesans\Application\ServiceProviderInterface`

**Methods**

- `public function boot(Renesans\Application\Application $app): void`
- `public function register(Renesans\Application\Application $app): void`

## `Renesans\Bindings\RateLimit\RateLimitServiceProvider`

**final class** · namespace `Renesans\Bindings\RateLimit`

- Реализует: `Renesans\Application\ServiceProviderInterface`

**Methods**

- `public function boot(Renesans\Application\Application $app): void`
- `public function register(Renesans\Application\Application $app): void`

## `Renesans\Bindings\Scheduler\Command\CommandUtils`

**final class** · namespace `Renesans\Bindings\Scheduler\Command`

**Methods**

- `public static function nullableFloatOption(Renesans\Console\Input $input, string $name): ?float`
- `public static function nullableIntOption(Renesans\Console\Input $input, string $name): ?int`
- `public static function runInCoroutine(Renesans\Application\Application $app, callable $callback): mixed`
- `public static function scheduler(Renesans\Application\Application $app): Renesans\Scheduler\Scheduler`

## `Renesans\Bindings\Scheduler\Command\ScheduleListCommand`

**final class** · namespace `Renesans\Bindings\Scheduler\Command`

- Наследует: `Renesans\Console\AbstractCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function __construct(Renesans\Application\Application $app)`
- `public function description(): string`
- `public function execute(Renesans\Console\Input $input, Renesans\Console\Output $output): int`
- `public function name(): string`

## `Renesans\Bindings\Scheduler\Command\ScheduleRunCommand`

**final class** · namespace `Renesans\Bindings\Scheduler\Command`

- Наследует: `Renesans\Console\AbstractCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function __construct(Renesans\Application\Application $app)`
- `public function description(): string`
- `public function execute(Renesans\Console\Input $input, Renesans\Console\Output $output): int`
- `public function name(): string`

## `Renesans\Bindings\Scheduler\Command\ScheduleWorkCommand`

**final class** · namespace `Renesans\Bindings\Scheduler\Command`

- Наследует: `Renesans\Console\AbstractCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function __construct(Renesans\Application\Application $app)`
- `public function configure(Renesans\Console\InputDefinition $definition): void`
- `public function description(): string`
- `public function execute(Renesans\Console\Input $input, Renesans\Console\Output $output): int`
- `public function name(): string`

## `Renesans\Bindings\Scheduler\SchedulerServiceProvider`

**final class** · namespace `Renesans\Bindings\Scheduler`

- Реализует: `Renesans\Application\ServiceProviderInterface`

**Methods**

- `public function boot(Renesans\Application\Application $app): void`
- `public function register(Renesans\Application\Application $app): void`

## `Renesans\Bindings\Security\SecurityServiceProvider`

**final class** · namespace `Renesans\Bindings\Security`

- Реализует: `Renesans\Application\ServiceProviderInterface`

**Methods**

- `public function boot(Renesans\Application\Application $app): void`
- `public function register(Renesans\Application\Application $app): void`

## `Renesans\Bindings\Session\SessionServiceProvider`

**final class** · namespace `Renesans\Bindings\Session`

- Реализует: `Renesans\Application\ServiceProviderInterface`

**Methods**

- `public function boot(Renesans\Application\Application $app): void`
- `public function register(Renesans\Application\Application $app): void`

## `Renesans\Bindings\WebSocket\WebSocketServiceProvider`

**final class** · namespace `Renesans\Bindings\WebSocket`

- Реализует: `Renesans\Application\ServiceProviderInterface`

**Methods**

- `public function boot(Renesans\Application\Application $app): void`
- `public function register(Renesans\Application\Application $app): void`

## `Renesans\Bindings\Webhooks\WebhooksServiceProvider`

**final class** · namespace `Renesans\Bindings\Webhooks`

- Реализует: `Renesans\Application\ServiceProviderInterface`

**Methods**

- `public function boot(Renesans\Application\Application $app): void`
- `public function register(Renesans\Application\Application $app): void`

