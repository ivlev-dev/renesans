<?php

declare(strict_types=1);

namespace Renesans\Filesystem\Upload;

use Renesans\Filesystem\Visibility;

final class StoredFile
{
    public function __construct(
        public readonly string $path,
        public readonly string $originalName,
        public readonly int $size,
        public readonly string $mimeType,
        public readonly ?string $url = null,
        public readonly ?Visibility $visibility = null,
    ) {
    }
}
