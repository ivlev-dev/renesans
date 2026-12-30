# Пакет `renesans/runtime`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\Runtime`. Публичных типов: 5.

## `Renesans\Runtime\Runtime`

**final class** · namespace `Renesans\Runtime`

**Methods**

- `public function __construct(callable|array|string $worker, ?Renesans\Runtime\RuntimeOptions $options = null, Psr\Log\LoggerInterface|callable|null $logger = null, ?callable $workerAdapter = null)`
- `public function getGeneration(): int`
- `public function getOptions(): Renesans\Runtime\RuntimeOptions`
- `public function getWorkers(): array`
- `public function run(): int`
- `public function stop(int $exitCode = 0): void`

## `Renesans\Runtime\RuntimeOptions`

**final readonly class** · namespace `Renesans\Runtime`

**Properties**

- `public readonly ?float $commandReadyFallback`
- `public readonly ?int $maxRestarts`
- `public readonly ?int $memoryLimitMb`
- `public readonly float $gracefulTimeout`
- `public readonly float $maxRestartBackoff`
- `public readonly float $memoryCheckInterval`
- `public readonly float $reloadTimeout`
- `public readonly float $restartBackoff`
- `public readonly float $restartResetSeconds`
- `public readonly float $startupTimeout`
- `public readonly int $maxReloadAttempts`
- `public readonly int $workers`

**Methods**

- `public function __construct(int $workers = 1, float $gracefulTimeout = 10.0, ?int $maxRestarts = 5, float $restartBackoff = 0.1, float $maxRestartBackoff = 5.0, float $restartResetSeconds = 60.0, ?int $memoryLimitMb = null, float $memoryCheckInterval = 0.5, float $startupTimeout = 10.0, float $reloadTimeout = 30.0, int $maxReloadAttempts = 3, ?float $commandReadyFallback = null)`

## `Renesans\Runtime\WorkerInterface`

**interface** · namespace `Renesans\Runtime`

**Methods**

- `public function reload(): void`
- `public function run(): void`
- `public function start(): void`
- `public function stop(?float $timeout = null): void`

## `Renesans\Runtime\WorkerProcess`

**final class** · namespace `Renesans\Runtime`

**Methods**

- `public function __construct(int $id, int $pid, int $generation, float $startedAt)`
- `public function getGeneration(): int`
- `public function getId(): int`
- `public function getLastError(): ?string`
- `public function getMemoryMb(): float`
- `public function getPid(): int`
- `public function getStartedAt(): float`
- `public function getStartupDeadline(): float`
- `public function getStatus(): Renesans\Runtime\WorkerStatus`
- `public function getStopDeadline(): float`
- `public function isKillSent(): bool`
- `public function isMemoryRestart(): bool`
- `public function isReady(): bool`
- `public function isStopping(): bool`
- `public function markKillSent(): void`
- `public function markMemoryRestart(): void`
- `public function setLastError(string $lastError): void`
- `public function setMemoryMb(float $memoryMb): void`
- `public function setStartupDeadline(float $startupDeadline): void`
- `public function setStatus(Renesans\Runtime\WorkerStatus $status): void`
- `public function setStopDeadline(float $stopDeadline): void`

## `Renesans\Runtime\WorkerStatus`

**final enum** · namespace `Renesans\Runtime`

- Реализует: `BackedEnum`, `UnitEnum`

**Properties**

- `public readonly string $name`
- `public readonly string $value`

**Methods**

- `public static function cases(): array`
- `public static function from(string|int $value): static`
- `public static function tryFrom(string|int $value): ?static`

