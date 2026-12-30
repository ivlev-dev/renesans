<?php

declare(strict_types=1);

namespace Renesans\EventLoop\Internal;

use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Exception\EventLoopException;

/**
 * @internal
 */
final class GlobalSignalRegistry
{
    /** @var \WeakMap<EventLoop, array{write: resource, signals: array<int, true>}>|null */
    private static ?\WeakMap $loops = null;

    /** @var array<int, int> */
    private static array $signalCounts = [];

    /** @var array<int, mixed> */
    private static array $previousHandlers = [];

    private static ?bool $previousAsync = null;

    /** @var (\Closure(int): void)|null */
    private static ?\Closure $handler = null;

    /**
     * @param resource $write
     */
    public static function attach(EventLoop $loop, mixed $write): void
    {
        self::$loops ??= new \WeakMap();
        $entry = self::$loops[$loop] ?? ['write' => $write, 'signals' => []];
        $entry['write'] = $write;
        self::$loops[$loop] = $entry;
    }

    public static function detach(EventLoop $loop): void
    {
        if (self::$loops === null) {
            return;
        }

        $entry = self::$loops[$loop] ?? null;

        if ($entry === null) {
            return;
        }

        unset(self::$loops[$loop]);

        foreach (\array_keys($entry['signals']) as $signal) {
            self::releaseGlobalSignal($signal);
        }
    }

    /**
     * @param resource $write
     */
    public static function acquireSignal(EventLoop $loop, int $signal, mixed $write): void
    {
        self::attach($loop, $write);
        $entry = self::$loops[$loop] ?? null;

        if ($entry === null) {
            throw new EventLoopException('Signal registry is not initialized');
        }

        if (isset($entry['signals'][$signal])) {
            return;
        }

        if (!isset(self::$signalCounts[$signal])) {
            if (
                !\function_exists('pcntl_signal')
                || !\function_exists('pcntl_async_signals')
                || !\function_exists('pcntl_signal_get_handler')
            ) {
                throw new EventLoopException('Signal handling requires the pcntl extension');
            }

            if (self::$previousAsync === null) {
                self::$previousAsync = \pcntl_async_signals();
            }

            \pcntl_async_signals(true);
            $previous = \pcntl_signal_get_handler($signal);
            $handler = self::$handler ??= static function (int $received = 0): void {
                self::dispatch($received);
            };
            $installed = self::quietBool(fn (): bool => \pcntl_signal($signal, $handler));

            if ($installed === false) {
                if (self::$signalCounts === []) {
                    \pcntl_async_signals(self::$previousAsync);
                    self::$previousAsync = null;
                }

                throw new EventLoopException('Failed to install signal handler for signal ' . $signal);
            }

            self::$previousHandlers[$signal] = $previous;
            self::$signalCounts[$signal] = 0;
        }

        self::$signalCounts[$signal]++;
        $entry['signals'][$signal] = true;
        self::$loops[$loop] = $entry;
    }

    public static function releaseSignal(EventLoop $loop, int $signal): void
    {
        if (self::$loops === null) {
            return;
        }

        $entry = self::$loops[$loop] ?? null;

        if ($entry === null || !isset($entry['signals'][$signal])) {
            return;
        }

        unset($entry['signals'][$signal]);
        self::$loops[$loop] = $entry;
        self::releaseGlobalSignal($signal);
    }

    private static function releaseGlobalSignal(int $signal): void
    {
        if (!isset(self::$signalCounts[$signal])) {
            return;
        }

        self::$signalCounts[$signal]--;

        if (self::$signalCounts[$signal] > 0) {
            return;
        }

        unset(self::$signalCounts[$signal]);
        $previous = self::$previousHandlers[$signal] ?? null;
        unset(self::$previousHandlers[$signal]);

        if (\function_exists('pcntl_signal')) {
            if (\is_int($previous) || \is_callable($previous)) {
                self::quietBool(fn (): bool => \pcntl_signal($signal, $previous));
            } else {
                self::quietBool(fn (): bool => \pcntl_signal($signal, \defined('SIG_DFL') ? \SIG_DFL : 0));
            }
        }

        if (self::$signalCounts === [] && self::$previousAsync !== null) {
            \pcntl_async_signals(self::$previousAsync);
            self::$previousAsync = null;
        }
    }

    private static function dispatch(int $signal): void
    {
        if (self::$loops === null) {
            return;
        }

        $byte = \chr($signal & 0xFF);

        foreach (self::$loops as $entry) {
            $write = $entry['write'];

            if (\is_resource($write)) {
                self::quietIntOrFalse(fn (): int|false => \fwrite($write, $byte));
            }
        }
    }

    private static function quietBool(callable $operation): bool
    {
        set_error_handler(static function (): bool {
            return true;
        });

        try {
            return (bool) $operation();
        } finally {
            restore_error_handler();
        }
    }

    private static function quietIntOrFalse(callable $operation): int|false
    {
        set_error_handler(static function (): bool {
            return true;
        });

        try {
            $result = $operation();

            return is_int($result) ? $result : false;
        } finally {
            restore_error_handler();
        }
    }
}
