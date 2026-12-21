# Пакет `renesans/queue`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\Queue`, `Renesans\Queue\Command`, `Renesans\Queue\Exception`. Публичных типов: 41.

## `Renesans\Queue\ClockInterface`

**interface** · namespace `Renesans\Queue`

**Methods**

- `public function now(): int`

## `Renesans\Queue\Command\CommandUtils`

**final class** · namespace `Renesans\Queue\Command`

**Methods**

- `public static function connectionOption(Renesans\Console\Input $input): ?string`
- `public static function manager(Renesans\Application\Application $app): Renesans\Queue\QueueManager`
- `public static function nullableFloatOption(Renesans\Console\Input $input, string $name): ?float`
- `public static function nullableIntOption(Renesans\Console\Input $input, string $name): ?int`
- `public static function queueOption(Renesans\Console\Input $input, Renesans\Queue\QueueManager $manager, ?string $connection): string`
- `public static function runInCoroutine(Renesans\Application\Application $app, callable $callback): mixed`

## `Renesans\Queue\Command\QueueFailedCommand`

**final class** · namespace `Renesans\Queue\Command`

- Наследует: `Renesans\Console\AbstractCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function __construct(Renesans\Application\Application $app)`
- `public function configure(Renesans\Console\InputDefinition $definition): void`
- `public function description(): string`
- `public function execute(Renesans\Console\Input $input, Renesans\Console\Output $output): int`
- `public function name(): string`

## `Renesans\Queue\Command\QueueFlushCommand`

**final class** · namespace `Renesans\Queue\Command`

- Наследует: `Renesans\Console\AbstractCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function __construct(Renesans\Application\Application $app)`
- `public function configure(Renesans\Console\InputDefinition $definition): void`
- `public function description(): string`
- `public function execute(Renesans\Console\Input $input, Renesans\Console\Output $output): int`
- `public function name(): string`

## `Renesans\Queue\Command\QueueRetryCommand`

**final class** · namespace `Renesans\Queue\Command`

- Наследует: `Renesans\Console\AbstractCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function __construct(Renesans\Application\Application $app)`
- `public function configure(Renesans\Console\InputDefinition $definition): void`
- `public function description(): string`
- `public function execute(Renesans\Console\Input $input, Renesans\Console\Output $output): int`
- `public function name(): string`

## `Renesans\Queue\Command\QueueWorkCommand`

**final class** · namespace `Renesans\Queue\Command`

- Наследует: `Renesans\Console\AbstractCommand`
- Реализует: `Renesans\Console\CommandInterface`, `Renesans\Console\InteractiveCommandInterface`

**Methods**

- `public function __construct(Renesans\Application\Application $app)`
- `public function configure(Renesans\Console\InputDefinition $definition): void`
- `public function description(): string`
- `public function execute(Renesans\Console\Input $input, Renesans\Console\Output $output): int`
- `public function name(): string`

## `Renesans\Queue\DatabaseQueueDriver`

**final class** · namespace `Renesans\Queue`

- Реализует: `Renesans\Queue\FailedJobRetryInterface`, `Renesans\Queue\QueueDriverInterface`

**Methods**

- `public function __construct(Renesans\Database\ConnectionInterface $connection, ?Renesans\Queue\QueueOptions $options = null, string $tablePrefix = '', ?string $jobsTable = null, ?string $failedTable = null, ?Renesans\Queue\JobSerializerInterface $serializer = null)`
- `public function ack(Renesans\Queue\QueueMessage $message): void`
- `public function clear(string $queue): void`
- `public function connection(): Renesans\Database\ConnectionInterface`
- `public function delete(Renesans\Queue\QueueMessage $message): void`
- `public function fail(Renesans\Queue\QueueMessage $message, int $now, ?string $errorClass = null, ?string $errorMessage = null): void`
- `public function failedJobs(string $queue, ?int $limit = null): array`
- `public function purgeFailed(string $queue): int`
- `public function push(Renesans\Queue\QueueMessage $message): string`
- `public function release(Renesans\Queue\QueueMessage $message, int $delaySeconds, int $now): void`
- `public function reserve(string $queue, int $now, int $visibilityTimeout): ?Renesans\Queue\ReservedJob`
- `public function retryFailed(string $queue, ?string $id = null): int`
- `public function schema(): Renesans\Queue\QueueSchema`
- `public function size(string $queue): int`

## `Renesans\Queue\DefaultJobSerializer`

**final class** · namespace `Renesans\Queue`

- Реализует: `Renesans\Queue\JobSerializerInterface`

**Methods**

- `public function decode(string $encoded): Renesans\Queue\QueueMessage`
- `public function decodePayload(string $payload): array`
- `public function encode(Renesans\Queue\QueueMessage $message): string`
- `public function encodePayload(array $payload): string`

## `Renesans\Queue\Exception\InvalidJobException`

**final class** · namespace `Renesans\Queue\Exception`

- Наследует: `Renesans\Queue\Exception\QueueException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Queue\Exception\InvalidQueueMessageException`

**final class** · namespace `Renesans\Queue\Exception`

- Наследует: `Renesans\Queue\Exception\QueueException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Queue\Exception\JobHandlerNotFoundException`

**final class** · namespace `Renesans\Queue\Exception`

- Наследует: `Renesans\Queue\Exception\QueueException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Queue\Exception\MaxAttemptsExceededException`

**final class** · namespace `Renesans\Queue\Exception`

- Наследует: `Renesans\Queue\Exception\QueueException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Queue\Exception\QueueDriverException`

**final class** · namespace `Renesans\Queue\Exception`

- Наследует: `Renesans\Queue\Exception\QueueException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Queue\Exception\QueueException`

**class** · namespace `Renesans\Queue\Exception`

- Наследует: `RuntimeException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Queue\FailedJob`

**final readonly class** · namespace `Renesans\Queue`

**Properties**

- `public readonly ?string $exceptionClass`
- `public readonly ?string $exceptionMessage`
- `public readonly array $payload`
- `public readonly int $attempts`
- `public readonly int $createdAt`
- `public readonly int $failedAt`
- `public readonly int $maxAttempts`
- `public readonly string $id`
- `public readonly string $jobClass`
- `public readonly string $queue`

**Methods**

- `public function __construct(string $id, string $queue, string $jobClass, array $payload, int $attempts, int $maxAttempts, int $failedAt, ?string $exceptionClass = null, ?string $exceptionMessage = null, int $createdAt = 0)`
- `public static function fromArray(array $data): Renesans\Queue\FailedJob`
- `public static function fromMessage(Renesans\Queue\QueueMessage $message, int $failedAt, ?string $exceptionClass = null, ?string $exceptionMessage = null): Renesans\Queue\FailedJob`
- `public function toArray(): array`

## `Renesans\Queue\FailedJobRetryInterface`

**interface** · namespace `Renesans\Queue`

Optional driver capability for retrying failed (dead-letter) jobs.

**Methods**

- `public function retryFailed(string $queue, ?string $id = null): int` — Move a failed job (or all failed jobs of the queue) back to its queue.

## `Renesans\Queue\HandlerRegistry`

**class** · namespace `Renesans\Queue`

- Реализует: `Renesans\Queue\HandlerResolverInterface`, `Renesans\Queue\JobHandlerResolverInterface`

**Methods**

- `public function __construct(bool $allowClassInstantiation = false)`
- `public function has(string $jobClass): bool`
- `public function label(string $jobClass): ?string`
- `public function labels(): array`
- `public function nameFor(Renesans\Queue\JobHandlerInterface|callable $handler): ?string`
- `public function names(): array`
- `public function register(string $jobClass, Renesans\Queue\JobHandlerInterface|callable $handler, ?string $label = null): Renesans\Queue\HandlerRegistry`
- `public function resolve(string $jobClass): Renesans\Queue\JobHandlerInterface|callable`

## `Renesans\Queue\HandlerResolverInterface`

**interface** · namespace `Renesans\Queue`

- Расширяет интерфейсы: `Renesans\Queue\JobHandlerResolverInterface`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Queue\InMemoryQueueDriver`

**final class** · namespace `Renesans\Queue`

- Реализует: `Renesans\Queue\FailedJobRetryInterface`, `Renesans\Queue\QueueDriverInterface`

**Methods**

- `public function __construct(?Renesans\Queue\QueueOptions $options = null, ?Renesans\Queue\ClockInterface $clock = null)`
- `public function ack(Renesans\Queue\QueueMessage $message): void`
- `public function clear(string $queue): void`
- `public function clock(): Renesans\Queue\ClockInterface`
- `public function delete(Renesans\Queue\QueueMessage $message): void`
- `public function fail(Renesans\Queue\QueueMessage $message, int $now, ?string $errorClass = null, ?string $errorMessage = null): void`
- `public function failedJobs(string $queue, ?int $limit = null): array`
- `public function now(): int`
- `public function purgeFailed(string $queue): int`
- `public function push(Renesans\Queue\QueueMessage $message): string`
- `public function release(Renesans\Queue\QueueMessage $message, int $delaySeconds, int $now): void`
- `public function reserve(string $queue, int $now, int $visibilityTimeout): ?Renesans\Queue\ReservedJob`
- `public function retryFailed(string $queue, ?string $id = null): int`
- `public function size(string $queue): int`

## `Renesans\Queue\JobHandlerInterface`

**interface** · namespace `Renesans\Queue`

**Methods**

- `public function handle(array $payload, Renesans\Queue\QueueMessage $message): mixed`

## `Renesans\Queue\JobHandlerRegistry`

**final class** · namespace `Renesans\Queue`

- Наследует: `Renesans\Queue\HandlerRegistry`
- Реализует: `Renesans\Queue\HandlerResolverInterface`, `Renesans\Queue\JobHandlerResolverInterface`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Queue\JobHandlerResolverInterface`

**interface** · namespace `Renesans\Queue`

**Methods**

- `public function resolve(string $jobClass): Renesans\Queue\JobHandlerInterface|callable`

## `Renesans\Queue\JobInterface`

**interface** · namespace `Renesans\Queue`

**Methods**

- `public function handle(): mixed`
- `public function payload(): array`

## `Renesans\Queue\JobRegistry`

**final class** · namespace `Renesans\Queue`

- Наследует: `Renesans\Queue\HandlerRegistry`
- Реализует: `Renesans\Queue\HandlerResolverInterface`, `Renesans\Queue\JobHandlerResolverInterface`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Queue\JobResult`

**final readonly class** · namespace `Renesans\Queue`

**Properties**

- `public readonly ?string $errorClass`
- `public readonly ?string $errorMessage`
- `public readonly Renesans\Queue\JobStatus $status`
- `public readonly float $duration`
- `public readonly int $attempts`
- `public readonly string $id`
- `public readonly string $jobClass`
- `public readonly string $queue`

**Methods**

- `public function __construct(string $id, string $queue, string $jobClass, Renesans\Queue\JobStatus $status, int $attempts, float $duration, ?string $errorClass = null, ?string $errorMessage = null)`
- `public function isFailed(): bool`
- `public function isSuccess(): bool`
- `public function toArray(): array`

## `Renesans\Queue\JobSerializerInterface`

**interface** · namespace `Renesans\Queue`

**Methods**

- `public function decode(string $encoded): Renesans\Queue\QueueMessage`
- `public function decodePayload(string $payload): array`
- `public function encode(Renesans\Queue\QueueMessage $message): string`
- `public function encodePayload(array $payload): string`

## `Renesans\Queue\JobStatus`

**final enum** · namespace `Renesans\Queue`

- Реализует: `BackedEnum`, `UnitEnum`

**Properties**

- `public readonly string $name`
- `public readonly string $value`

**Methods**

- `public static function cases(): array`
- `public static function from(string|int $value): static`
- `public static function tryFrom(string|int $value): ?static`

## `Renesans\Queue\Queue`

**final class** · namespace `Renesans\Queue`

**Methods**

- `public function __construct(Renesans\Queue\QueueDriverInterface $driver, Renesans\Queue\JobHandlerResolverInterface $resolver, ?Renesans\Queue\QueueOptions $options = null, ?Renesans\Queue\JobSerializerInterface $serializer = null, ?Renesans\Queue\ClockInterface $clock = null, ?Psr\Log\LoggerInterface $logger = null)`
- `public function clear(string $queue = 'default'): void`
- `public function clock(): Renesans\Queue\ClockInterface`
- `public function dispatch(Renesans\Queue\JobInterface $job, ?string $queue = null): string`
- `public function driver(): Renesans\Queue\QueueDriverInterface`
- `public function failedJobs(string $queue = 'default', ?int $limit = null): array`
- `public function options(): Renesans\Queue\QueueOptions`
- `public function purgeFailed(string $queue = 'default'): int`
- `public function push(Renesans\Queue\JobInterface|callable|string $job, array $payload = [], string $queue = 'default', int $delaySeconds = 0, ?int $maxAttempts = null): string`
- `public function resolver(): Renesans\Queue\JobHandlerResolverInterface`
- `public function retryFailed(string $queue = 'default', ?string $id = null): int`
- `public function serializer(): Renesans\Queue\JobSerializerInterface`
- `public function size(string $queue = 'default'): int`
- `public function work(string $queue = 'default', int $maxJobs = 0, ?Renesans\Queue\WorkerOptions $workerOptions = null): int`
- `public function worker(?Renesans\Queue\WorkerOptions $workerOptions = null, ?Psr\Log\LoggerInterface $logger = null, ?callable $onJobProcessed = null, ?callable $onJobFailed = null): Renesans\Queue\Worker`

## `Renesans\Queue\QueueDriverInterface`

**interface** · namespace `Renesans\Queue`

**Methods**

- `public function ack(Renesans\Queue\QueueMessage $message): void`
- `public function clear(string $queue): void`
- `public function delete(Renesans\Queue\QueueMessage $message): void`
- `public function fail(Renesans\Queue\QueueMessage $message, int $now, ?string $errorClass = null, ?string $errorMessage = null): void`
- `public function failedJobs(string $queue, ?int $limit = null): array`
- `public function purgeFailed(string $queue): int`
- `public function push(Renesans\Queue\QueueMessage $message): string`
- `public function release(Renesans\Queue\QueueMessage $message, int $delaySeconds, int $now): void`
- `public function reserve(string $queue, int $now, int $visibilityTimeout): ?Renesans\Queue\ReservedJob`
- `public function size(string $queue): int`

## `Renesans\Queue\QueueManager`

**final class** · namespace `Renesans\Queue`

**Methods**

- `public function __construct(array $drivers = [], ?Renesans\Queue\QueueOptions $options = null, ?Renesans\Queue\JobHandlerResolverInterface $resolver = null, ?Renesans\Queue\JobSerializerInterface $serializer = null, ?Renesans\Queue\ClockInterface $clock = null, ?Psr\Log\LoggerInterface $logger = null, ?string $defaultDriver = null)`
- `public function clear(string $queue = 'default', ?string $connection = null): void`
- `public function connection(?string $name = null): Renesans\Queue\QueueDriverInterface`
- `public function dispatch(Renesans\Queue\JobInterface $job, ?string $queue = null, ?string $connection = null): string`
- `public function failedJobs(string $queue = 'default', ?int $limit = null, ?string $connection = null): array`
- `public static function fromConfig(array $config, ?Renesans\Queue\JobHandlerResolverInterface $resolver = null, ?Renesans\Queue\JobSerializerInterface $serializer = null, ?Renesans\Queue\ClockInterface $clock = null, ?Psr\Log\LoggerInterface $logger = null): Renesans\Queue\QueueManager`
- `public function purgeFailed(string $queue = 'default', ?string $connection = null): int`
- `public function push(Renesans\Queue\JobInterface|callable|string $job, array $payload = [], string $queue = 'default', int $delaySeconds = 0, ?int $maxAttempts = null, ?string $connection = null): string`
- `public function queue(?string $name = null): Renesans\Queue\Queue`
- `public function register(string $name, Renesans\Queue\QueueDriverInterface|Closure $driver): void`
- `public function retryFailed(string $queue = 'default', ?string $id = null, ?string $connection = null): int`
- `public function size(string $queue = 'default', ?string $connection = null): int`
- `public function work(string $queue = 'default', int $maxJobs = 0, ?Renesans\Queue\WorkerOptions $workerOptions = null, ?string $connection = null): int`
- `public function worker(?string $connection = null, ?Renesans\Queue\WorkerOptions $workerOptions = null, ?Psr\Log\LoggerInterface $logger = null, ?callable $onJobProcessed = null, ?callable $onJobFailed = null): Renesans\Queue\Worker`

## `Renesans\Queue\QueueMessage`

**final readonly class** · namespace `Renesans\Queue`

**Properties**

- `public readonly ?float $timeout`
- `public readonly ?string $reservationToken`
- `public readonly ?string $uniqueId`
- `public readonly array $payload`
- `public readonly int $attempts`
- `public readonly int $availableAt`
- `public readonly int $createdAt`
- `public readonly int $maxAttempts`
- `public readonly string $id`
- `public readonly string $jobClass`
- `public readonly string $queue`

**Methods**

- `public function __construct(string $id, string $queue, string $jobClass, array $payload = [], int $attempts = 0, int $maxAttempts = 3, int $availableAt = 0, int $createdAt = 0, ?float $timeout = null, ?string $uniqueId = null, ?string $reservationToken = null)`
- `public static function fromArray(array $data): Renesans\Queue\QueueMessage`
- `public static function generateId(): string`
- `public function toArray(): array`
- `public function withAttempts(int $attempts): Renesans\Queue\QueueMessage`
- `public function withAvailableAt(int $availableAt): Renesans\Queue\QueueMessage`
- `public function withQueue(string $queue): Renesans\Queue\QueueMessage`
- `public function withReservationToken(?string $reservationToken): Renesans\Queue\QueueMessage`

## `Renesans\Queue\QueueOptions`

**final readonly class** · namespace `Renesans\Queue`

**Properties**

- `public readonly float $retryBackoffMultiplier`
- `public readonly int $maxAttempts`
- `public readonly int $maxRetryBackoff`
- `public readonly int $reserveTimeout`
- `public readonly int $retryBackoff`
- `public readonly int $visibilityTimeout`
- `public readonly string $deadLetterQueueSuffix`
- `public readonly string $defaultQueue`

**Methods**

- `public function __construct(string $defaultQueue = 'default', int $maxAttempts = 3, int $retryBackoff = 1, float $retryBackoffMultiplier = 2.0, int $maxRetryBackoff = 3600, int $visibilityTimeout = 60, string $deadLetterQueueSuffix = 'failed', int $reserveTimeout = 30)`
- `public function deadLetterQueue(string $queue): string`
- `public static function fromArray(array $config): Renesans\Queue\QueueOptions`
- `public function originalQueue(string $queue): string`
- `public function retryBackoffFor(int $attempts): int`

## `Renesans\Queue\QueueSchema`

**final class** · namespace `Renesans\Queue`

**Cases / Constants**

- `public const string DEFAULT_FAILED_TABLE = 'queue_failed_jobs'`
- `public const string DEFAULT_JOBS_TABLE = 'queue_jobs'`

**Methods**

- `public function __construct(string $tablePrefix = '', ?string $jobsTable = null, ?string $failedTable = null)`
- `public function create(Renesans\Database\ConnectionInterface $connection): void`
- `public function drop(Renesans\Database\ConnectionInterface $connection): void`
- `public function dropSql(string $driver): array`
- `public function failedTable(): string`
- `public function jobsTable(): string`
- `public static function normalizeDriver(string $driver): string`
- `public static function quoteIdentifier(string $identifier, string $driver): string`
- `public function statements(string $driver): array`
- `public function tablePrefix(): string`
- `public function tables(): array`
- `public function toSql(string $driver): array`
- `public static function validatePrefix(string $prefix): void`

## `Renesans\Queue\QueueServiceProvider`

**final class** · namespace `Renesans\Queue`

- Реализует: `Renesans\Application\ServiceProviderInterface`

**Methods**

- `public function boot(Renesans\Application\Application $app): void`
- `public function register(Renesans\Application\Application $app): void`

## `Renesans\Queue\QueueWorker`

**final class** · namespace `Renesans\Queue`

- Наследует: `Renesans\Queue\Worker`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Queue\RedisQueueDriver`

**final class** · namespace `Renesans\Queue`

- Реализует: `Renesans\Queue\FailedJobRetryInterface`, `Renesans\Queue\QueueDriverInterface`

**Methods**

- `public function __construct(Renesans\Redis\RedisClient $client, ?Renesans\Queue\QueueOptions $options = null, string $prefix = 'renesans:queue:', ?int $payloadTtlSeconds = null, ?Renesans\Queue\JobSerializerInterface $serializer = null)`
- `public function ack(Renesans\Queue\QueueMessage $message): void`
- `public function clear(string $queue): void`
- `public function delayedKey(string $queue): string`
- `public function delete(Renesans\Queue\QueueMessage $message): void`
- `public function fail(Renesans\Queue\QueueMessage $message, int $now, ?string $errorClass = null, ?string $errorMessage = null): void`
- `public function failedJobs(string $queue, ?int $limit = null): array`
- `public function failedKey(string $queue): string`
- `public function jobKey(string $id): string`
- `public function prefix(): string`
- `public function purgeFailed(string $queue): int`
- `public function push(Renesans\Queue\QueueMessage $message): string`
- `public function readyKey(string $queue): string`
- `public function release(Renesans\Queue\QueueMessage $message, int $delaySeconds, int $now): void`
- `public function reserve(string $queue, int $now, int $visibilityTimeout): ?Renesans\Queue\ReservedJob`
- `public function reservedKey(string $queue): string`
- `public function retryFailed(string $queue, ?string $id = null): int`
- `public function size(string $queue): int`

## `Renesans\Queue\ReservedJob`

**final readonly class** · namespace `Renesans\Queue`

**Properties**

- `public readonly Renesans\Queue\QueueMessage $message`
- `public readonly int $attempts`
- `public readonly int $reservedUntil`
- `public readonly string $reservationToken`

**Methods**

- `public function __construct(Renesans\Queue\QueueMessage $message, string $reservationToken, int $reservedUntil, int $attempts)`

## `Renesans\Queue\ShouldQueue`

**interface** · namespace `Renesans\Queue`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Queue\SystemClock`

**final class** · namespace `Renesans\Queue`

- Реализует: `Renesans\Queue\ClockInterface`

**Methods**

- `public function now(): int`

## `Renesans\Queue\Worker`

**class** · namespace `Renesans\Queue`

**Methods**

- `public function __construct(Renesans\Queue\QueueDriverInterface $driver, Renesans\Queue\JobHandlerResolverInterface $resolver, ?Renesans\Queue\QueueOptions $options = null, ?Psr\Log\LoggerInterface $logger = null, ?Renesans\Queue\ClockInterface $clock = null, ?Renesans\Queue\WorkerOptions $workerOptions = null, ?callable $onJobProcessed = null, ?callable $onJobFailed = null)`
- `public function getOptions(): Renesans\Queue\WorkerOptions`
- `public function getProcessedCount(): int`
- `public function getStopReason(): ?string`
- `public function isStopRequested(): bool`
- `public function requestStop(): void`
- `public function run(string $queue = 'default', int $maxJobs = 0, ?float $sleepSeconds = null): int`
- `public function stop(): void`
- `public function work(Renesans\Queue\Queue $queue, ?Renesans\Queue\WorkerOptions $options = null, string $queueName = 'default'): int`

## `Renesans\Queue\WorkerOptions`

**final readonly class** · namespace `Renesans\Queue`

**Properties**

- `public readonly ?float $maxTime`
- `public readonly ?int $visibilityTimeout`
- `public readonly bool $stopWhenEmpty`
- `public readonly float $sleepSeconds`
- `public readonly int $maxJobs`
- `public readonly int $memoryLimitBytes`

**Methods**

- `public function __construct(int $maxJobs = 0, ?float $maxTime = null, int $memoryLimitBytes = 0, float $sleepSeconds = 0.1, ?int $visibilityTimeout = null, bool $stopWhenEmpty = false)`
- `public static function fromArray(array $config): Renesans\Queue\WorkerOptions`

