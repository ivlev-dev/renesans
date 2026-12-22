<?php

declare(strict_types=1);

namespace Renesans\WebDav\Tests\Support;

use LogicException;
use Psr\Http\Message\StreamInterface;
use Renesans\WebDav\DavBackendInterface;
use Renesans\WebDav\DavResource;

final class TestTreeBackend implements DavBackendInterface
{
    public int $statCalls = 0;

    public int $listCalls = 0;

    /**
     * @var array<string, DavResource>
     */
    private array $resources = [];

    /**
     * @var array<string, list<DavResource>>
     */
    private array $children = [];

    /**
     * @param list<DavResource>|null $children
     */
    public function add(DavResource $resource, ?array $children = null): void
    {
        $this->resources[$resource->path] = $resource;

        if ($children !== null) {
            $this->children[$resource->path] = $children;
        }
    }

    public function stat(string $path): ?DavResource
    {
        $this->statCalls++;

        return $this->resources[$path] ?? null;
    }

    public function list(string $path): array
    {
        $this->listCalls++;

        return $this->children[$path] ?? [];
    }

    public function read(string $path): StreamInterface
    {
        throw new LogicException('Not used');
    }

    public function write(string $path, StreamInterface $content): void
    {
        throw new LogicException('Not used');
    }

    public function createCollection(string $path): void
    {
        throw new LogicException('Not used');
    }

    public function delete(string $path): void
    {
        throw new LogicException('Not used');
    }

    public function copy(string $source, string $destination, bool $deep = true): void
    {
        throw new LogicException('Not used');
    }

    public function move(string $source, string $destination): void
    {
        throw new LogicException('Not used');
    }
}
