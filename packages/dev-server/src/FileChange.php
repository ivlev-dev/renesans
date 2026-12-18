<?php

declare(strict_types=1);

namespace Renesans\DevServer;

final readonly class FileChange
{
    public function __construct(
        public string $path,
        public FileChangeType $type,
        public bool $isDirectory = false,
    ) {
    }
}
