<?php

declare(strict_types=1);

namespace Renesans\DevServer;

interface ProcessInterface
{
    public function isRunning(): bool;

    public function getPid(): ?int;

    public function sendSignal(int $signal): bool;

    public function stop(float $timeoutSeconds, ?int $signal = null): int;

    public function wait(): int;

    public function getExitCode(): ?int;

    public function close(): void;
}
