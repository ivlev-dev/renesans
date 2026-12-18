<?php

declare(strict_types=1);

namespace Renesans\Filesystem;

final class FileMetadata
{
    public function __construct(
        public readonly string $path,
        public readonly int $size,
        public readonly int $lastModified,
        public readonly ?string $mimeType = null,
        public readonly bool $isDirectory = false,
        public readonly ?Visibility $visibility = null,
    ) {
    }
}
