<?php

declare(strict_types=1);

namespace Renesans\TwoFactor;

interface TimeStepStoreInterface
{
    public function reserve(string $key, int $step, int $expiresAt): bool;

    public function cleanup(int $now): int;
}
