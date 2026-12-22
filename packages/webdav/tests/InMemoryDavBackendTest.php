<?php

declare(strict_types=1);

namespace Renesans\WebDav\Tests;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Http\Message\StreamFactory;
use Renesans\WebDav\Exceptions\ConflictException;
use Renesans\WebDav\Exceptions\NotFoundException;
use Renesans\WebDav\Exceptions\UnsupportedMediaTypeException;
use Renesans\WebDav\ResourceType;
use Renesans\WebDav\Tests\Support\InMemoryDavBackend;

final class InMemoryDavBackendTest extends TestCase
{
    private InMemoryDavBackend $backend;
    private StreamFactory $streams;

    protected function setUp(): void
    {
        $this->backend = new InMemoryDavBackend();
        $this->streams = new StreamFactory();
    }

    #[Test]
    public function rootCollectionExistsByDefault(): void
    {
        $root = $this->backend->stat('/');

        $this->assertNotNull($root);
        $this->assertSame('/', $root->path);
        $this->assertTrue($root->isCollection());
        $this->assertSame(ResourceType::Collection, $root->type);
        $this->assertNull($root->contentLength);
        $this->assertNull($root->etag);
        $this->assertSame('', $root->displayName);
        $this->assertSame([], $this->backend->list('/'));
    }

    #[Test]
    public function statReturnsNullForMissingResource(): void
    {
        $this->assertNull($this->backend->stat('/missing'));
    }

    #[Test]
    public function writeCreatesAndOverwritesFileWithMetadata(): void
    {
        $this->backend->write('/file.txt', $this->streams->createStream('hello'));

        $stat = $this->backend->stat('/file.txt');
        $this->assertNotNull($stat);
        $this->assertSame(ResourceType::File, $stat->type);
        $this->assertFalse($stat->isCollection());
        $this->assertSame(5, $stat->contentLength);
        $this->assertSame('application/octet-stream', $stat->contentType);
        $this->assertSame(\md5('hello'), $stat->etag);
        $this->assertInstanceOf(DateTimeImmutable::class, $stat->lastModified);
        $this->assertSame('file.txt', $stat->displayName);
        $this->assertSame('hello', (string) $this->backend->read('/file.txt'));

        $this->backend->write('/file.txt', $this->streams->createStream('updated'));
        $updated = $this->backend->stat('/file.txt');
        $this->assertNotNull($updated);
        $this->assertSame(7, $updated->contentLength);
        $this->assertSame(\md5('updated'), $updated->etag);
        $this->assertSame('updated', (string) $this->backend->read('/file.txt'));
    }

    #[Test]
    public function writeWithoutParentCollectionIsConflict(): void
    {
        $this->expectException(ConflictException::class);
        $this->backend->write('/missing/file.txt', $this->streams->createStream('x'));
    }

    #[Test]
    public function writeOverCollectionIsConflict(): void
    {
        $this->backend->createCollection('/dir');

        $this->expectException(ConflictException::class);
        $this->backend->write('/dir', $this->streams->createStream('x'));
    }

    #[Test]
    public function writeToRootIsConflict(): void
    {
        $this->expectException(ConflictException::class);
        $this->backend->write('/', $this->streams->createStream('x'));
    }

    #[Test]
    public function createCollectionAndListReturnsDirectChildrenOnly(): void
    {
        $this->backend->createCollection('/dir');
        $this->backend->createCollection('/dir/sub');
        $this->backend->write('/dir/a.txt', $this->streams->createStream('a'));
        $this->backend->write('/dir/sub/b.txt', $this->streams->createStream('b'));

        $children = $this->backend->list('/dir');
        $this->assertCount(2, $children);
        $this->assertSame(['/dir/a.txt', '/dir/sub'], \array_map(
            static fn ($resource): string => $resource->path,
            $children,
        ));
        $this->assertSame(ResourceType::File, $children[0]->type);
        $this->assertSame(ResourceType::Collection, $children[1]->type);
        $this->assertSame('sub', $children[1]->displayName);

        $rootChildren = $this->backend->list('/');
        $this->assertCount(1, $rootChildren);
        $this->assertSame('/dir', $rootChildren[0]->path);
    }

    #[Test]
    public function listMissingOrFileThrows(): void
    {
        try {
            $this->backend->list('/missing');
            $this->fail('Expected NotFoundException');
        } catch (NotFoundException) {
            $this->addToAssertionCount(1);
        }

        $this->backend->write('/file.txt', $this->streams->createStream('x'));
        $this->expectException(ConflictException::class);
        $this->backend->list('/file.txt');
    }

    #[Test]
    public function createCollectionConflictsAndMissingParent(): void
    {
        $this->backend->createCollection('/dir');

        try {
            $this->backend->createCollection('/dir');
            $this->fail('Expected ConflictException');
        } catch (ConflictException) {
            $this->addToAssertionCount(1);
        }

        $this->backend->write('/file.txt', $this->streams->createStream('x'));

        try {
            $this->backend->createCollection('/file.txt');
            $this->fail('Expected ConflictException');
        } catch (ConflictException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(ConflictException::class);
        $this->backend->createCollection('/missing/child');
    }

    #[Test]
    public function readMissingOrCollectionThrows(): void
    {
        try {
            $this->backend->read('/missing');
            $this->fail('Expected NotFoundException');
        } catch (NotFoundException) {
            $this->addToAssertionCount(1);
        }

        $this->backend->createCollection('/dir');
        $this->expectException(UnsupportedMediaTypeException::class);
        $this->backend->read('/dir');
    }

    #[Test]
    public function deleteRemovesFileAndCollectionRecursively(): void
    {
        $this->backend->write('/file.txt', $this->streams->createStream('x'));
        $this->backend->delete('/file.txt');
        $this->assertNull($this->backend->stat('/file.txt'));

        $this->backend->createCollection('/dir');
        $this->backend->createCollection('/dir/sub');
        $this->backend->write('/dir/a.txt', $this->streams->createStream('a'));
        $this->backend->write('/dir/sub/b.txt', $this->streams->createStream('b'));
        $this->backend->write('/other.txt', $this->streams->createStream('o'));

        $this->backend->delete('/dir');

        $this->assertNull($this->backend->stat('/dir'));
        $this->assertNull($this->backend->stat('/dir/sub'));
        $this->assertNull($this->backend->stat('/dir/a.txt'));
        $this->assertNull($this->backend->stat('/dir/sub/b.txt'));
        $this->assertNotNull($this->backend->stat('/other.txt'));
    }

    #[Test]
    public function deleteMissingOrRootThrows(): void
    {
        try {
            $this->backend->delete('/missing');
            $this->fail('Expected NotFoundException');
        } catch (NotFoundException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(ConflictException::class);
        $this->backend->delete('/');
    }

    #[Test]
    public function copyFileCopiesContentAndMetadata(): void
    {
        $this->backend->seedFile('/source.txt', 'content', 1234);
        $this->backend->copy('/source.txt', '/copy.txt');

        $source = $this->backend->stat('/source.txt');
        $copy = $this->backend->stat('/copy.txt');
        $this->assertNotNull($source);
        $this->assertNotNull($copy);
        $this->assertSame(\md5('content'), $copy->etag);
        $this->assertSame($source->contentLength, $copy->contentLength);
        $this->assertSame('content', (string) $this->backend->read('/copy.txt'));
        $this->assertNotNull($source->lastModified);
        $this->assertNotNull($copy->lastModified);
        $this->assertSame($source->lastModified->getTimestamp(), $copy->lastModified->getTimestamp());
    }

    #[Test]
    public function copyCollectionShallowCopiesOnlyCollection(): void
    {
        $this->backend->seedCollection('/src');
        $this->backend->seedCollection('/src/sub');
        $this->backend->seedFile('/src/a.txt', 'a');

        $this->backend->copy('/src', '/dst', false);

        $dst = $this->backend->stat('/dst');
        $this->assertNotNull($dst);
        $this->assertTrue($dst->isCollection());
        $this->assertSame([], $this->backend->list('/dst'));
        $this->assertNull($this->backend->stat('/dst/sub'));
        $this->assertNull($this->backend->stat('/dst/a.txt'));
    }

    #[Test]
    public function copyCollectionDeepCopiesSubtree(): void
    {
        $this->backend->seedCollection('/src');
        $this->backend->seedCollection('/src/sub');
        $this->backend->seedFile('/src/a.txt', 'a');
        $this->backend->seedFile('/src/sub/b.txt', 'b');

        $this->backend->copy('/src', '/dst', true);

        $this->assertNotNull($this->backend->stat('/dst'));
        $this->assertNotNull($this->backend->stat('/dst/sub'));
        $this->assertSame('a', (string) $this->backend->read('/dst/a.txt'));
        $this->assertSame('b', (string) $this->backend->read('/dst/sub/b.txt'));
        $this->assertSame('a', (string) $this->backend->read('/src/a.txt'));
    }

    #[Test]
    public function copyErrors(): void
    {
        $this->backend->seedCollection('/src');
        $this->backend->seedFile('/src/a.txt', 'a');
        $this->backend->seedFile('/existing.txt', 'e');

        try {
            $this->backend->copy('/missing', '/dst');
            $this->fail('Expected NotFoundException');
        } catch (NotFoundException) {
            $this->addToAssertionCount(1);
        }

        try {
            $this->backend->copy('/src/a.txt', '/existing.txt');
            $this->fail('Expected ConflictException');
        } catch (ConflictException) {
            $this->addToAssertionCount(1);
        }

        try {
            $this->backend->copy('/src/a.txt', '/src/a.txt');
            $this->fail('Expected ConflictException');
        } catch (ConflictException) {
            $this->addToAssertionCount(1);
        }

        try {
            $this->backend->copy('/src', '/src/child');
            $this->fail('Expected ConflictException');
        } catch (ConflictException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(ConflictException::class);
        $this->backend->copy('/src/a.txt', '/missing/a.txt');
    }

    #[Test]
    public function moveFileAndCollection(): void
    {
        $this->backend->seedFile('/file.txt', 'data');
        $this->backend->move('/file.txt', '/moved.txt');
        $this->assertNull($this->backend->stat('/file.txt'));
        $this->assertSame('data', (string) $this->backend->read('/moved.txt'));

        $this->backend->seedCollection('/dir');
        $this->backend->seedCollection('/dir/sub');
        $this->backend->seedFile('/dir/sub/a.txt', 'a');

        $this->backend->move('/dir', '/newdir');

        $this->assertNull($this->backend->stat('/dir'));
        $this->assertNull($this->backend->stat('/dir/sub'));
        $this->assertNotNull($this->backend->stat('/newdir'));
        $this->assertNotNull($this->backend->stat('/newdir/sub'));
        $this->assertSame('a', (string) $this->backend->read('/newdir/sub/a.txt'));
    }

    #[Test]
    public function moveErrors(): void
    {
        $this->backend->seedFile('/a.txt', 'a');
        $this->backend->seedFile('/b.txt', 'b');
        $this->backend->seedCollection('/dir');
        $this->backend->seedFile('/dir/child.txt', 'c');

        try {
            $this->backend->move('/missing', '/x');
            $this->fail('Expected NotFoundException');
        } catch (NotFoundException) {
            $this->addToAssertionCount(1);
        }

        try {
            $this->backend->move('/a.txt', '/b.txt');
            $this->fail('Expected ConflictException');
        } catch (ConflictException) {
            $this->addToAssertionCount(1);
        }

        try {
            $this->backend->move('/a.txt', '/a.txt');
            $this->fail('Expected ConflictException');
        } catch (ConflictException) {
            $this->addToAssertionCount(1);
        }

        try {
            $this->backend->move('/dir', '/dir/sub');
            $this->fail('Expected ConflictException');
        } catch (ConflictException) {
            $this->addToAssertionCount(1);
        }

        try {
            $this->backend->move('/a.txt', '/missing/a.txt');
            $this->fail('Expected ConflictException');
        } catch (ConflictException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(ConflictException::class);
        $this->backend->move('/', '/new');
    }

    #[Test]
    public function seedHelpersCreateParentsAndRejectConflicts(): void
    {
        $this->backend->seedCollection('/a/b/c');
        $this->assertNotNull($this->backend->stat('/a'));
        $this->assertNotNull($this->backend->stat('/a/b'));
        $this->assertNotNull($this->backend->stat('/a/b/c'));

        $this->backend->seedFile('/a/b/file.txt', 'abc', 500);
        $stat = $this->backend->stat('/a/b/file.txt');
        $this->assertNotNull($stat);
        $this->assertNotNull($stat->lastModified);
        $this->assertSame(500, $stat->lastModified->getTimestamp());

        $this->backend->seedCollection('/a/b/c');
        $this->expectException(ConflictException::class);
        $this->backend->seedFile('/a/b/c', 'x');
    }

    #[Test]
    public function pathsAreNormalizedBeforeOperations(): void
    {
        $this->backend->seedCollection('/dir');
        $this->backend->write('/dir//file.txt', $this->streams->createStream('x'));
        $this->assertNotNull($this->backend->stat('/dir/file.txt'));
        $this->assertSame('x', (string) $this->backend->read('//dir/./file.txt'));
    }
}
