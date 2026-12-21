# Пакет `renesans/scheduler`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\Scheduler`, `Renesans\Scheduler\Command`, `Renesans\Scheduler\Exception`. Публичных типов: 19.

## `Renesans\Scheduler\Command\CommandUtils`

**final class** · namespace `Renesans\Scheduler\Command`

**Methods**

- `public static function nullableFloatOption(Renesans\Console\Input $input, string $name): ?float`
- `public static function nullableIntOption(Renesans\Console\Input $input, string $name): ?int`
- `public static function runInCoroutine(Renesans\Application\Application $app, callable $callback): mixed`
- `public static function scheduler(Renesans\Application\Application $app): Renesans\Scheduler\Scheduler`

## `Renesans\Scheduler\Command\ScheduleListCommand`

**final class** · namespace `Renesans\Scheduler\Command`

- Наследует: `Renesans\Console\AbstractCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function __construct(Renesans\Application\Application $app)`
- `public function description(): string`
- `public function execute(Renesans\Console\Input $input, Renesans\Console\Output $output): int`
- `public function name(): string`

## `Renesans\Scheduler\Command\ScheduleRunCommand`

**final class** · namespace `Renesans\Scheduler\Command`

- Наследует: `Renesans\Console\AbstractCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function __construct(Renesans\Application\Application $app)`
- `public function description(): string`
- `public function execute(Renesans\Console\Input $input, Renesans\Console\Output $output): int`
- `public function name(): string`

## `Renesans\Scheduler\Command\ScheduleWorkCommand`

**final class** · namespace `Renesans\Scheduler\Command`

- Наследует: `Renesans\Console\AbstractCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function __construct(Renesans\Application\Application $app)`
- `public function configure(Renesans\Console\InputDefinition $definition): void`
- `public function description(): string`
- `public function execute(Renesans\Console\Input $input, Renesans\Console\Output $output): int`
- `public function name(): string`

## `Renesans\Scheduler\CronExpression`

**final class** · namespace `Renesans\Scheduler`

- Реализует: `Stringable`

**Methods**

- `public function __construct(string $expression, ?string $timezone = null)`
- `public function __toString(): string`
- `public function expression(): string`
- `public static function flushCaches(): void`
- `public function matches(DateTimeInterface|int $timestamp, ?string $timezone = null): bool`
- `public function nextRunAfter(DateTimeInterface|int $timestamp, ?string $timezone = null): DateTimeImmutable`
- `public function nextRunTimestampAfter(DateTimeInterface|int $timestamp, ?string $timezone = null): int`
- `public static function parse(string $expression, ?string $timezone = null): Renesans\Scheduler\CronExpression`
- `public function timezone(): string`

## `Renesans\Scheduler\Exception\InvalidCronExpressionException`

**final class** · namespace `Renesans\Scheduler\Exception`

- Наследует: `Renesans\Scheduler\Exception\SchedulerException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Scheduler\Exception\InvalidSchedulerException`

**final class** · namespace `Renesans\Scheduler\Exception`

- Наследует: `Renesans\Scheduler\Exception\SchedulerException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Scheduler\Exception\SchedulerException`

**class** · namespace `Renesans\Scheduler\Exception`

- Наследует: `RuntimeException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Scheduler\Exception\SchedulerStoreException`

**final class** · namespace `Renesans\Scheduler\Exception`

- Наследует: `Renesans\Scheduler\Exception\SchedulerException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Scheduler\InMemorySchedulerStore`

**final class** · namespace `Renesans\Scheduler`

- Реализует: `Renesans\Scheduler\SchedulerStoreInterface`

**Methods**

- `public function __construct(?callable $clock = null)`
- `public function acquireLock(string $taskName, string $owner, int $ttlSeconds): bool`
- `public function claimRun(string $taskName, int $timestamp): bool`
- `public function clearRun(string $taskName): void`
- `public function isLocked(string $taskName): bool`
- `public function lastRun(string $taskName): ?int`
- `public function lockExpiresAt(string $taskName): ?int`
- `public function releaseLock(string $taskName, string $owner): bool`

## `Renesans\Scheduler\JobInterface`

**interface** · namespace `Renesans\Scheduler`

**Methods**

- `public function handle()`

## `Renesans\Scheduler\RedisSchedulerStore`

**final class** · namespace `Renesans\Scheduler`

- Реализует: `Renesans\Scheduler\SchedulerStoreInterface`

**Methods**

- `public function __construct(Renesans\Redis\RedisClient $client, string $keyPrefix = 'renesans:scheduler:')`
- `public function acquireLock(string $taskName, string $owner, int $ttlSeconds): bool`
- `public function claimRun(string $taskName, int $timestamp): bool`
- `public function clearRun(string $taskName): void`
- `public function isLocked(string $taskName): bool`
- `public function keyPrefix(): string`
- `public function lastRun(string $taskName): ?int`
- `public function releaseLock(string $taskName, string $owner): bool`

## `Renesans\Scheduler\ScheduledTask`

**final class** · namespace `Renesans\Scheduler`

**Properties**

- `public readonly Closure|Renesans\Scheduler\JobInterface $handler`
- `public readonly Renesans\Scheduler\CronExpression $expression`
- `public readonly bool $withoutOverlapping`
- `public readonly int $lockTtlSeconds`
- `public readonly string $name`
- `public readonly string $timezone`

**Methods**

- `public function __construct(string $name, Renesans\Scheduler\CronExpression|string $expression, Renesans\Scheduler\JobInterface|callable $handler, ?string $timezone = null, bool $withoutOverlapping = false, int $lockTtlSeconds = 300)`

## `Renesans\Scheduler\Scheduler`

**final class** · namespace `Renesans\Scheduler`

**Methods**

- `public function __construct(?Renesans\Scheduler\SchedulerStoreInterface $store = null, ?Renesans\EventLoop\EventLoop $loop = null, ?Psr\Log\LoggerInterface $logger = null, ?callable $clock = null, string $timezone = 'UTC')`
- `public function add(string $name, Renesans\Scheduler\CronExpression|string $expression, Renesans\Scheduler\JobInterface|callable $callback, ?string $timezone = null, bool $withoutOverlapping = false, int $lockTtlSeconds = 300): Renesans\Scheduler\ScheduledTask`
- `public function daemon(?Renesans\Scheduler\SchedulerOptions $options = null): void`
- `public function daily(string $name, Renesans\Scheduler\JobInterface|callable $callback, int $hour = 0, int $minute = 0, ?string $timezone = null, bool $withoutOverlapping = false, int $lockTtlSeconds = 300): Renesans\Scheduler\ScheduledTask`
- `public function everyFiveMinutes(string $name, Renesans\Scheduler\JobInterface|callable $callback, ?string $timezone = null, bool $withoutOverlapping = false, int $lockTtlSeconds = 300): Renesans\Scheduler\ScheduledTask`
- `public function everyMinute(string $name, Renesans\Scheduler\JobInterface|callable $callback, ?string $timezone = null, bool $withoutOverlapping = false, int $lockTtlSeconds = 300): Renesans\Scheduler\ScheduledTask`
- `public function getTask(string $name): ?Renesans\Scheduler\ScheduledTask`
- `public function hasTask(string $name): bool`
- `public function hourly(string $name, Renesans\Scheduler\JobInterface|callable $callback, ?string $timezone = null, bool $withoutOverlapping = false, int $lockTtlSeconds = 300): Renesans\Scheduler\ScheduledTask`
- `public function isRunning(): bool`
- `public function nextRunAt(?int $now = null): ?int` — Earliest next run timestamp across all tasks, or null when there are no tasks with an upcoming run.
- `public function nextRunForTask(Renesans\Scheduler\ScheduledTask $task, ?int $now = null): int` — Next run timestamp for a single task strictly after $now (or the scheduler clock).
- `public function removeTask(string $name): void`
- `public function runDue(?int $now = null): array`
- `public function runLoop(?Renesans\Scheduler\SchedulerOptions $options = null): void`
- `public function schedule(string $name, Renesans\Scheduler\CronExpression|string $expression, Renesans\Scheduler\JobInterface|callable $callback, ?string $timezone = null, bool $withoutOverlapping = false, int $lockTtlSeconds = 300): Renesans\Scheduler\ScheduledTask`
- `public function stop(): void`
- `public function store(): Renesans\Scheduler\SchedulerStoreInterface`
- `public function tasks(): array`
- `public function work(?Renesans\Scheduler\SchedulerOptions $options = null): void` — Daemon mode that sleeps until the next due minute instead of polling at a fixed interval. Handles SIGINT/SIGTERM and finishes the current tick before stopping gracefully.

## `Renesans\Scheduler\SchedulerOptions`

**final class** · namespace `Renesans\Scheduler`

**Properties**

- `public readonly ?float $maxRuntimeSeconds`
- `public readonly ?int $maxIterations`
- `public readonly bool $runImmediately`
- `public readonly float $tickIntervalSeconds`

**Methods**

- `public function __construct(float $tickIntervalSeconds = 1.0, ?int $maxIterations = null, ?float $maxRuntimeSeconds = null, bool $runImmediately = true)`

## `Renesans\Scheduler\SchedulerServiceProvider`

**final class** · namespace `Renesans\Scheduler`

- Реализует: `Renesans\Application\ServiceProviderInterface`

**Methods**

- `public function boot(Renesans\Application\Application $app): void`
- `public function register(Renesans\Application\Application $app): void`

## `Renesans\Scheduler\SchedulerStoreInterface`

**interface** · namespace `Renesans\Scheduler`

**Methods**

- `public function acquireLock(string $taskName, string $owner, int $ttlSeconds): bool`
- `public function claimRun(string $taskName, int $timestamp): bool`
- `public function clearRun(string $taskName): void`
- `public function isLocked(string $taskName): bool`
- `public function lastRun(string $taskName): ?int`
- `public function releaseLock(string $taskName, string $owner): bool`

## `Renesans\Scheduler\TaskResult`

**final readonly class** · namespace `Renesans\Scheduler`

**Properties**

- `public readonly ?Throwable $error`
- `public readonly Renesans\Scheduler\TaskStatus $status`
- `public readonly float $durationSeconds`
- `public readonly int $startedAt`
- `public readonly string $taskName`

**Methods**

- `public function __construct(string $taskName, Renesans\Scheduler\TaskStatus $status, int $startedAt, float $durationSeconds, ?Throwable $error = null)`
- `public function isFailed(): bool`
- `public function isLocked(): bool`
- `public function isSkipped(): bool`
- `public function isSuccess(): bool`

## `Renesans\Scheduler\TaskStatus`

**final enum** · namespace `Renesans\Scheduler`

- Реализует: `BackedEnum`, `UnitEnum`

**Properties**

- `public readonly string $name`
- `public readonly string $value`

**Methods**

- `public static function cases(): array`
- `public static function from(string|int $value): static`
- `public static function tryFrom(string|int $value): ?static`

