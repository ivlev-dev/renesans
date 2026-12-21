# Пакет `renesans/console`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\Console`, `Renesans\Console\Command`, `Renesans\Console\Exception`, `Renesans\Console\Generator`. Публичных типов: 27.

## `Renesans\Console\AbstractCommand`

**abstract class** · namespace `Renesans\Console`

- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function configure(Renesans\Console\InputDefinition $definition): void`
- `public function description(): string`
- `public function execute(Renesans\Console\Input $input, Renesans\Console\Output $output): int`
- `public function interact(Renesans\Console\Input $input, Renesans\Console\Output $output, Renesans\Console\Interaction $interaction): void`

## `Renesans\Console\CommandInterface`

**interface** · namespace `Renesans\Console`

**Methods**

- `public function configure(Renesans\Console\InputDefinition $definition): void`
- `public function description(): string`
- `public function execute(Renesans\Console\Input $input, Renesans\Console\Output $output): int`
- `public function name(): string`

## `Renesans\Console\Command\AboutCommand`

**final class** · namespace `Renesans\Console\Command`

- Наследует: `Renesans\Console\AbstractCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function __construct(Renesans\Application\Application $app)`
- `public function configure(Renesans\Console\InputDefinition $definition): void`
- `public function description(): string`
- `public function execute(Renesans\Console\Input $input, Renesans\Console\Output $output): int`
- `public function name(): string`

## `Renesans\Console\Command\HelpCommand`

**final class** · namespace `Renesans\Console\Command`

- Наследует: `Renesans\Console\AbstractCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function __construct(Renesans\Console\Console $console)`
- `public function configure(Renesans\Console\InputDefinition $definition): void`
- `public function description(): string`
- `public function execute(Renesans\Console\Input $input, Renesans\Console\Output $output): int`
- `public function name(): string`
- `public function renderCommand(Renesans\Console\CommandInterface $command, Renesans\Console\Output $output): void`

## `Renesans\Console\Command\ListCommand`

**final class** · namespace `Renesans\Console\Command`

- Наследует: `Renesans\Console\AbstractCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function __construct(Renesans\Console\Console $console)`
- `public function description(): string`
- `public function execute(Renesans\Console\Input $input, Renesans\Console\Output $output): int`
- `public function name(): string`
- `public function render(Renesans\Console\Output $output): void`

## `Renesans\Console\Command\MakeCommandCommand`

**final class** · namespace `Renesans\Console\Command`

- Наследует: `Renesans\Console\Generator\AbstractGeneratorCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function description(): string`
- `public function name(): string`

## `Renesans\Console\Command\MakeControllerCommand`

**final class** · namespace `Renesans\Console\Command`

- Наследует: `Renesans\Console\Generator\AbstractGeneratorCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function description(): string`
- `public function name(): string`

## `Renesans\Console\Command\MakeMiddlewareCommand`

**final class** · namespace `Renesans\Console\Command`

- Наследует: `Renesans\Console\Generator\AbstractGeneratorCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function description(): string`
- `public function name(): string`

## `Renesans\Console\Command\MakeProviderCommand`

**final class** · namespace `Renesans\Console\Command`

- Наследует: `Renesans\Console\Generator\AbstractGeneratorCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function description(): string`
- `public function name(): string`

## `Renesans\Console\Command\MakeRequestCommand`

**final class** · namespace `Renesans\Console\Command`

- Наследует: `Renesans\Console\Generator\AbstractGeneratorCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function description(): string`
- `public function name(): string`

## `Renesans\Console\Command\MakeTestCommand`

**final class** · namespace `Renesans\Console\Command`

- Наследует: `Renesans\Console\Generator\AbstractGeneratorCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function description(): string`
- `public function name(): string`

## `Renesans\Console\Command\RouteListCommand`

**final class** · namespace `Renesans\Console\Command`

- Наследует: `Renesans\Console\AbstractCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function __construct(Renesans\Application\Application $app)`
- `public function configure(Renesans\Console\InputDefinition $definition): void`
- `public function description(): string`
- `public function execute(Renesans\Console\Input $input, Renesans\Console\Output $output): int`
- `public function name(): string`

## `Renesans\Console\Console`

**final class** · namespace `Renesans\Console`

**Methods**

- `public function __construct()`
- `public function add(Renesans\Console\CommandInterface $command): Renesans\Console\Console`
- `public function buildDefinition(Renesans\Console\CommandInterface $command): Renesans\Console\InputDefinition`
- `public function commands(): array`
- `public function get(string $name): Renesans\Console\CommandInterface`
- `public function has(string $name): bool`
- `public function run(?array $argv = null, ?Renesans\Console\Output $output = null, ?Renesans\Console\Interaction $interaction = null): int`

## `Renesans\Console\ConsoleKernel`

**final class** · namespace `Renesans\Console`

**Methods**

- `public function __construct(Renesans\Application\Application $app, ?Renesans\Console\Console $console = null)`
- `public function getConsole(): Renesans\Console\Console`
- `public function run(?array $argv = null, ?Renesans\Console\Output $output = null, ?Renesans\Console\Interaction $interaction = null): int`

## `Renesans\Console\Exception\CommandNotFoundException`

**final class** · namespace `Renesans\Console\Exception`

- Наследует: `Renesans\Console\Exception\ConsoleException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Console\Exception\ConsoleException`

**class** · namespace `Renesans\Console\Exception`

- Наследует: `RuntimeException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Console\Exception\InvalidInputException`

**final class** · namespace `Renesans\Console\Exception`

- Наследует: `Renesans\Console\Exception\ConsoleException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Console\Generator\AbstractGeneratorCommand`

**abstract class** · namespace `Renesans\Console\Generator`

- Наследует: `Renesans\Console\AbstractCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function __construct(Renesans\Application\Application $app)`
- `public function configure(Renesans\Console\InputDefinition $definition): void`
- `public function execute(Renesans\Console\Input $input, Renesans\Console\Output $output): int`

## `Renesans\Console\Input`

**final class** · namespace `Renesans\Console`

**Methods**

- `public function __construct(array $arguments = [], array $options = [], array $providedOptions = [])`
- `public function getArgument(string $name): mixed`
- `public function getArguments(): array`
- `public function getOption(string $name): mixed`
- `public function getOptions(): array`
- `public function hasArgument(string $name): bool`
- `public function hasOption(string $name): bool`

## `Renesans\Console\InputArgument`

**final class** · namespace `Renesans\Console`

**Methods**

- `public function __construct(string $name, string $description = '', bool $required = false, mixed $default = null, bool $isArray = false)`
- `public function getDefault(): mixed`
- `public function getDescription(): string`
- `public function getName(): string`
- `public function isArray(): bool`
- `public function isRequired(): bool`

## `Renesans\Console\InputDefinition`

**final class** · namespace `Renesans\Console`

**Methods**

- `public function addArgument(Renesans\Console\InputArgument $argument): Renesans\Console\InputDefinition`
- `public function addOption(Renesans\Console\InputOption $option): Renesans\Console\InputDefinition`
- `public function getArgument(string $name): Renesans\Console\InputArgument`
- `public function getArguments(): array`
- `public function getOption(string $name): Renesans\Console\InputOption`
- `public function getOptions(): array`
- `public function hasArgument(string $name): bool`
- `public function hasOption(string $name): bool`
- `public function parse(array $tokens): Renesans\Console\Input`

## `Renesans\Console\InputOption`

**final class** · namespace `Renesans\Console`

**Cases / Constants**

- `public const VALUE_IS_ARRAY = 8`
- `public const VALUE_NONE = 1`
- `public const VALUE_OPTIONAL = 4`
- `public const VALUE_REQUIRED = 2`

**Methods**

- `public function __construct(string $name, ?string $shortcut = null, int $mode = self::VALUE_NONE, string $description = '', mixed $default = null)`
- `public function acceptValue(): bool`
- `public function getDefault(): mixed`
- `public function getDescription(): string`
- `public function getName(): string`
- `public function getShortcut(): ?string`
- `public function isArray(): bool`
- `public function isValueOptional(): bool`
- `public function isValueRequired(): bool`
- `public function isValueRequiredOrOptional(): bool`

## `Renesans\Console\Interaction`

**final class** · namespace `Renesans\Console`

**Methods**

- `public function __construct(mixed $input = null, ?Renesans\Console\Output $output = null)`
- `public function ask(string $question, ?string $default = null, ?callable $validator = null): mixed`
- `public function choice(string $question, array $choices, mixed $default = null): mixed`
- `public function confirm(string $question, bool $default = true): bool`

## `Renesans\Console\InteractiveCommandInterface`

**interface** · namespace `Renesans\Console`

**Methods**

- `public function interact(Renesans\Console\Input $input, Renesans\Console\Output $output, Renesans\Console\Interaction $interaction): void`

## `Renesans\Console\Output`

**final class** · namespace `Renesans\Console`

**Cases / Constants**

- `public const VERBOSITY_DEBUG = 4`
- `public const VERBOSITY_NORMAL = 1`
- `public const VERBOSITY_QUIET = 0`
- `public const VERBOSITY_VERBOSE = 2`
- `public const VERBOSITY_VERY_VERBOSE = 3`

**Methods**

- `public function __construct(mixed $stdout = null, mixed $stderr = null, ?bool $decorated = null)`
- `public function formatTags(string $text): string`
- `public function getVerbosity(): int`
- `public function isDecorated(): bool`
- `public function isQuiet(): bool`
- `public function setDecorated(bool $decorated): void`
- `public function setQuiet(bool $quiet): void`
- `public function setVerbosity(int $verbosity): void`
- `public function stripTags(string $text): string`
- `public function write(string $message): void`
- `public function writeError(string $message): void`
- `public function writeln(string $message = ''): void`
- `public function writelnError(string $message = ''): void`

## `Renesans\Console\ProgressBar`

**final class** · namespace `Renesans\Console`

**Methods**

- `public function __construct(Renesans\Console\Output $output, int $max = 0)`
- `public function advance(int $step = 1): void`
- `public function finish(): void`
- `public function getMax(): int`
- `public function getProgress(): int`
- `public function setProgress(int $progress): void`
- `public function start(?int $max = null): void`

## `Renesans\Console\Table`

**final class** · namespace `Renesans\Console`

**Methods**

- `public function __construct(array $headers = [], array $rows = [])`
- `public function addRow(array $row): Renesans\Console\Table`
- `public function render(Renesans\Console\Output $output): void`
- `public function setHeaders(array $headers): Renesans\Console\Table`
- `public function setRows(array $rows): Renesans\Console\Table`

