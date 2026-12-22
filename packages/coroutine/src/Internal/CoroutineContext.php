<?php

declare(strict_types=1);

namespace Renesans\Coroutine\Internal;

use Renesans\Coroutine\Coroutine;

/**
 * Fiber-keyed coroutine lookup backed by WeakMap.
 *
 * The mapping disappears with the Fiber, so finished coroutines leave no
 * static "current" reference behind and code running inside a foreign Fiber
 * never observes someone else's coroutine.
 *
 * @internal
 */
final class CoroutineContext
{
    /** @var \WeakMap<\Fiber<mixed, mixed, mixed, mixed>, Coroutine>|null */
    private static ?\WeakMap $coroutines = null;

    /**
     * @param \Fiber<mixed, mixed, mixed, mixed> $fiber
     */
    public static function bind(\Fiber $fiber, Coroutine $coroutine): void
    {
        $coroutines = self::$coroutines ??= new \WeakMap();
        $coroutines[$fiber] = $coroutine;
    }

    /**
     * @param \Fiber<mixed, mixed, mixed, mixed> $fiber
     */
    public static function unbind(\Fiber $fiber): void
    {
        if (self::$coroutines !== null) {
            unset(self::$coroutines[$fiber]);
        }
    }

    public static function current(): ?Coroutine
    {
        $coroutines = self::$coroutines;

        if ($coroutines === null) {
            return null;
        }

        $fiber = \Fiber::getCurrent();

        if ($fiber === null) {
            return null;
        }

        return $coroutines[$fiber] ?? null;
    }
}
