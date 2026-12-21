# Пакет `renesans/dev-server`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\DevServer`. Публичных типов: 11.

## `Renesans\DevServer\ChangeCollector`

**final class** · namespace `Renesans\DevServer`

**Methods**

- `public function isEmpty(): bool`
- `public function merge(Renesans\DevServer\FileChange $change): void`
- `public function toBatch(): Renesans\DevServer\FileChangeBatch`
- `public function toList(): array`

## `Renesans\DevServer\ChildProcess`

**final class** · namespace `Renesans\DevServer`

- Реализует: `Renesans\DevServer\ProcessInterface`

**Methods**

- `public function __construct(array|string $command, ?string $workingDirectory = null, array $env = [], bool $inheritEnv = true, mixed $stdout = null, mixed $stderr = null)`
- `public function __destruct()`
- `public function close(): void`
- `public function getExitCode(): ?int`
- `public function getPid(): ?int`
- `public function isRunning(): bool`
- `public function sendSignal(int $signal): bool`
- `public function stop(float $timeoutSeconds, ?int $signal = null): int`
- `public function wait(): int`

## `Renesans\DevServer\DevServer`

**final class** · namespace `Renesans\DevServer`

**Methods**

- `public function __construct(array|string $command, Renesans\DevServer\DevServerOptions $options, ?callable $output = null, ?Renesans\DevServer\FileWatcherInterface $watcher = null, ?callable $processFactory = null)`
- `public function getPid(): ?int`
- `public function getRestartCount(): int`
- `public function run(): int`
- `public function stop(): void`

## `Renesans\DevServer\DevServerOptions`

**final readonly class** · namespace `Renesans\DevServer`

**Properties**

- `public readonly ?int $maxRestarts`
- `public readonly ?string $workingDirectory`
- `public readonly array $env`
- `public readonly array $extensions`
- `public readonly array $ignorePatterns`
- `public readonly array $watchPaths`
- `public readonly bool $clearScreen`
- `public readonly bool $inheritEnv`
- `public readonly bool $restartOnCrash`
- `public readonly bool $restartOnStart`
- `public readonly bool $verbose`
- `public readonly float $stopTimeoutSeconds`
- `public readonly int $debounceMs`
- `public readonly int $restartDelayMs`
- `public readonly int $signal`

**Methods**

- `public function __construct(array $watchPaths = [], array $ignorePatterns = [0 => 'vendor', 1 => 'node_modules', 2 => '.git', 3 => '.phpunit.cache'], array $extensions = [0 => 'php'], int $debounceMs = 150, int $restartDelayMs = 0, float $stopTimeoutSeconds = 5.0, int $signal = Renesans\DevServer\SIGTERM, ?string $workingDirectory = null, array $env = [], bool $inheritEnv = true, bool $restartOnStart = true, bool $clearScreen = false, bool $verbose = false, ?int $maxRestarts = null, bool $restartOnCrash = false)`

## `Renesans\DevServer\FileChange`

**final readonly class** · namespace `Renesans\DevServer`

**Properties**

- `public readonly Renesans\DevServer\FileChangeType $type`
- `public readonly bool $isDirectory`
- `public readonly string $path`

**Methods**

- `public function __construct(string $path, Renesans\DevServer\FileChangeType $type, bool $isDirectory = false)`

## `Renesans\DevServer\FileChangeBatch`

**final readonly class** · namespace `Renesans\DevServer`

**Properties**

- `public readonly array $changes`

**Methods**

- `public function __construct(array $changes)`
- `public function count(): int`
- `public function isEmpty(): bool`
- `public function paths(): array`

## `Renesans\DevServer\FileChangeType`

**final enum** · namespace `Renesans\DevServer`

- Реализует: `BackedEnum`, `UnitEnum`

**Properties**

- `public readonly string $name`
- `public readonly string $value`

**Methods**

- `public static function cases(): array`
- `public static function from(string|int $value): static`
- `public static function tryFrom(string|int $value): ?static`

## `Renesans\DevServer\FileWatcherInterface`

**interface** · namespace `Renesans\DevServer`

**Methods**

- `public function close(): void`
- `public function nextBatch(float $timeoutSeconds): ?Renesans\DevServer\FileChangeBatch`

## `Renesans\DevServer\InotifyWatcher`

**final class** · namespace `Renesans\DevServer`

- Реализует: `Renesans\DevServer\FileWatcherInterface`

**Methods**

- `public function __construct(array $paths, array $ignorePatterns = [], array $extensions = [], int $debounceMs = 150)`
- `public function __destruct()`
- `public function close(): void`
- `public function nextBatch(float $timeoutSeconds): ?Renesans\DevServer\FileChangeBatch`

## `Renesans\DevServer\PathFilter`

**final class** · namespace `Renesans\DevServer`

**Methods**

- `public function __construct(array $roots, array $ignorePatterns = [], array $extensions = [])`
- `public function extensionAllowed(string $path): bool`
- `public function isIgnored(string $path): bool`

## `Renesans\DevServer\ProcessInterface`

**interface** · namespace `Renesans\DevServer`

**Methods**

- `public function close(): void`
- `public function getExitCode(): ?int`
- `public function getPid(): ?int`
- `public function isRunning(): bool`
- `public function sendSignal(int $signal): bool`
- `public function stop(float $timeoutSeconds, ?int $signal = null): int`
- `public function wait(): int`

