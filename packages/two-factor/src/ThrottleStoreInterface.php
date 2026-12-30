<?php

declare(strict_types=1);

namespace Renesans\TwoFactor;

interface ThrottleStoreInterface
{
    public function hit(string $key, int $decaySeconds, int $now): int;

    public function clear(string $key): void;
}
