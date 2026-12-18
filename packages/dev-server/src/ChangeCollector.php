<?php

declare(strict_types=1);

namespace Renesans\DevServer;

final class ChangeCollector
{
    /**
     * @var array<string, FileChange>
     */
    private array $changes = [];

    public function merge(FileChange $change): void
    {
        $existing = $this->changes[$change->path] ?? null;

        if ($existing === null) {
            $this->changes[$change->path] = $change;

            return;
        }

        if ($existing->isDirectory !== $change->isDirectory) {
            $this->changes[$change->path] = $change;

            return;
        }

        if ($existing->type === $change->type) {
            return;
        }

        $type = $existing->type === FileChangeType::Deleted || $change->type === FileChangeType::Deleted
            ? FileChangeType::Deleted
            : FileChangeType::Added;

        $this->changes[$change->path] = new FileChange($change->path, $type, $change->isDirectory);
    }

    public function isEmpty(): bool
    {
        return $this->changes === [];
    }

    public function toBatch(): FileChangeBatch
    {
        return new FileChangeBatch(array_values($this->changes));
    }

    /**
     * @return list<FileChange>
     */
    public function toList(): array
    {
        return array_values($this->changes);
    }
}
