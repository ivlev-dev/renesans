<?php

declare(strict_types=1);

namespace Renesans\EventLoop\Internal;

use Renesans\EventLoop\EventLoop;

/**
 * Fiber-aware event loop context stack.
 *
 * Each Fiber owns an independent stack keyed weakly by Fiber object; code running
 * outside a Fiber uses a process-level stack. This keeps Loop::get() deterministic
 * inside coroutines and scoped callbacks without a shared mutable "current loop"
 * across suspended Fibers.
 *
 * @internal
 */
final class LoopContext
{
    /** @var list<EventLoop> */
    private static array $mainStack = [];

    /** @var \WeakMap<object, list<EventLoop>>|null */
    private static ?\WeakMap $fiberStacks = null;

    private static int $activeFiberScopes = 0;

    public static function current(): ?EventLoop
    {
        if (self::$mainStack === [] && self::$activeFiberScopes === 0) {
            return null;
        }

        $fiber = \Fiber::getCurrent();

        if ($fiber === null) {
            if (self::$mainStack === []) {
                return null;
            }

            return self::$mainStack[\array_key_last(self::$mainStack)];
        }

        $stacks = self::$fiberStacks;

        if ($stacks === null) {
            return null;
        }

        $stack = $stacks[$fiber] ?? [];

        if ($stack === []) {
            return null;
        }

        return $stack[\array_key_last($stack)];
    }

    /**
     * @param mixed ...$args
     */
    public static function run(EventLoop $loop, callable $callback, mixed ...$args): mixed
    {
        self::push($loop);

        try {
            return $callback(...$args);
        } finally {
            self::pop();
        }
    }

    private static function push(EventLoop $loop): void
    {
        $fiber = \Fiber::getCurrent();

        if ($fiber === null) {
            self::$mainStack[] = $loop;

            return;
        }

        $stacks = self::$fiberStacks ??= new \WeakMap();
        $stack = $stacks[$fiber] ?? [];
        $stack[] = $loop;
        $stacks[$fiber] = $stack;
        self::$activeFiberScopes++;
    }

    private static function pop(): void
    {
        $fiber = \Fiber::getCurrent();

        if ($fiber === null) {
            \array_pop(self::$mainStack);

            return;
        }

        $stacks = self::$fiberStacks;

        if ($stacks === null) {
            return;
        }

        $stack = $stacks[$fiber] ?? [];
        \array_pop($stack);

        if (self::$activeFiberScopes > 0) {
            self::$activeFiberScopes--;
        }

        if ($stack === []) {
            unset($stacks[$fiber]);

            return;
        }

        $stacks[$fiber] = $stack;
    }
}
