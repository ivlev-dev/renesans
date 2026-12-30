<?php

declare(strict_types=1);

namespace Renesans\WebDav;

final readonly class DavServerOptions
{
    public string $basePath;

    public function __construct(
        string $basePath = '',
        public bool $allowInfinitePropfind = false,
        public bool $createLockNullResources = true,
        public int $defaultLockTimeout = 3600,
        public int $maxLockTimeout = 86400,
        public int $maxUploadBytes = 67108864,
    ) {
        if ($this->maxUploadBytes < 1) {
            throw new \InvalidArgumentException('Maximum upload size must be positive');
        }

        $this->basePath = PathNormalizer::normalizeBasePath($basePath);
    }
}
