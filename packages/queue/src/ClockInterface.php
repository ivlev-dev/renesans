<?php

declare(strict_types=1);

namespace Renesans\Queue;

interface ClockInterface
{
    public function now(): int;
}
