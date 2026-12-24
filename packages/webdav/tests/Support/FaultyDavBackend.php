<?php

declare(strict_types=1);

namespace Renesans\WebDav\Tests\Support;

use Closure;
use Psr\Http\Message\StreamInterface;
use Renesans\WebDav\DavBackendInterface;
use Renesans\WebDav\DavResource;

final class FaultyDavBackend implements DavBackendInterface
{
    /**
     * @var (Closure(string, string): void)|null
     */
    public ?Closure $beforeCopy = null;

    /**
     * @var (Closure(string, string): void)|null
     */
    public ?Closure $beforeMove = null;

    /**
     * @var (Closure(string, string): void)|null
     */
    public ?Closure $beforeDelete = null;

    public function __construct(
        public readonly InMemoryDavBackend $inner,
    ) {
    }

    public function stat(string $path): ?DavResource
    {
        return $this->inner->stat($path);
    }

    public function list(string $path): array
    {
        return $this->inner->list($path);
    }

    public function read(string $path): StreamInterface
    {
        return $this->inner->read($path);
    }

    public function write(string $path, StreamInterface $content): void
    {
        $this->inner->write($path, $content);
    }

    public function createCollection(string $path): void
    {
        $this->inner->createCollection($path);
    }

    public function delete(string $path): void
    {
        if ($this->beforeDelete !== null) {
            ($this->beforeDelete)($path, '');
        }

        $this->inner->delete($path);
    }

    public function copy(string $source, string $destination, bool $deep = true): void
    {
        if ($this->beforeCopy !== null) {
            ($this->beforeCopy)($source, $destination);
        }

        $this->inner->copy($source, $destination, $deep);
    }

    public function move(string $source, string $destination): void
    {
        if ($this->beforeMove !== null) {
            ($this->beforeMove)($source, $destination);
        }

        $this->inner->move($source, $destination);
    }
}
