<?php

declare(strict_types=1);

namespace Renesans\Coroutine\Internal;

final class CancellationMarker
{
    /** @var \WeakMap<\Throwable, true>|null */
    private static ?\WeakMap $errors = null;

    public static function mark(\Throwable $error): void
    {
        self::$errors ??= new \WeakMap();
        self::$errors[$error] = true;
    }

    public static function isCancellation(\Throwable $error): bool
    {
        if (self::$errors === null || !isset(self::$errors[$error])) {
            return false;
        }

        return true;
    }
}
