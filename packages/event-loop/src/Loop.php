<?php

declare(strict_types=1);

namespace Renesans\EventLoop;

use Renesans\EventLoop\Internal\LoopContext;
use Time\Duration;

final class Loop
{
    private static ?EventLoop $default = null;

    /**
     * Returns the loop bound to the current execution context (scoped callback or
     * coroutine Fiber), falling back to the process-wide default loop.
     *
     * The default loop is a convenience for non-coroutine entry points; prefer
     * {@see self::scoped()} or coroutine-local loops when running independent
     * scenarios in the same process.
     */
    public static function get(): EventLoop
    {
        return LoopContext::current() ?? (self::$default ??= new EventLoop());
    }

    /**
     * Runs the callback with an explicit loop bound to the current context.
     *
     * Nested calls override the outer loop and restore it afterwards, including
     * when the callback throws or suspends inside a Fiber/coroutine. Other
     * Fibers keep their own loop.
     *
     * @param mixed ...$args
     */
    public static function scoped(EventLoop $loop, callable $callback, mixed ...$args): mixed
    {
        return LoopContext::run($loop, $callback, ...$args);
    }

    public static function set(EventLoop $loop): void
    {
        self::$default = $loop;
    }

    public static function reset(): void
    {
        self::$default = null;
    }

    /**
     * @param resource $stream
     * @param callable(resource, StreamWatcher): void $callback
     */
    public static function onReadable(mixed $stream, callable $callback, bool $oneShot = false): StreamWatcher
    {
        return self::get()->onReadable($stream, $callback, $oneShot);
    }

    /**
     * @param resource $stream
     * @param callable(resource, StreamWatcher): void $callback
     */
    public static function onWritable(mixed $stream, callable $callback, bool $oneShot = false): StreamWatcher
    {
        return self::get()->onWritable($stream, $callback, $oneShot);
    }

    /**
     * @param resource $stream
     * @param (callable(resource, StreamWatcher): void)|null $onReadable
     * @param (callable(resource, StreamWatcher): void)|null $onWritable
     */
    public static function onStream(
        mixed $stream,
        ?callable $onReadable,
        ?callable $onWritable,
        bool $oneShot = false,
    ): StreamWatcher {
        return self::get()->onStream($stream, $onReadable, $onWritable, $oneShot);
    }

    /**
     * @param mixed ...$args
     */
    public static function delay(Duration|int|float $delay, callable $callback, mixed ...$args): Timer
    {
        return self::get()->delay($delay, $callback, ...$args);
    }

    /**
     * @param mixed ...$args
     */
    public static function repeat(Duration|int|float $interval, callable $callback, mixed ...$args): Timer
    {
        return self::get()->repeat($interval, $callback, ...$args);
    }

    /**
     * @param mixed ...$args
     */
    public static function defer(callable $callback, mixed ...$args): void
    {
        self::get()->defer($callback, ...$args);
    }

    /**
     * @param mixed ...$args
     */
    public static function queue(callable $callback, mixed ...$args): void
    {
        self::get()->queue($callback, ...$args);
    }

    /**
     * @param int|array<int, int> $signals
     * @param callable(int, SignalWatcher): void $callback
     */
    public static function onSignal(int|array $signals, callable $callback): SignalWatcher
    {
        return self::get()->onSignal($signals, $callback);
    }

    public static function run(): void
    {
        self::get()->run();
    }

    public static function runOnce(?Duration $timeout = null): bool
    {
        return self::get()->runOnce($timeout);
    }

    public static function stop(): void
    {
        self::get()->stop();
    }

    public static function isRunning(): bool
    {
        return self::get()->isRunning();
    }

    /**
     * @internal
     */
    public static function isDefault(EventLoop $loop): bool
    {
        return self::$default === $loop;
    }
}
