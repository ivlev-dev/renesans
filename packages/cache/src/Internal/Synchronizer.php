<?php

declare(strict_types=1);

namespace Renesans\Cache\Internal;

use Renesans\Coroutine\Coroutine;
use Renesans\Coroutine\Mutex;

final class Synchronizer
{
    /** @var \WeakMap<object, array<string, Mutex>>|null */
    private static ?\WeakMap $locks = null;

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public static function synchronized(object $owner, string $key, callable $callback): mixed
    {
        $locks = self::$locks ??= new \WeakMap();
        $entries = $locks[$owner] ?? [];
        $mutex = $entries[$key] ?? null;

        if ($mutex === null) {
            $mutex = new Mutex();
            $entries[$key] = $mutex;
            $locks[$owner] = $entries;
        }

        if (Coroutine::getCurrent() !== null) {
            try {
                return $mutex->synchronized($callback);
            } finally {
                self::cleanup($owner, $key, $mutex);
            }
        }

        while (!$mutex->tryLock()) {
            usleep(1000);
        }

        try {
            return $callback();
        } finally {
            $mutex->unlock();
            self::cleanup($owner, $key, $mutex);
        }
    }

    private static function cleanup(object $owner, string $key, Mutex $mutex): void
    {
        if ($mutex->isLocked() || self::$locks === null) {
            return;
        }

        $entries = self::$locks[$owner] ?? [];
        unset($entries[$key]);

        if ($entries === []) {
            unset(self::$locks[$owner]);

            return;
        }

        self::$locks[$owner] = $entries;
    }
}
