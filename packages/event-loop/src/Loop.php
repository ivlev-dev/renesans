<?php

declare(strict_types=1);

namespace Renesans\EventLoop;

use Time\Duration;

final class Loop
{
    private static ?EventLoop $default = null;

    public static function get(): EventLoop
    {
        return self::$default ??= new EventLoop();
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
        return (self::$default ??= new EventLoop())->onReadable($stream, $callback, $oneShot);
    }

    /**
     * @param resource $stream
     * @param callable(resource, StreamWatcher): void $callback
     */
    public static function onWritable(mixed $stream, callable $callback, bool $oneShot = false): StreamWatcher
    {
        return (self::$default ??= new EventLoop())->onWritable($stream, $callback, $oneShot);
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
        return (self::$default ??= new EventLoop())->onStream($stream, $onReadable, $onWritable, $oneShot);
    }

    /**
     * @param mixed ...$args
     */
    public static function delay(Duration|int|float $delay, callable $callback, mixed ...$args): Timer
    {
        return (self::$default ??= new EventLoop())->delay($delay, $callback, ...$args);
    }

    /**
     * @param mixed ...$args
     */
    public static function repeat(Duration|int|float $interval, callable $callback, mixed ...$args): Timer
    {
        return (self::$default ??= new EventLoop())->repeat($interval, $callback, ...$args);
    }

    /**
     * @param mixed ...$args
     */
    public static function defer(callable $callback, mixed ...$args): void
    {
        (self::$default ??= new EventLoop())->defer($callback, ...$args);
    }

    /**
     * @param mixed ...$args
     */
    public static function queue(callable $callback, mixed ...$args): void
    {
        (self::$default ??= new EventLoop())->queue($callback, ...$args);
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
        (self::$default ??= new EventLoop())->run();
    }

    public static function runOnce(?Duration $timeout = null): bool
    {
        return self::get()->runOnce($timeout);
    }

    public static function stop(): void
    {
        (self::$default ??= new EventLoop())->stop();
    }

    public static function isRunning(): bool
    {
        return self::get()->isRunning();
    }
}
