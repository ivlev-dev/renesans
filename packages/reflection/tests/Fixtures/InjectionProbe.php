<?php

declare(strict_types=1);

namespace Renesans\Reflection\Tests\Fixtures;

final class InjectionProbe
{
    public static int $wakeups = 0;

    public static int $destructs = 0;

    public function __wakeup(): void
    {
        self::$wakeups++;
    }

    public function __destruct()
    {
        self::$destructs++;
    }
}
