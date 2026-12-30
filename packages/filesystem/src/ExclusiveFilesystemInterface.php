<?php

declare(strict_types=1);

namespace Renesans\Filesystem;

use Psr\Http\Message\StreamInterface;

interface ExclusiveFilesystemInterface
{
    /**
     * @param array<string, mixed> $options
     */
    public function writeStreamExclusive(string $path, StreamInterface $stream, array $options = []): bool;
}
