<?php

declare(strict_types=1);

namespace Renesans\Runtime;

final class WorkerProcess
{
    private WorkerStatus $status = WorkerStatus::Starting;

    private float $stopDeadline = 0.0;

    private float $memoryMb = 0.0;

    private bool $killSent = false;

    private bool $memoryRestart = false;

    public function __construct(
        private readonly int $id,
        private readonly int $pid,
        private readonly int $generation,
        private readonly float $startedAt,
    ) {
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getPid(): int
    {
        return $this->pid;
    }

    public function getGeneration(): int
    {
        return $this->generation;
    }

    public function getStartedAt(): float
    {
        return $this->startedAt;
    }

    public function getStatus(): WorkerStatus
    {
        return $this->status;
    }

    public function setStatus(WorkerStatus $status): void
    {
        $this->status = $status;
    }

    public function isReady(): bool
    {
        return $this->status === WorkerStatus::Ready;
    }

    public function isStopping(): bool
    {
        return $this->status === WorkerStatus::Stopping;
    }

    public function getStopDeadline(): float
    {
        return $this->stopDeadline;
    }

    public function setStopDeadline(float $stopDeadline): void
    {
        $this->stopDeadline = $stopDeadline;
    }

    public function getMemoryMb(): float
    {
        return $this->memoryMb;
    }

    public function setMemoryMb(float $memoryMb): void
    {
        $this->memoryMb = $memoryMb;
    }

    public function isKillSent(): bool
    {
        return $this->killSent;
    }

    public function markKillSent(): void
    {
        $this->killSent = true;
    }

    public function isMemoryRestart(): bool
    {
        return $this->memoryRestart;
    }

    public function markMemoryRestart(): void
    {
        $this->memoryRestart = true;
    }
}
