# Пакет `renesans/coroutine`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\Coroutine`, `Renesans\Coroutine\Exception`. Публичных типов: 16.

## `Renesans\Coroutine\CancellationSource`

**final class** · namespace `Renesans\Coroutine`

**Methods**

- `public function __construct()`
- `public function cancel(?Throwable $reason = null): void`
- `public function getToken(): Renesans\Coroutine\CancellationToken`
- `public function isCancelled(): bool`

## `Renesans\Coroutine\CancellationToken`

**final class** · namespace `Renesans\Coroutine`

**Methods**

- `public function getReason(): ?Throwable`
- `public function isCancelled(): bool`
- `public function onCancel(callable $callback): void` — Registers a synchronous callback invoked when cancelled. Callbacks are invoked in registration order; if a callback throws, the remaining callbacks are still invoked and the first exception is rethrown afterwards. If the token is already cancelled the callback is invoked immediately.
- `public function throwIfCancelled(): void`

## `Renesans\Coroutine\Channel`

**final class** · namespace `Renesans\Coroutine`

**Methods**

- `public function __construct(int $capacity = 0)`
- `public function capacity(): int`
- `public function close(): void`
- `public function isClosed(): bool`
- `public function length(): int`
- `public function receive(?Renesans\Coroutine\CancellationToken $token = null): mixed`
- `public function send(mixed $value, ?Renesans\Coroutine\CancellationToken $token = null): void`
- `public function tryReceive(mixed &$value): bool`
- `public function trySend(mixed $value): bool`

## `Renesans\Coroutine\Coroutine`

**final class** · namespace `Renesans\Coroutine`

**Methods**

- `public function cancel(?Throwable $reason = null): void`
- `public static function create(callable $callback, mixed ...$args): Renesans\Coroutine\Coroutine`
- `public static function getCurrent(): ?Renesans\Coroutine\Coroutine`
- `public static function getCurrentId(): ?int`
- `public function getFuture(): Renesans\Coroutine\Future`
- `public function getId(): int`
- `public function getLoop(): Renesans\EventLoop\EventLoop`
- `public function isRunning(): bool`
- `public function isStarted(): bool`
- `public function isSuspended(): bool`
- `public function isTerminated(): bool`

## `Renesans\Coroutine\Deferred`

**final class** · namespace `Renesans\Coroutine`

**Methods**

- `public function __construct(?Renesans\EventLoop\EventLoop $loop = null)`
- `public function getFuture(): Renesans\Coroutine\Future`
- `public function isSettled(): bool`
- `public function reject(Throwable $error): void`
- `public function resolve(mixed $value = null): void`

## `Renesans\Coroutine\Exception\AggregateException`

**final class** · namespace `Renesans\Coroutine\Exception`

- Наследует: `Renesans\Coroutine\Exception\CoroutineException`
- Реализует: `Stringable`, `Throwable`

**Methods**

- `public function __construct(array $exceptions = [], ?string $message = null, ?Throwable $previous = null)`
- `public function getExceptions(): array`

## `Renesans\Coroutine\Exception\ChannelClosedException`

**final class** · namespace `Renesans\Coroutine\Exception`

- Наследует: `Renesans\Coroutine\Exception\CoroutineException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Coroutine\Exception\CoroutineException`

**class** · namespace `Renesans\Coroutine\Exception`

- Наследует: `RuntimeException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Coroutine\Exception\OperationCancelledException`

**final class** · namespace `Renesans\Coroutine\Exception`

- Наследует: `Renesans\Coroutine\Exception\CoroutineException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Coroutine\Exception\StreamClosedException`

**final class** · namespace `Renesans\Coroutine\Exception`

- Наследует: `Renesans\Coroutine\Exception\CoroutineException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Coroutine\Exception\TimeoutException`

**final class** · namespace `Renesans\Coroutine\Exception`

- Наследует: `Renesans\Coroutine\Exception\CoroutineException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\Coroutine\Future`

**final class** · namespace `Renesans\Coroutine`

**Methods**

- `public function __destruct()`
- `public static function all(iterable $futures): Renesans\Coroutine\Future`
- `public static function any(iterable $futures): Renesans\Coroutine\Future`
- `public function await(?Renesans\Coroutine\CancellationToken $token = null): mixed`
- `public function catch(callable $onRejected): Renesans\Coroutine\Future`
- `public function finally(callable $onFinally): Renesans\Coroutine\Future`
- `public function isFulfilled(): bool`
- `public function isPending(): bool`
- `public function isRejected(): bool`
- `public function isSettled(): bool`
- `public function map(callable $mapper): Renesans\Coroutine\Future`
- `public static function race(iterable $futures): Renesans\Coroutine\Future`
- `public function then(callable $onFulfilled, ?callable $onRejected = null): Renesans\Coroutine\Future`

## `Renesans\Coroutine\Mutex`

**final class** · namespace `Renesans\Coroutine`

**Methods**

- `public function __construct()`
- `public function isLocked(): bool`
- `public function lock(?Renesans\Coroutine\CancellationToken $token = null): void`
- `public function synchronized(callable $callback, ?Renesans\Coroutine\CancellationToken $token = null): mixed`
- `public function tryLock(): bool`
- `public function unlock(): void`

## `Renesans\Coroutine\Semaphore`

**final class** · namespace `Renesans\Coroutine`

**Methods**

- `public function __construct(int $permits)`
- `public function acquire(int $permits = 1, ?Renesans\Coroutine\CancellationToken $token = null): void`
- `public function getAvailable(): int`
- `public function getMaxPermits(): int`
- `public function release(int $permits = 1): void`
- `public function tryAcquire(int $permits = 1): bool`

## `Renesans\Coroutine\TaskGroup`

**final class** · namespace `Renesans\Coroutine`

**Methods**

- `public function __construct(?Renesans\EventLoop\EventLoop $loop = null)`
- `public function await(?Renesans\Coroutine\CancellationToken $token = null): array`
- `public function cancel(?Throwable $reason = null): void`
- `public function close(): void`
- `public function count(): int`
- `public function getPendingCount(): int`
- `public function spawn(callable $callback, mixed ...$args): Renesans\Coroutine\Future`

## `Renesans\Coroutine\WaitGroup`

**final class** · namespace `Renesans\Coroutine`

**Methods**

- `public function __construct()`
- `public function add(int $delta = 1): void`
- `public function done(): void`
- `public function getCount(): int`
- `public function wait(?Renesans\Coroutine\CancellationToken $token = null): void`

