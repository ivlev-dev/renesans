<?php

declare(strict_types=1);

namespace Renesans\Runtime;

interface WorkerInterface
{
    public function start(): void;

    public function run(): void;

    public function stop(?float $timeout = null): void;

    public function reload(): void;
}
