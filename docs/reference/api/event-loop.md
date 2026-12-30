# Пакет `renesans/event-loop`

> Сгенерировано `scripts/generate-api-reference.php`. Не редактируйте вручную.

[← API Reference](index.md)

Namespace: `Renesans\EventLoop`, `Renesans\EventLoop\Exception`. Публичных типов: 8.

## `Renesans\EventLoop\EventLoop`

**final class** · namespace `Renesans\EventLoop`

**Methods**

- `public function __construct(Io\Poll\Backend $backend = Io\Poll\Backend::Auto, ?callable $clock = null, ?callable $sleeper = null, ?Renesans\EventLoop\Internal\PollWaiter $pollWaiter = null, int $maxTimers = self::DEFAULT_MAX_TIMERS, int $maxStreamWatchers = self::DEFAULT_MAX_WATCHERS, int $maxQueuedCallbacks = self::DEFAULT_MAX_QUEUED, int $timerBatchLimit = self::TICK_BATCH_LIMIT)`
- `public function __destruct()`
- `public function defer(callable $callback, mixed ...$args): void`
- `public function delay(Time\Duration|int|float $delay, callable $callback, mixed ...$args): Renesans\EventLoop\Timer`
- `public function getBackend(): Io\Poll\Backend`
- `public function getConsecutivePollFailures(): int`
- `public function getPollBackoffCount(): int`
- `public function getPollFailureCount(): int`
- `public function isIdle(): bool`
- `public function isRunning(): bool`
- `public function onReadable(mixed $stream, callable $callback, bool $oneShot = false): Renesans\EventLoop\StreamWatcher`
- `public function onSignal(array|int $signals, callable $callback): Renesans\EventLoop\SignalWatcher`
- `public function onStream(mixed $stream, ?callable $onReadable, ?callable $onWritable, bool $oneShot = false): Renesans\EventLoop\StreamWatcher`
- `public function onWritable(mixed $stream, callable $callback, bool $oneShot = false): Renesans\EventLoop\StreamWatcher`
- `public function queue(callable $callback, mixed ...$args): void`
- `public function repeat(Time\Duration|int|float $interval, callable $callback, mixed ...$args): Renesans\EventLoop\Timer`
- `public function run(): void`
- `public function runOnce(?Time\Duration $timeout = null): bool`
- `public function setErrorHandler(?callable $handler): void`
- `public function stop(): void`

## `Renesans\EventLoop\Exception\EventLoopException`

**class** · namespace `Renesans\EventLoop\Exception`

- Наследует: `RuntimeException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\EventLoop\Exception\LimitExceededException`

**final class** · namespace `Renesans\EventLoop\Exception`

- Наследует: `Renesans\EventLoop\Exception\EventLoopException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\EventLoop\Exception\LoopAlreadyRunningException`

**final class** · namespace `Renesans\EventLoop\Exception`

- Наследует: `Renesans\EventLoop\Exception\EventLoopException`
- Реализует: `Stringable`, `Throwable`

_Публичных членов, объявленных в этом типе, нет._

## `Renesans\EventLoop\Loop`

**final class** · namespace `Renesans\EventLoop`

**Methods**

- `public static function defer(callable $callback, mixed ...$args): void`
- `public static function delay(Time\Duration|int|float $delay, callable $callback, mixed ...$args): Renesans\EventLoop\Timer`
- `public static function get(): Renesans\EventLoop\EventLoop` — Returns the loop bound to the current execution context (scoped callback or coroutine Fiber), falling back to the process-wide default loop. The default loop is a convenience for non-coroutine entry points; prefer {@see self::scoped()} or coroutine-local loops when running independent scenarios in the same process.
- `public static function isRunning(): bool`
- `public static function onReadable(mixed $stream, callable $callback, bool $oneShot = false): Renesans\EventLoop\StreamWatcher`
- `public static function onSignal(array|int $signals, callable $callback): Renesans\EventLoop\SignalWatcher`
- `public static function onStream(mixed $stream, ?callable $onReadable, ?callable $onWritable, bool $oneShot = false): Renesans\EventLoop\StreamWatcher`
- `public static function onWritable(mixed $stream, callable $callback, bool $oneShot = false): Renesans\EventLoop\StreamWatcher`
- `public static function queue(callable $callback, mixed ...$args): void`
- `public static function repeat(Time\Duration|int|float $interval, callable $callback, mixed ...$args): Renesans\EventLoop\Timer`
- `public static function reset(): void`
- `public static function run(): void`
- `public static function runOnce(?Time\Duration $timeout = null): bool`
- `public static function scoped(Renesans\EventLoop\EventLoop $loop, callable $callback, mixed ...$args): mixed` — Runs the callback with an explicit loop bound to the current context. Nested calls override the outer loop and restore it afterwards, including when the callback throws or suspends inside a Fiber/coroutine. Other Fibers keep their own loop.
- `public static function set(Renesans\EventLoop\EventLoop $loop): void`
- `public static function stop(): void`

## `Renesans\EventLoop\SignalWatcher`

**final class** · namespace `Renesans\EventLoop`

**Methods**

- `public function cancel(): void`
- `public function getSignals(): array`
- `public function isActive(): bool`

## `Renesans\EventLoop\StreamWatcher`

**final class** · namespace `Renesans\EventLoop`

**Methods**

- `public function cancel(): void`
- `public function getStream(): mixed`
- `public function isActive(): bool`
- `public function isOneShot(): bool`
- `public function isReadable(): bool`
- `public function isWritable(): bool`

## `Renesans\EventLoop\Timer`

**final class** · namespace `Renesans\EventLoop`

**Methods**

- `public function cancel(): void`
- `public function isActive(): bool`

