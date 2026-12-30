<?php

declare(strict_types=1);

namespace Renesans\Filesystem\Tests;

use DateTimeImmutable;
use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Renesans\Filesystem\Exception\FileNotFoundException;
use Renesans\Filesystem\Exception\InvalidConfigurationException;
use Renesans\Filesystem\Exception\InvalidPathException;
use Renesans\Filesystem\Exception\UnableToReadFileException;
use Renesans\Filesystem\Exception\UnableToWriteFileException;
use Renesans\Filesystem\FileMetadata;
use Renesans\Filesystem\LocalFilesystem;
use Renesans\Filesystem\UrlSigner;
use Renesans\Filesystem\Visibility;
use Renesans\Http\Message\Stream;
use SplFileInfo;

final class LocalFilesystemTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/renesans-fs-' . bin2hex(random_bytes(8));
        mkdir($this->root, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public function testPutGetReadExistsSizeMetadata(): void
    {
        $filesystem = new LocalFilesystem($this->root);
        $filesystem->put('hello.txt', "hello world\n");

        self::assertTrue($filesystem->exists('hello.txt'));
        self::assertFalse($filesystem->missing('hello.txt'));
        self::assertTrue($filesystem->missing('missing.txt'));
        self::assertFalse($filesystem->exists('missing.txt'));
        self::assertSame("hello world\n", $filesystem->get('hello.txt'));
        self::assertSame("hello world\n", (string) $filesystem->read('/hello.txt'));
        self::assertSame(12, $filesystem->size('hello.txt'));
        self::assertGreaterThan(0, $filesystem->lastModified('hello.txt'));
        self::assertSame('text/plain', $filesystem->mimeType('hello.txt'));
        self::assertSame($this->root . '/hello.txt', $filesystem->path('/hello.txt'));
    }

    public function testAtomicWriteOverwritesAndCleansTempFiles(): void
    {
        $filesystem = new LocalFilesystem($this->root);
        $filesystem->put('file.bin', str_repeat('a', 1000));
        $filesystem->put('file.bin', str_repeat('b', 2000));

        self::assertSame(str_repeat('b', 2000), $filesystem->get('file.bin'));
        $entries = scandir($this->root);
        self::assertIsArray($entries);
        self::assertSame(['.', '..', 'file.bin'], $entries);
    }

    public function testStreamsPutFileAndPermissions(): void
    {
        $filesystem = new LocalFilesystem($this->root);

        $filesystem->put('stream.txt', new Stream('streamed content'));
        self::assertSame('streamed content', $filesystem->get('stream.txt'));

        $source = $this->root . '/source.txt';
        file_put_contents($source, 'from source');
        $filesystem->putFile('copied/source.txt', $source);
        self::assertSame('from source', $filesystem->get('copied/source.txt'));

        $filesystem->writeStream('private.txt', new Stream('secret'), ['visibility' => Visibility::Private]);
        clearstatcache();
        self::assertSame(0600, fileperms($this->root . '/private.txt') & 0777);

        $filesystem->put('public.txt', 'public', ['visibility' => 'public']);
        clearstatcache();
        self::assertSame(0644, fileperms($this->root . '/public.txt') & 0777);

        $filesystem->put('custom.txt', 'custom', ['permissions' => 0640]);
        clearstatcache();
        self::assertSame(0640, fileperms($this->root . '/custom.txt') & 0777);
    }

    public function testWriteStreamExclusiveNeverOverwritesExistingFilesOrDirectories(): void
    {
        $filesystem = new LocalFilesystem($this->root);

        self::assertTrue($filesystem->writeStreamExclusive('exclusive.txt', new Stream('first')));
        self::assertFalse($filesystem->writeStreamExclusive('exclusive.txt', new Stream('second')));
        self::assertSame('first', $filesystem->get('exclusive.txt'));

        $filesystem->makeDirectory('exclusive-dir.txt');
        self::assertFalse($filesystem->writeStreamExclusive('exclusive-dir.txt', new Stream('x')));
        self::assertTrue($filesystem->exists('exclusive-dir.txt'));
    }

    public function testDirectoriesAndListing(): void
    {
        $filesystem = new LocalFilesystem($this->root);
        self::assertTrue($filesystem->makeDirectory('docs'));
        self::assertTrue($filesystem->makeDirectory('docs/nested/deeper'));
        $filesystem->put('docs/a.txt', 'aaa');
        $filesystem->put('docs/nested/b.txt', 'bbbb');
        $filesystem->put('root.txt', 'r');

        $top = iterator_to_array($filesystem->listContents());
        self::assertEqualsCanonicalizing(['docs', 'root.txt'], array_map(static fn (FileMetadata $m): string => $m->path, $top));
        $docs = null;
        foreach ($top as $metadata) {
            if ($metadata->path === 'docs') {
                $docs = $metadata;
            }
        }
        self::assertNotNull($docs);
        self::assertTrue($docs->isDirectory);
        self::assertSame(0, $docs->size);

        $nested = iterator_to_array($filesystem->listContents('docs'));
        self::assertEqualsCanonicalizing(['docs/a.txt', 'docs/nested'], array_map(static fn (FileMetadata $m): string => $m->path, $nested));

        $recursive = iterator_to_array($filesystem->listContents('docs', true));
        $paths = array_map(static fn (FileMetadata $m): string => $m->path, $recursive);
        self::assertContains('docs/a.txt', $paths);
        self::assertContains('docs/nested', $paths);
        self::assertContains('docs/nested/b.txt', $paths);
        self::assertContains('docs/nested/deeper', $paths);

        foreach ($recursive as $metadata) {
            if ($metadata->path === 'docs/a.txt') {
                self::assertFalse($metadata->isDirectory);
                self::assertSame(3, $metadata->size);
                self::assertNotNull($metadata->mimeType);
                self::assertNotNull($metadata->visibility);
            }
        }
    }

    public function testCopyMoveAndDelete(): void
    {
        $filesystem = new LocalFilesystem($this->root);
        $filesystem->put('a.txt', 'content');

        $filesystem->copy('a.txt', 'dir/b.txt');
        self::assertSame('content', $filesystem->get('a.txt'));
        self::assertSame('content', $filesystem->get('dir/b.txt'));

        $filesystem->move('dir/b.txt', 'moved/c.txt');
        self::assertFalse($filesystem->exists('dir/b.txt'));
        self::assertSame('content', $filesystem->get('moved/c.txt'));

        self::assertTrue($filesystem->delete('a.txt'));
        self::assertFalse($filesystem->exists('a.txt'));
        self::assertFalse($filesystem->delete('a.txt'));
        self::assertFalse($filesystem->delete(['moved/c.txt', 'missing.txt']));
        self::assertFalse($filesystem->exists('moved/c.txt'));
    }

    public function testDeleteDirectoryRecursiveAndProtection(): void
    {
        $filesystem = new LocalFilesystem($this->root);
        $filesystem->put('docs/a.txt', 'a');
        $filesystem->put('docs/nested/b.txt', 'b');
        $filesystem->makeDirectory('docs/empty');

        self::assertTrue($filesystem->deleteDirectory('docs'));
        self::assertFalse($filesystem->exists('docs'));
        self::assertFalse($filesystem->deleteDirectory('docs'));

        $this->expectException(InvalidPathException::class);
        $filesystem->deleteDirectory('/');
    }

    public function testUrlsAndSignedTemporaryUrls(): void
    {
        $signer = new UrlSigner('secret');
        $filesystem = new LocalFilesystem($this->root, 'https://cdn.example.com/storage', $signer);
        $filesystem->put('folder/a b.txt', 'x');

        self::assertSame('https://cdn.example.com/storage/folder/a%20b.txt', $filesystem->url('folder/a b.txt'));

        $expiresAt = time() + 300;
        $url = $filesystem->temporaryUrl('folder/a b.txt', $expiresAt);
        self::assertStringStartsWith('https://cdn.example.com/storage/folder/a%20b.txt?', $url);
        $query = [];
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        self::assertSame((string) $expiresAt, $query['expires']);
        self::assertIsString($query['signature']);
        self::assertTrue($signer->verify('folder/a b.txt', $query['signature'], $expiresAt, $expiresAt - 1));

        $dateUrl = $filesystem->temporaryUrl('folder/a b.txt', new DateTimeImmutable('+' . '1 hour'));
        self::assertStringContainsString('signature=', $dateUrl);
        self::assertStringStartsWith('https://cdn.example.com/storage/folder/a%20b.txt?', $filesystem->url('folder/a b.txt', 60));

        $withoutBase = new LocalFilesystem($this->root);
        self::assertSame('/folder/a%20b.txt', $withoutBase->url('folder/a b.txt'));
        $this->expectException(InvalidConfigurationException::class);
        $withoutBase->temporaryUrl('folder/a b.txt', $expiresAt);
    }

    public function testPathTraversalAndSymlinkProtection(): void
    {
        $filesystem = new LocalFilesystem($this->root);
        $filesystem->put('safe.txt', 'safe');
        self::assertSame('safe', $filesystem->get('/safe.txt'));

        $outside = sys_get_temp_dir() . '/renesans-outside-' . bin2hex(random_bytes(8));
        mkdir($outside, 0777, true);
        file_put_contents($outside . '/secret.txt', 'secret');
        symlink($outside, $this->root . '/link');

        foreach (['../outside.txt', 'link/secret.txt'] as $path) {
            try {
                $filesystem->get($path);
                self::fail('Expected InvalidPathException for ' . $path);
            } catch (InvalidPathException) {
                self::addToAssertionCount(1);
            }
        }

        $this->expectException(InvalidPathException::class);
        try {
            $filesystem->put('link/new.txt', 'evil');
        } finally {
            $this->removeDirectory($outside);
        }
    }

    public function testListingSkipsEscapingSymlinks(): void
    {
        $filesystem = new LocalFilesystem($this->root);
        $filesystem->put('inside.txt', 'x');
        $outside = sys_get_temp_dir() . '/renesans-outside-' . bin2hex(random_bytes(8));
        mkdir($outside, 0777, true);
        file_put_contents($outside . '/secret.txt', 'secret');
        symlink($outside . '/secret.txt', $this->root . '/link.txt');

        try {
            $paths = array_map(static fn (FileMetadata $m): string => $m->path, iterator_to_array($filesystem->listContents()));
            self::assertSame(['inside.txt'], $paths);
        } finally {
            $this->removeDirectory($outside);
        }
    }

    public function testErrorCases(): void
    {
        $filesystem = new LocalFilesystem($this->root);

        try {
            $filesystem->read('missing.txt');
            self::fail('Expected FileNotFoundException');
        } catch (FileNotFoundException) {
            self::addToAssertionCount(1);
        }

        try {
            $filesystem->get('missing.txt');
            self::fail('Expected FileNotFoundException');
        } catch (FileNotFoundException) {
            self::addToAssertionCount(1);
        }

        try {
            $filesystem->size('missing.txt');
            self::fail('Expected FileNotFoundException');
        } catch (FileNotFoundException) {
            self::addToAssertionCount(1);
        }

        try {
            $filesystem->lastModified('missing.txt');
            self::fail('Expected FileNotFoundException');
        } catch (FileNotFoundException) {
            self::addToAssertionCount(1);
        }

        try {
            $filesystem->mimeType('missing.txt');
            self::fail('Expected FileNotFoundException');
        } catch (FileNotFoundException) {
            self::addToAssertionCount(1);
        }

        try {
            $filesystem->listContents('missing');
            self::fail('Expected FileNotFoundException');
        } catch (FileNotFoundException) {
            self::addToAssertionCount(1);
        }

        try {
            $filesystem->putFile('x.txt', $this->root . '/missing-source.txt');
            self::fail('Expected FileNotFoundException');
        } catch (FileNotFoundException) {
            self::addToAssertionCount(1);
        }

        $filesystem->makeDirectory('dir');
        try {
            $filesystem->get('dir');
            self::fail('Expected UnableToReadFileException');
        } catch (UnableToReadFileException) {
            self::addToAssertionCount(1);
        }

        try {
            $filesystem->put('dir', 'x');
            self::fail('Expected UnableToWriteFileException');
        } catch (UnableToWriteFileException) {
            self::addToAssertionCount(1);
        }

        $this->expectException(InvalidConfigurationException::class);
        new LocalFilesystem($this->root . '/does-not-exist', createRoot: false);
    }

    public function testPermissionsOptionValidation(): void
    {
        $filesystem = new LocalFilesystem($this->root);
        $this->expectException(InvalidConfigurationException::class);
        $filesystem->put('x.txt', 'x', ['permissions' => -1]);
    }

    public function testMimeCacheIsInvalidatedWhenFileChanges(): void
    {
        $filesystem = new LocalFilesystem($this->root);
        $filesystem->put('data.bin', 'plain text content');

        self::assertSame('text/plain', $filesystem->mimeType('data.bin'));
        $listed = iterator_to_array($filesystem->listContents());
        self::assertCount(1, $listed);
        self::assertSame('text/plain', $listed[0]->mimeType);

        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', true);
        $filesystem->put('data.bin', $png);

        self::assertSame('image/png', $filesystem->mimeType('data.bin'));
        $listed = iterator_to_array($filesystem->listContents());
        self::assertCount(1, $listed);
        self::assertSame('image/png', $listed[0]->mimeType);
    }

    public function testDanglingSymlinkExistsIsFalseAndReadThrowsNotFound(): void
    {
        $filesystem = new LocalFilesystem($this->root);
        symlink($this->root . '/missing-target.txt', $this->root . '/dangling.txt');

        self::assertFalse($filesystem->exists('dangling.txt'));

        $this->expectException(FileNotFoundException::class);
        $filesystem->read('dangling.txt');
    }

    public function testPutThroughSymlinkedParentInsideRootIsAllowed(): void
    {
        $filesystem = new LocalFilesystem($this->root);
        $filesystem->makeDirectory('inside');
        symlink($this->root . '/inside', $this->root . '/inside-link');

        $filesystem->put('inside-link/file.txt', 'ok');
        self::assertSame('ok', $filesystem->get('inside/file.txt'));
    }

    private function removeDirectory(string $directory): void
    {
        if (is_link($directory)) {
            unlink($directory);

            return;
        }

        if (!is_dir($directory)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $item) {
            if (!$item instanceof SplFileInfo) {
                continue;
            }
            if ($item->isLink() || !$item->isDir()) {
                @unlink($item->getPathname());
            } else {
                @rmdir($item->getPathname());
            }
        }

        @rmdir($directory);
    }
}
