<?php

declare(strict_types=1);

namespace Renesans\DevServer;

final readonly class FileChangeBatch
{
    /**
     * @param list<FileChange> $changes
     */
    public function __construct(
        public array $changes,
    ) {
    }

    /**
     * @return list<string>
     */
    public function paths(): array
    {
        return array_map(
            static fn (FileChange $change): string => $change->path,
            $this->changes,
        );
    }

    public function isEmpty(): bool
    {
        return $this->changes === [];
    }

    public function count(): int
    {
        return count($this->changes);
    }
}
