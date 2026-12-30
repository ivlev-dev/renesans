<?php

declare(strict_types=1);

namespace Renesans\WebDav\Tests;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Http\Message\ServerRequest;
use Renesans\Http\Message\StreamFactory;
use Renesans\Http\Message\Uri;
use Renesans\WebDav\DavServer;
use Renesans\WebDav\Exceptions\AccessDeniedException;
use Renesans\WebDav\Exceptions\ConflictException;
use Renesans\WebDav\Exceptions\NotFoundException;
use Renesans\WebDav\LocalDavBackend;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class LocalDavBackendTest extends TestCase
{
    private string $root;

    private LocalDavBackend $backend;

    private StreamFactory $streams;

    protected function setUp(): void
    {
        $this->root = \sys_get_temp_dir() . '/renesans-webdav-local-' . \bin2hex(\random_bytes(8));
        $this->backend = new LocalDavBackend($this->root);
        $this->streams = new StreamFactory();
    }

    protected function tearDown(): void
    {
        if (\is_dir($this->root)) {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST,
            );

            foreach ($iterator as $item) {
                if (!$item instanceof SplFileInfo) {
                    continue;
                }

                if ($item->isLink() || !$item->isDir()) {
                    @\unlink($item->getPathname());
                    continue;
                }

                @\rmdir($item->getPathname());
            }

            @\rmdir($this->root);
        }
    }

    #[Test]
    public function writeReadStatListAndDelete(): void
    {
        $this->backend->write('/hello.txt', $this->streams->createStream('hello'));
        $this->backend->createCollection('/folder');
        $this->backend->write('/folder/child.txt', $this->streams->createStream('child'));

        $stat = $this->backend->stat('/hello.txt');
        $this->assertNotNull($stat);
        $this->assertSame(5, $stat->contentLength);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', (string) $stat->etag);
        $this->assertSame($stat->etag, $this->backend->stat('/hello.txt')?->etag);
        $this->assertSame('hello', (string) $this->backend->read('/hello.txt'));

        $root = $this->backend->list('/');
        $this->assertSame(['/folder', '/hello.txt'], \array_map(
            static fn ($resource): string => $resource->path,
            $root,
        ));
        $this->assertSame(['/folder/child.txt'], \array_map(
            static fn ($resource): string => $resource->path,
            $this->backend->list('/folder'),
        ));

        $this->backend->delete('/folder');
        $this->assertNull($this->backend->stat('/folder'));
        $this->assertNotNull($this->backend->stat('/hello.txt'));
    }

    #[Test]
    public function writeOverExistingFileReplacesAtomically(): void
    {
        $this->backend->write('/file.txt', $this->streams->createStream('old'));
        $this->backend->write('/file.txt', $this->streams->createStream('new'));

        $this->assertSame('new', (string) $this->backend->read('/file.txt'));
        $this->assertSame(['/file.txt'], $this->rootEntries());
    }

    #[Test]
    public function replaceFileOverwritesDestinationWithoutTemporaryLeftovers(): void
    {
        $this->backend->write('/source.txt', $this->streams->createStream('new'));
        $this->backend->write('/dest.txt', $this->streams->createStream('old'));

        $this->backend->replace('/source.txt', '/dest.txt');

        $this->assertNull($this->backend->stat('/source.txt'));
        $this->assertSame('new', (string) $this->backend->read('/dest.txt'));
        $this->assertSame(['/dest.txt'], $this->rootEntries());
    }

    #[Test]
    public function replaceCollectionOverExistingNonEmptyCollection(): void
    {
        $this->backend->createCollection('/source');
        $this->backend->write('/source/a.txt', $this->streams->createStream('a'));
        $this->backend->createCollection('/dest');
        $this->backend->write('/dest/old.txt', $this->streams->createStream('old'));
        $this->backend->createCollection('/dest/nested');
        $this->backend->write('/dest/nested/x.txt', $this->streams->createStream('x'));

        $this->backend->replace('/source', '/dest');

        $this->assertNull($this->backend->stat('/source'));
        $this->assertNotNull($this->backend->stat('/dest'));
        $this->assertNull($this->backend->stat('/dest/old.txt'));
        $this->assertNull($this->backend->stat('/dest/nested'));
        $this->assertSame('a', (string) $this->backend->read('/dest/a.txt'));
        $this->assertSame(['/dest'], $this->rootEntries());
    }

    #[Test]
    public function replaceFailureKeepsDestination(): void
    {
        $this->backend->write('/dest.txt', $this->streams->createStream('old'));

        try {
            $this->backend->replace('/missing.txt', '/dest.txt');
            $this->fail('Expected NotFoundException');
        } catch (NotFoundException) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame('old', (string) $this->backend->read('/dest.txt'));
    }

    #[Test]
    public function replaceRejectsDescendantPaths(): void
    {
        $this->backend->createCollection('/dir');
        $this->backend->write('/dir/file.txt', $this->streams->createStream('data'));

        $this->expectException(ConflictException::class);
        $this->backend->replace('/dir', '/dir/file.txt');
    }

    #[Test]
    public function copyAndMovePreserveContentAndMetadata(): void
    {
        $this->backend->createCollection('/dir');
        $this->backend->write('/dir/a.txt', $this->streams->createStream('a'));

        $this->backend->copy('/dir', '/copy');
        $this->assertSame('a', (string) $this->backend->read('/copy/a.txt'));
        $this->assertSame('a', (string) $this->backend->read('/dir/a.txt'));

        $this->backend->move('/copy', '/moved');
        $this->assertNull($this->backend->stat('/copy'));
        $this->assertSame('a', (string) $this->backend->read('/moved/a.txt'));
    }

    #[Test]
    public function serverCopyAndMoveOverwriteUseLocalReplace(): void
    {
        $server = new DavServer($this->backend);
        $server->handle(new ServerRequest('PUT', new Uri('/source.txt'), ['Host' => 'localhost'], 'new'));
        $server->handle(new ServerRequest('PUT', new Uri('/dest.txt'), ['Host' => 'localhost'], 'old'));

        $copy = $server->handle(new ServerRequest(
            'COPY',
            new Uri('/source.txt'),
            ['Host' => 'localhost', 'Destination' => '/dest.txt'],
        ));
        $this->assertSame(204, $copy->getStatusCode());
        $this->assertSame('new', (string) $this->backend->read('/dest.txt'));

        $server->handle(new ServerRequest('PUT', new Uri('/source.txt'), ['Host' => 'localhost'], 'other'));
        $move = $server->handle(new ServerRequest(
            'MOVE',
            new Uri('/source.txt'),
            ['Host' => 'localhost', 'Destination' => '/dest.txt'],
        ));
        $this->assertSame(204, $move->getStatusCode());
        $this->assertNull($this->backend->stat('/source.txt'));
        $this->assertSame('other', (string) $this->backend->read('/dest.txt'));
    }

    #[Test]
    public function symlinkEscapeIsRejected(): void
    {
        $outside = \sys_get_temp_dir() . '/renesans-webdav-outside-' . \bin2hex(\random_bytes(8));
        $created = \mkdir($outside, 0700, true);
        $this->assertTrue($created);
        \symlink($outside, $this->root . '/escape');

        try {
            $this->expectException(AccessDeniedException::class);
            $this->backend->write('/escape/file.txt', $this->streams->createStream('x'));
        } finally {
            @\unlink($this->root . '/escape');
            @\rmdir($outside);
        }
    }

    /**
     * @return list<string>
     */
    private function rootEntries(): array
    {
        $entries = \array_map(
            static fn ($resource): string => $resource->path,
            $this->backend->list('/'),
        );
        \sort($entries);

        return $entries;
    }
}
