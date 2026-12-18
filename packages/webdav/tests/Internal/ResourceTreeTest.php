<?php

declare(strict_types=1);

namespace Renesans\WebDav\Tests\Internal;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\WebDav\DavResource;
use Renesans\WebDav\Internal\ResourceTree;
use Renesans\WebDav\Lock;
use Renesans\WebDav\ResourceType;
use Renesans\WebDav\Tests\Support\InMemoryDavBackend;
use Renesans\WebDav\Tests\Support\TestTreeBackend;

final class ResourceTreeTest extends TestCase
{
    #[Test]
    public function collectAllTraversesLargeTreeBreadthFirstWithoutDuplicates(): void
    {
        $backend = new InMemoryDavBackend();
        $backend->seedCollection('/big');

        for ($i = 0; $i < 125; $i++) {
            $backend->seedFile('/big/d' . ($i % 5) . '/file-' . $i . '.txt', 'x');
        }

        $tree = new ResourceTree($backend);
        $all = $tree->collectAll('/', null);
        $paths = \array_map(static fn (DavResource $resource): string => $resource->path, $all);

        $this->assertCount(132, $all);
        $this->assertCount(132, \array_unique($paths));
        $this->assertContains('/', $paths);
        $this->assertContains('/big/d4/file-124.txt', $paths);

        $root = $backend->stat('/big');
        $this->assertNotNull($root);
        $this->assertSame([$root], $tree->collectForPropfind('/big', $root, Lock::DEPTH_ZERO));
        $this->assertCount(6, $tree->collectForPropfind('/big', $root, 1));
        $this->assertCount(131, $tree->collectForPropfind('/big', $root, Lock::DEPTH_INFINITY));
    }

    #[Test]
    public function collectAllProtectsAgainstCyclesAndReusesRootWithoutStat(): void
    {
        $backend = new TestTreeBackend();
        $root = new DavResource('/', ResourceType::Collection);
        $child = new DavResource('/a', ResourceType::Collection);
        $backend->add($root, [$child, $child]);
        $backend->add($child, [$root, $child]);

        $tree = new ResourceTree($backend);
        $result = $tree->collectAll('/', $root);

        $this->assertSame($root, $result[0]);
        $this->assertCount(2, $result);
        $this->assertSame(['/', '/a'], \array_map(static fn (DavResource $r): string => $r->path, $result));
        $this->assertSame(0, $backend->statCalls);
        $this->assertSame(2, $backend->listCalls);
    }

    #[Test]
    public function collectAllNormalizesChildPathsOnceAndReusesNormalizedResource(): void
    {
        $backend = new TestTreeBackend();
        $root = new DavResource('/', ResourceType::Collection);
        $nested = new DavResource('/a/./b', ResourceType::File, 1);
        $alreadyNormalized = new DavResource('/ok.txt', ResourceType::File, 1);
        $backend->add($root, [$nested, $alreadyNormalized]);
        $backend->add(new DavResource('/a/b', ResourceType::File, 1));

        $tree = new ResourceTree($backend);
        $result = $tree->collectAll('/', $root);

        $this->assertSame(['/', '/a/b', '/ok.txt'], \array_map(
            static fn (DavResource $r): string => $r->path,
            $result,
        ));
        $this->assertSame($alreadyNormalized, $result[2]);
    }
}
