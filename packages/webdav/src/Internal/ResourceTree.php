<?php

declare(strict_types=1);

namespace Renesans\WebDav\Internal;

use Renesans\WebDav\DavBackendInterface;
use Renesans\WebDav\DavResource;
use Renesans\WebDav\Lock;
use Renesans\WebDav\PathNormalizer;

final class ResourceTree
{
    public function __construct(
        private readonly DavBackendInterface $backend,
    ) {
    }

    /**
     * @return list<DavResource>
     */
    public function collectForPropfind(string $path, DavResource $resource, int $depth): array
    {
        if ($depth === Lock::DEPTH_ZERO || !$resource->isCollection()) {
            return [$resource];
        }

        if ($depth === 1) {
            return [$resource, ...$this->children($resource)];
        }

        return $this->collectAll($path, $resource);
    }

    /**
     * @return list<DavResource>
     */
    public function collectAll(string $path, ?DavResource $root = null): array
    {
        $root ??= $this->backend->stat($path);

        if ($root === null) {
            return [];
        }

        if (!$root->isCollection()) {
            return [$root];
        }

        $rootPath = PathNormalizer::normalize($root->path);
        $visited = [$rootPath => true];
        $result = [];
        $queue = [[$root, $rootPath]];

        for ($head = 0; isset($queue[$head]); $head++) {
            [$current, $currentPath] = $queue[$head];
            $result[] = $current;

            if (!$current->isCollection()) {
                continue;
            }

            foreach ($this->backend->list($currentPath) as $child) {
                $childPath = PathNormalizer::normalize($child->path);

                if (isset($visited[$childPath])) {
                    continue;
                }

                $visited[$childPath] = true;
                $resource = $childPath === $child->path ? $child : $child->withPath($childPath);
                $queue[] = [$resource, $childPath];
            }
        }

        return $result;
    }

    /**
     * @return list<DavResource>
     */
    private function children(DavResource $resource): array
    {
        if (!$resource->isCollection()) {
            return [];
        }

        $parentPath = PathNormalizer::normalize($resource->path);
        $children = [];

        foreach ($this->backend->list($parentPath) as $child) {
            $childPath = PathNormalizer::normalize($child->path);
            $children[] = $childPath === $child->path ? $child : $child->withPath($childPath);
        }

        return $children;
    }
}
