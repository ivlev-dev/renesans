<?php

declare(strict_types=1);

namespace Renesans\EventLoop;

use Io\Poll\Backend;
use Io\Poll\Context;
use Io\Poll\Event;
use Io\Poll\FailedPollOperationException;
use Io\Poll\FailedPollWaitException;
use Io\Poll\Watcher;
use Renesans\EventLoop\Exception\EventLoopException;
use Renesans\EventLoop\Exception\LimitExceededException;
use Renesans\EventLoop\Exception\LoopAlreadyRunningException;
use Renesans\EventLoop\Internal\CallbackQueue;
use Renesans\EventLoop\Internal\ContextPollWaiter;
use Renesans\EventLoop\Internal\DurationUtil;
use Renesans\EventLoop\Internal\GlobalSignalRegistry;
use Renesans\EventLoop\Internal\LoopContext;
use Renesans\EventLoop\Internal\PollFailurePolicy;
use Renesans\EventLoop\Internal\PollWaiter;
use Renesans\EventLoop\Internal\SignalState;
use Renesans\EventLoop\Internal\StreamState;
use Renesans\EventLoop\Internal\TimerQueue;
use StreamPollHandle;
use Time\Duration;

final class EventLoop
{
    private const TICK_BATCH_LIMIT = 1024;

    private const MAX_EVENTS = 1024;

    private const MAX_SIGNAL = 64;

    private const DEFAULT_MAX_TIMERS = 100000;

    private const DEFAULT_MAX_WATCHERS = 100000;

    private const DEFAULT_MAX_QUEUED = 2000000;

    private Context $context;

    private PollWaiter $pollWaiter;

    private PollFailurePolicy $pollFailurePolicy;

    /** @var (\Closure(): int) */
    private \Closure $clock;

    /** @var (\Closure(int): void) */
    private \Closure $sleeper;

    private CallbackQueue $microtasks;

    private CallbackQueue $deferred;

    private TimerQueue $timers;

    /** @var array<int, StreamState> */
    private array $streamStates = [];

    /** @var array<int, SignalState> */
    private array $signalStatesById = [];

    /** @var array<int, list<SignalState>> */
    private array $signalStatesBySignal = [];

    /** @var resource|null */
    private mixed $signalRead = null;

    /** @var resource|null */
    private mixed $signalWrite = null;

    private ?Watcher $signalPollWatcher = null;

    private int $nextSignalId = 0;


    /** @var (\Closure(\Throwable): void)|null */
    private ?\Closure $errorHandler = null;

    private bool $running = false;

    private bool $stopRequested = false;

    /**
     * @param (callable(): int)|null $clock
     * @param (callable(int): void)|null $sleeper
     */
    public function __construct(
        Backend $backend = Backend::Auto,
        ?callable $clock = null,
        ?callable $sleeper = null,
        ?PollWaiter $pollWaiter = null,
        private readonly int $maxTimers = self::DEFAULT_MAX_TIMERS,
        private readonly int $maxStreamWatchers = self::DEFAULT_MAX_WATCHERS,
        private readonly int $maxQueuedCallbacks = self::DEFAULT_MAX_QUEUED,
        private readonly int $timerBatchLimit = self::TICK_BATCH_LIMIT,
    ) {
        if ($maxTimers < 1 || $maxStreamWatchers < 1 || $maxQueuedCallbacks < 1 || $timerBatchLimit < 1) {
            throw new \InvalidArgumentException('Event loop limits must be positive');
        }
        $this->context = new Context($backend);
        $this->pollWaiter = $pollWaiter ?? new ContextPollWaiter();
        $this->pollFailurePolicy = new PollFailurePolicy();
        $this->clock = $clock === null
            ? static fn (): int => \hrtime(true)
            : \Closure::fromCallable($clock);
        $this->sleeper = $sleeper === null
            ? static function (int $nanoseconds): void {
                if ($nanoseconds <= 0) {
                    return;
                }

                $microseconds = \intdiv($nanoseconds + 999, 1000);
                \usleep($microseconds);
            }
        : \Closure::fromCallable($sleeper);
        $this->microtasks = new CallbackQueue();
        $this->deferred = new CallbackQueue();
        $this->timers = new TimerQueue();
    }

    public function __destruct()
    {
        foreach (\array_values($this->signalStatesById) as $state) {
            $this->cancelSignalState($state);
        }

        $this->signalStatesById = [];
        $this->signalStatesBySignal = [];
        $this->closeSignalPipe();
    }

    public function setErrorHandler(?callable $handler): void
    {
        $this->errorHandler = $handler === null ? null : \Closure::fromCallable($handler);
    }

    public function isIdle(): bool
    {
        if ($this->streamStates !== []) {
            $this->pruneInvalidStreams();
        }

        return $this->microtasks->isEmpty()
            && $this->deferred->isEmpty()
            && $this->timers->isEmpty()
            && $this->streamStates === []
            && $this->signalStatesById === [];
    }

    public function getBackend(): Backend
    {
        return $this->context->getBackend();
    }

    public function getPollFailureCount(): int
    {
        return $this->pollFailurePolicy->totalFailures();
    }

    public function getConsecutivePollFailures(): int
    {
        return $this->pollFailurePolicy->consecutiveFailures();
    }

    public function getPollBackoffCount(): int
    {
        return $this->pollFailurePolicy->backoffSleeps();
    }

    /**
     * @param resource $stream
     * @param callable(resource, StreamWatcher): void $callback
     */
    public function onReadable(mixed $stream, callable $callback, bool $oneShot = false): StreamWatcher
    {
        return $this->registerStream($stream, \Closure::fromCallable($callback), null, $oneShot, false);
    }

    /**
     * @param resource $stream
     * @param callable(resource, StreamWatcher): void $callback
     */
    public function onWritable(mixed $stream, callable $callback, bool $oneShot = false): StreamWatcher
    {
        return $this->registerStream($stream, null, \Closure::fromCallable($callback), $oneShot, false);
    }

    /**
     * @param resource $stream
     * @param (callable(resource, StreamWatcher): void)|null $onReadable
     * @param (callable(resource, StreamWatcher): void)|null $onWritable
     */
    public function onStream(
        mixed $stream,
        ?callable $onReadable,
        ?callable $onWritable,
        bool $oneShot = false,
    ): StreamWatcher {
        if ($onReadable === null && $onWritable === null) {
            throw new \InvalidArgumentException('At least one stream callback is required');
        }

        return $this->registerStream(
            $stream,
            $onReadable === null ? null : \Closure::fromCallable($onReadable),
            $onWritable === null ? null : \Closure::fromCallable($onWritable),
            $oneShot,
            true,
        );
    }

    /**
     * @param mixed ...$args
     */
    public function delay(Duration|int|float $delay, callable $callback, mixed ...$args): Timer
    {
        $delayNs = DurationUtil::toNanoseconds($delay);

        if ($this->timers->count() >= $this->maxTimers) {
            throw new LimitExceededException('Maximum number of timers exceeded');
        }

        $id = $this->timers->schedule($this->now(), $delayNs, $callback, $args === [] ? [] : \array_values($args), 0);

        return new Timer($this->timers, $id);
    }

    /**
     * @param mixed ...$args
     */
    public function repeat(Duration|int|float $interval, callable $callback, mixed ...$args): Timer
    {
        $intervalNs = DurationUtil::toNanoseconds($interval);

        if ($intervalNs <= 0) {
            throw new \InvalidArgumentException('Repeat interval must be positive');
        }

        if ($this->timers->count() >= $this->maxTimers) {
            throw new LimitExceededException('Maximum number of timers exceeded');
        }

        $id = $this->timers->schedule($this->now(), $intervalNs, $callback, $args === [] ? [] : \array_values($args), $intervalNs);

        return new Timer($this->timers, $id);
    }

    /**
     * @param mixed ...$args
     */
    public function defer(callable $callback, mixed ...$args): void
    {
        $deferred = $this->deferred;

        if ($deferred->size >= $this->maxQueuedCallbacks) {
            throw new LimitExceededException('Maximum number of deferred callbacks exceeded');
        }

        $closure = $callback instanceof \Closure ? $callback : \Closure::fromCallable($callback);

        if ($args === []) {
            $deferred->items[] = $closure;
            $deferred->size++;
            return;
        }

        $deferred->pushWithArguments($closure, \array_values($args));
    }

    /**
     * @internal
     */
    public function queueClosure(\Closure $callback): void
    {
        $microtasks = $this->microtasks;

        if ($microtasks->size >= $this->maxQueuedCallbacks) {
            throw new LimitExceededException('Maximum number of queued callbacks exceeded');
        }

        $microtasks->items[] = $callback;
        $microtasks->size++;
    }

    /**
     * @param mixed ...$args
     */
    public function queue(callable $callback, mixed ...$args): void
    {
        $microtasks = $this->microtasks;

        if ($microtasks->size >= $this->maxQueuedCallbacks) {
            throw new LimitExceededException('Maximum number of queued callbacks exceeded');
        }

        $closure = $callback instanceof \Closure ? $callback : \Closure::fromCallable($callback);

        if ($args === []) {
            $microtasks->items[] = $closure;
            $microtasks->size++;
            return;
        }

        $microtasks->pushWithArguments($closure, \array_values($args));
    }

    /**
     * @param int|array<int, int> $signals
     * @param callable(int, SignalWatcher): void $callback
     */
    public function onSignal(int|array $signals, callable $callback): SignalWatcher
    {
        if (!self::signalsSupported()) {
            throw new EventLoopException('Signal handling requires the pcntl extension');
        }

        $normalized = $this->normalizeSignals($signals);
        $this->ensureSignalPipe();
        $write = $this->signalWrite;

        if (!\is_resource($write)) {
            throw new EventLoopException('Signal pipe is not initialized');
        }

        $acquired = [];

        foreach ($normalized as $signal) {
            if (($this->signalStatesBySignal[$signal] ?? []) !== []) {
                continue;
            }

            try {
                GlobalSignalRegistry::acquireSignal($this, $signal, $write);
                $acquired[] = $signal;
            } catch (\Throwable $error) {
                foreach ($acquired as $doneSignal) {
                    GlobalSignalRegistry::releaseSignal($this, $doneSignal);
                }

                if ($this->signalStatesById === []) {
                    $this->closeSignalPipe();
                }

                throw $error;
            }
        }

        $state = new SignalState(
            ++$this->nextSignalId,
            $normalized,
            \Closure::fromCallable($callback),
        );
        $watcher = new SignalWatcher($this, $state);
        $state->publicWatcher = $watcher;
        $this->signalStatesById[$state->id] = $state;

        foreach ($normalized as $signal) {
            $this->signalStatesBySignal[$signal][] = $state;
        }

        return $watcher;
    }

    public function run(): void
    {
        if ($this->running) {
            throw new LoopAlreadyRunningException('Event loop is already running');
        }

        $this->running = true;
        $this->stopRequested = false;

        try {
            $iteration = 0;

            while ($this->shouldContinue()) {
                $this->tick(null, ($iteration++ & 255) === 0);
            }
        } finally {
            $this->running = false;
            $this->stopRequested = false;
        }
    }

    public function runOnce(?Duration $timeout = null): bool
    {
        if ($this->running) {
            throw new LoopAlreadyRunningException('Event loop is already running');
        }

        $timeoutNs = $timeout === null ? null : DurationUtil::toNanoseconds($timeout);
        $this->stopRequested = false;

        try {
            return $this->tick($timeoutNs);
        } finally {
            $this->stopRequested = false;
        }
    }

    public function stop(): void
    {
        $this->stopRequested = true;
    }

    public function isRunning(): bool
    {
        return $this->running;
    }

    /**
     * @internal
     */
    public function cancelStreamState(StreamState $state, ?\Throwable $reason = null, bool $notify = false): void
    {
        if (!$state->active) {
            return;
        }

        $state->active = false;
        unset($this->streamStates[$state->id]);

        $watch = $state->watcher;
        $state->watcher = null;
        $state->publicWatcher = null;
        $state->onReadable = null;
        $state->onWritable = null;
        $cancelHandler = $state->cancelHandler;
        $state->cancelHandler = null;

        if ($watch !== null && $watch->isActive()) {
            $watch->remove();
        }

        if ($notify && $cancelHandler !== null) {
            try {
                $cancelHandler($reason);
            } catch (\Throwable $error) {
                $this->handleError($error);
            }
        }
    }

    /**
     * @internal
     */
    public function cancelSignalState(SignalState $state): void
    {
        if (!$state->active) {
            return;
        }

        $state->active = false;
        $state->publicWatcher = null;
        $state->callback = null;
        unset($this->signalStatesById[$state->id]);

        foreach ($state->signals as $signal) {
            $remaining = [];

            foreach ($this->signalStatesBySignal[$signal] ?? [] as $candidate) {
                if ($candidate !== $state) {
                    $remaining[] = $candidate;
                }
            }

            if ($remaining === []) {
                unset($this->signalStatesBySignal[$signal]);
                GlobalSignalRegistry::releaseSignal($this, $signal);
            } else {
                $this->signalStatesBySignal[$signal] = $remaining;
            }
        }

        if ($this->signalStatesById === []) {
            $this->closeSignalPipe();
        }
    }

    private function tick(?int $timeoutNs, bool $prune = true): bool
    {
        if ($this->stopRequested) {
            return false;
        }

        $entered = LoopContext::enter($this, Loop::isDefault($this));

        try {
            return $this->tickInternal($timeoutNs, $prune);
        } finally {
            LoopContext::leave($entered);
        }
    }

    private function tickInternal(?int $timeoutNs, bool $prune): bool
    {
        if ($prune && $this->streamStates !== []) {
            $this->pruneInvalidStreams();
        }

        $didWork = false;
        $microtasksRemaining = false;
        $microtasks = $this->microtasks;

        if ($microtasks->size > 0) {
            [$didWork, $microtasksRemaining, $stopped] = $this->drainQueue($microtasks, self::TICK_BATCH_LIMIT);

            if ($stopped) {
                return $didWork;
            }
        }

        $hasTimers = !$this->timers->isEmpty();
        $timerBudget = $this->timerBatchLimit;

        if ($hasTimers) {
            [$timerWork, $stopped] = $this->runDueTimers($timerBudget);
            $didWork = $didWork || $timerWork;

            if ($stopped) {
                return $didWork;
            }
        }

        $now = $hasTimers ? $this->now() : 0;
        $nextTimer = $hasTimers ? $this->timers->nextExpiration() : null;
        $readyImmediate = $microtasksRemaining
            || $this->microtasks->size > 0
            || $this->deferred->size > 0
            || ($nextTimer !== null && $nextTimer <= $now);
        $hasWatchers = $this->streamStates !== [] || $this->signalStatesById !== [];
        $shouldWait = $hasWatchers || $nextTimer !== null || $readyImmediate;

        if ($shouldWait) {
            $waitNs = $this->resolveWaitNanoseconds($readyImmediate, $hasWatchers, $nextTimer, $now, $timeoutNs);

            if ($hasWatchers || $this->hasPositiveWait($waitNs)) {
                [$watchWork, $stopped] = $this->pollWatchers($waitNs);
                $didWork = $didWork || $watchWork;

                if ($stopped) {
                    return $didWork;
                }
            }

            if (!$this->timers->isEmpty()) {
                [$timerWork, $stopped] = $this->runDueTimers($timerBudget);
                $didWork = $didWork || $timerWork;

                if ($stopped) {
                    return $didWork;
                }
            }

            if ($this->signalStatesById !== []) {
                [$signalWork, $stopped] = $this->dispatchSignals();
                $didWork = $didWork || $signalWork;

                if ($stopped) {
                    return $didWork;
                }
            }
        }

        $deferred = $this->deferred;
        $deferredLimit = \min($deferred->size, self::TICK_BATCH_LIMIT);

        if ($deferredLimit > 0) {
            [$deferredWork] = $this->drainQueue($deferred, $deferredLimit);
            $didWork = $didWork || $deferredWork;
        }

        return $didWork;
    }

    /**
     * @return array{0: bool, 1: bool, 2: bool} [didWork, hasPendingWithinBatch, stopped]
     */
    private function drainQueue(CallbackQueue $queue, int $limit): array
    {
        $didWork = false;
        $processed = 0;

        while ($processed < $limit && $queue->size > 0) {
            $head = $queue->head;
            $callback = $queue->items[$head];
            $arguments = null;

            $arguments = null;

            if ($queue->arguments !== []) {
                $arguments = $queue->arguments[$head] ?? null;

                if ($arguments !== null) {
                    unset($queue->arguments[$head]);
                }
            }

            $queue->items[$head] = null;
            $queue->head = $head + 1;
            $queue->size--;

            if ($callback === null) {
                continue;
            }

            try {
                if ($arguments === null) {
                    $callback();
                } else {
                    $callback(...$arguments);
                }
            } catch (\Throwable $error) {
                $this->handleError($error);
            }

            $didWork = true;
            $processed++;

            if ($this->stopRequested) {
                $queue->afterDrain();

                return [$didWork, true, true];
            }
        }

        if ($processed > 0) {
            $queue->afterDrain();
        }

        return [$didWork, $processed === $limit && $queue->size > 0, false];
    }

    /**
     * @return array{0: bool, 1: bool} [didWork, stopped]
     */
    private function runDueTimers(int &$budget): array
    {
        if ($budget <= 0) {
            return [false, false];
        }

        $now = $this->now();
        $this->timers->collectDue($now);
        $didWork = false;
        $processed = 0;

        while ($processed < $budget && ($entry = $this->timers->takeNextDueCallback()) !== null) {
            $this->invokeTimerArgs($entry[0], $entry[1]);
            $didWork = true;
            $processed++;
            $budget--;

            if ($this->stopRequested) {
                return [$didWork, true];
            }
        }

        return [$didWork, false];
    }

    private function resolveWaitNanoseconds(
        bool $readyImmediate,
        bool $hasWatchers,
        ?int $nextTimer,
        int $now,
        ?int $timeoutNs,
    ): ?int {
        if ($readyImmediate) {
            $waitNs = 0;
        } elseif ($nextTimer !== null) {
            $waitNs = \max(0, $nextTimer - $now);
        } elseif ($hasWatchers) {
            $waitNs = null;
        } else {
            $waitNs = 0;
        }

        if ($timeoutNs !== null && ($waitNs === null || $timeoutNs < $waitNs)) {
            $waitNs = \max(0, $timeoutNs);
        }

        return $waitNs;
    }

    /**
     * @return array{0: bool, 1: bool} [didWork, stopped]
     */
    private function pollWatchers(?int $waitNs): array
    {
        $didWork = false;

        try {
            $events = $this->pollWaiter->wait(
                $this->context,
                $waitNs === null ? null : DurationUtil::fromNanoseconds($waitNs),
                self::MAX_EVENTS,
            );
            $this->pollFailurePolicy->recordSuccess();
        } catch (FailedPollWaitException $error) {
            if ($error->getCode() === FailedPollOperationException::ERROR_INTERRUPTED) {
                $events = [];
            } else {
                $this->handlePollFailure($error, $waitNs);
                $events = [];
            }
        }

        foreach ($events as $pollWatcher) {
            if ($this->stopRequested) {
                return [$didWork, true];
            }

            if ($pollWatcher === $this->signalPollWatcher) {
                [$signalWork] = $this->dispatchSignals();

                if ($signalWork) {
                    $didWork = true;
                }

                continue;
            }

            if ($this->handleStreamEvent($pollWatcher)) {
                $didWork = true;
            }
        }

        if ($this->signalStatesById !== []) {
            [$signalWork] = $this->dispatchSignals();

            if ($signalWork) {
                $didWork = true;
            }
        }

        return [$didWork, $this->stopRequested];
    }

    private function handleStreamEvent(Watcher $pollWatcher): bool
    {
        $state = $pollWatcher->getData();

        if (!$state instanceof StreamState || !$state->active) {
            return false;
        }

        $stream = $state->stream;

        if (!\is_resource($stream)) {
            $this->cancelStreamState($state);

            return false;
        }

        $errorTriggered = $pollWatcher->hasTriggered(Event::Error);
        $hangUpTriggered = $pollWatcher->hasTriggered(Event::HangUp);
        $readTriggered = $pollWatcher->hasTriggered(Event::Read) || $errorTriggered || $hangUpTriggered;
        $writeTriggered = $pollWatcher->hasTriggered(Event::Write);
        $publicWatcher = $state->publicWatcher;

        if ($readTriggered && $state->onReadable !== null && $publicWatcher !== null) {
            try {
                ($state->onReadable)($stream, $publicWatcher);
            } catch (\Throwable $error) {
                $this->handleError($error);
            }
        }

        $writeCallback = $state->onWritable;
        $publicWatcher = $state->publicWatcher;

        if ($this->isStreamActive($state) && !$this->shouldStop() && $writeTriggered && $writeCallback !== null && $publicWatcher !== null) {
            try {
                $writeCallback($stream, $publicWatcher);
            } catch (\Throwable $error) {
                $this->handleError($error);
            }
        }

        if (!$this->isStreamActive($state)) {
            return true;
        }

        if (($state->oneShot && ($readTriggered || $writeTriggered)) || $errorTriggered || $hangUpTriggered || !$this->isResourceOpen($stream)) {
            $reason = !$this->isResourceOpen($stream)
                ? new EventLoopException('Stream closed')
                : new EventLoopException('Stream closed by peer');
            $this->cancelStreamState($state, $reason, true);
        }

        return true;
    }

    /**
     * @param resource $stream
     * @param (\Closure(resource, StreamWatcher): void)|null $onReadable
     * @param (\Closure(resource, StreamWatcher): void)|null $onWritable
     */
    private function registerStream(
        mixed $stream,
        ?\Closure $onReadable,
        ?\Closure $onWritable,
        bool $oneShot,
        bool $fromStream,
    ): StreamWatcher {
        if (!\is_resource($stream)) {
            throw new \InvalidArgumentException('Stream must be a valid resource');
        }

        $id = (int) $stream;
        $existing = $this->streamStates[$id] ?? null;

        if ($existing !== null) {
            return $this->addStreamCallbacks($existing, $onReadable, $onWritable, $oneShot, $fromStream);
        }

        if ($onReadable === null && $onWritable === null) {
            throw new \InvalidArgumentException('At least one stream callback is required');
        }

        if (\count($this->streamStates) >= $this->maxStreamWatchers) {
            throw new LimitExceededException('Maximum number of stream watchers exceeded');
        }

        \stream_set_blocking($stream, false);
        $handle = new StreamPollHandle($stream);
        $state = new StreamState(
            $id,
            $stream,
            $handle,
            null,
            $onReadable,
            $onWritable,
            $oneShot,
        );
        $pollWatcher = $this->context->add(
            $handle,
            self::eventsFor($onReadable, $onWritable),
            $state,
        );
        $state->watcher = $pollWatcher;
        $watcher = new StreamWatcher($this, $state);
        $state->publicWatcher = $watcher;
        $this->streamStates[$id] = $state;

        return $watcher;
    }

    /**
     * @param (\Closure(resource, StreamWatcher): void)|null $onReadable
     * @param (\Closure(resource, StreamWatcher): void)|null $onWritable
     */
    private function addStreamCallbacks(
        StreamState $state,
        ?\Closure $onReadable,
        ?\Closure $onWritable,
        bool $oneShot,
        bool $fromStream,
    ): StreamWatcher {
        if ($fromStream) {
            throw new \LogicException('Stream is already watched');
        }

        if ($onReadable !== null) {
            if ($state->onReadable !== null) {
                throw new \LogicException('Readable callback is already registered for this stream');
            }

            $state->onReadable = $onReadable;
        }

        if ($onWritable !== null) {
            if ($state->onWritable !== null) {
                throw new \LogicException('Writable callback is already registered for this stream');
            }

            $state->onWritable = $onWritable;
        }

        if ($oneShot) {
            $state->oneShot = true;
        }

        $watcher = $state->watcher;

        if ($watcher !== null && $watcher->isActive()) {
            $watcher->modifyEvents(self::eventsFor($state->onReadable, $state->onWritable));
        }

        $publicWatcher = $state->publicWatcher;

        if ($publicWatcher === null) {
            throw new EventLoopException('Stream watcher is not initialized');
        }

        return $publicWatcher;
    }

    /**
     * @param (\Closure(resource, StreamWatcher): void)|null $onReadable
     * @param (\Closure(resource, StreamWatcher): void)|null $onWritable
     * @return list<Event>
     */
    private static function eventsFor(?\Closure $onReadable, ?\Closure $onWritable): array
    {
        $events = [];

        if ($onReadable !== null) {
            $events[] = Event::Read;
        }

        if ($onWritable !== null) {
            $events[] = Event::Write;
        }

        return $events;
    }

    /**
     * @return array{0: bool, 1: bool} [didWork, stopped]
     */
    private function dispatchSignals(): array
    {
        $didWork = false;

        while ($this->signalRead !== null && \is_resource($this->signalRead)) {
            // Неблокирующий signal-pipe: EAGAIN/EINTR ожидаемы, ошибка означает отсутствие сигналов.
            $chunk = @\fread($this->signalRead, 8192);

            if ($chunk === false || $chunk === '') {
                break;
            }

            $length = \strlen($chunk);

            for ($i = 0; $i < $length; $i++) {
                if ($this->stopRequested) {
                    return [$didWork, true];
                }

                $signal = \ord($chunk[$i]);
                $states = $this->signalStatesBySignal[$signal] ?? [];

                foreach ($states as $state) {
                    if (!$state->active) {
                        continue;
                    }

                    $publicWatcher = $state->publicWatcher;

                    if ($publicWatcher === null) {
                        continue;
                    }

                    if ($state->callback === null) {
                        continue;
                    }

                    $this->invokeSignal($state->callback, $signal, $publicWatcher);
                    $didWork = true;

                    if ($this->stopRequested) {
                        return [$didWork, true];
                    }
                }
            }
        }

        return [$didWork, false];
    }

    private function handleError(\Throwable $error): void
    {
        if ($this->errorHandler !== null) {
            ($this->errorHandler)($error);

            return;
        }

        throw $error;
    }

    private function handlePollFailure(FailedPollWaitException $error, ?int $waitNs): void
    {
        $delayNs = $this->pollFailurePolicy->recordFailure();

        if ($this->errorHandler !== null) {
            ($this->errorHandler)($error);
        }

        if ($this->stopRequested) {
            return;
        }

        $sleepNs = $waitNs !== null && $waitNs > 0 ? \min($delayNs, $waitNs) : $delayNs;

        if ($sleepNs <= 0) {
            return;
        }

        $this->pollFailurePolicy->recordBackoffSleep();
        ($this->sleeper)($sleepNs);
    }

    private function now(): int
    {
        return ($this->clock)();
    }

    /**
     * @param array<int, mixed> $args
     */
    private function invokeTimerArgs(\Closure $callback, array $args): void
    {
        try {
            if ($args === []) {
                $callback();
            } else {
                $callback(...$args);
            }
        } catch (\Throwable $error) {
            $this->handleError($error);
        }
    }

    private function invokeSignal(\Closure $callback, int $signal, SignalWatcher $watcher): void
    {
        try {
            $callback($signal, $watcher);
        } catch (\Throwable $error) {
            $this->handleError($error);
        }
    }

    /**
     * @param int|array<int, int> $signals
     * @return list<int>
     */
    private function normalizeSignals(int|array $signals): array
    {
        $list = \is_int($signals) ? [$signals] : $signals;

        if ($list === []) {
            throw new \InvalidArgumentException('At least one signal is required');
        }

        $result = [];
        $seen = [];

        foreach ($list as $signal) {
            if (!self::isInt($signal)) {
                throw new \InvalidArgumentException('Signal numbers must be integers');
            }

            if ($signal < 1 || $signal > self::MAX_SIGNAL) {
                throw new \InvalidArgumentException('Invalid signal number');
            }

            if (
                (\defined('SIGKILL') && $signal === \SIGKILL)
                || (\defined('SIGSTOP') && $signal === \SIGSTOP)
            ) {
                throw new \InvalidArgumentException('Signal cannot be caught or ignored');
            }

            if (isset($seen[$signal])) {
                continue;
            }

            $seen[$signal] = true;
            $result[] = $signal;
        }

        return $result;
    }

    private static function signalsSupported(): bool
    {
        return \extension_loaded('pcntl')
            && \function_exists('pcntl_signal')
            && \function_exists('pcntl_async_signals');
    }

    private function ensureSignalPipe(): void
    {
        if ($this->signalRead !== null && $this->signalWrite !== null && $this->signalPollWatcher !== null) {
            return;
        }

        // Подавляем warning платформы при отказе; результат false проверяется явно ниже.
        $pair = @\stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);

        if ($pair === false) {
            throw new EventLoopException('Failed to create signal pipe');
        }

        \stream_set_blocking($pair[0], false);
        \stream_set_blocking($pair[1], false);
        $this->signalRead = $pair[0];
        $this->signalWrite = $pair[1];
        $handle = new StreamPollHandle($this->signalRead);
        $this->signalPollWatcher = $this->context->add($handle, [Event::Read], null);
        GlobalSignalRegistry::attach($this, $this->signalWrite);
    }

    private function closeSignalPipe(): void
    {
        GlobalSignalRegistry::detach($this);
        $watcher = $this->signalPollWatcher;

        if ($watcher !== null) {
            if ($watcher->isActive()) {
                $watcher->remove();
            }

            $this->signalPollWatcher = null;
        }

        if ($this->signalRead !== null && \is_resource($this->signalRead)) {
            // При остановке loop дескриптор может быть уже закрыт — warning не нужен.
            @\fclose($this->signalRead);
        }

        if ($this->signalWrite !== null && \is_resource($this->signalWrite)) {
            // При остановке loop дескриптор может быть уже закрыт — warning не нужен.
            @\fclose($this->signalWrite);
        }

        $this->signalRead = null;
        $this->signalWrite = null;
    }

    private static function isInt(mixed $value): bool
    {
        return \is_int($value);
    }

    private function pruneInvalidStreams(): void
    {
        foreach ($this->streamStates as $state) {
            $watcher = $state->watcher;

            if (!$state->active || !\is_resource($state->stream) || ($watcher !== null && !$watcher->isActive())) {
                $this->cancelStreamState($state, new EventLoopException('Stream closed'), true);
            }
        }
    }

    private function hasWork(): bool
    {
        return !$this->microtasks->isEmpty()
            || !$this->deferred->isEmpty()
            || !$this->timers->isEmpty()
            || $this->streamStates !== []
            || $this->signalStatesById !== [];
    }

    private function shouldContinue(): bool
    {
        return !$this->stopRequested && $this->hasWork();
    }

    private function shouldStop(): bool
    {
        return $this->stopRequested;
    }

    private function isStreamActive(StreamState $state): bool
    {
        return $state->active;
    }

    private function isResourceOpen(mixed $resource): bool
    {
        return \is_resource($resource);
    }

    private function hasPositiveWait(int|float|null $waitNs): bool
    {
        return $waitNs !== null && $waitNs > 0;
    }
}
