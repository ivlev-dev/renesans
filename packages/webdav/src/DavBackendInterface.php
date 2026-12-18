<?php

declare(strict_types=1);

namespace Renesans\WebDav;

use Psr\Http\Message\StreamInterface;

interface DavBackendInterface
{
    public function stat(string $path): ?DavResource;

    /**
     * @return list<DavResource>
     */
    public function list(string $path): array;

    public function read(string $path): StreamInterface;

    public function write(string $path, StreamInterface $content): void;

    public function createCollection(string $path): void;

    public function delete(string $path): void;

    public function copy(string $source, string $destination, bool $deep = true): void;

    public function move(string $source, string $destination): void;
}
