<?php

declare(strict_types=1);

namespace Renesans\WebDav\Tests\Support;

use Closure;
use Psr\Http\Message\StreamInterface;
use Renesans\WebDav\AtomicDavBackendInterface;
use Renesans\WebDav\DavResource;

final class AtomicFaultyDavBackend implements AtomicDavBackendInterface
{
    public int $replaceCalls = 0;

    public int $moveCalls = 0;

    /**
     * @var (Closure(string, string): void)|null
     */
    public ?Closure $beforeReplace = null;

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
        $this->inner->copy($source, $destination, $deep);
    }

    public function move(string $source, string $destination): void
    {
        $this->moveCalls++;

        if ($this->beforeMove !== null) {
            ($this->beforeMove)($source, $destination);
        }

        $this->inner->move($source, $destination);
    }

    public function replace(string $source, string $destination): void
    {
        $this->replaceCalls++;

        if ($this->beforeReplace !== null) {
            ($this->beforeReplace)($source, $destination);
        }

        $this->inner->replace($source, $destination);
    }
}
