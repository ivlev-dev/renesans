<?php

declare(strict_types=1);

namespace Renesans\Reflection\Tests\Fixtures {
    #[MarkerAttribute('fn', priority: 9)]
    function fixtureFunction(int $a, ?string $b = null): string
    {
        return (string) $a;
    }
}

namespace {
    function renesans_global_fixture_function(int $value = 5): int
    {
        return $value;
    }
}
