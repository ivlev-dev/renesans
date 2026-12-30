<?php

declare(strict_types=1);

namespace Renesans\Filesystem\Tests;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Renesans\Filesystem\Exception\InvalidConfigurationException;
use Renesans\Filesystem\Exception\InvalidPathException;
use Renesans\Filesystem\Exception\InvalidUploadException;
use Renesans\Filesystem\Exception\UploadTooLargeException;
use Renesans\Filesystem\LocalFilesystem;
use Renesans\Filesystem\Tests\Support\NonSeekableStream;
use Renesans\Filesystem\Tests\Support\SeekableUnknownSizeStream;
use Renesans\Filesystem\Upload\StoredFile;
use Renesans\Filesystem\Upload\UploadManager;
use Renesans\Filesystem\Upload\UploadOptions;
use Renesans\Filesystem\Visibility;
use Renesans\Http\Message\Stream;
use Renesans\Http\Message\UploadedFile;
use SplFileInfo;

final class UploadManagerTest extends TestCase
{
    private string $root;

    private LocalFilesystem $filesystem;

    private UploadManager $manager;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/renesans-upload-' . bin2hex(random_bytes(8));
        mkdir($this->root, 0777, true);
        $this->filesystem = new LocalFilesystem($this->root);
        $this->manager = new UploadManager($this->filesystem);
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->root)) {
            return;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            if (!$item instanceof SplFileInfo) {
                continue;
            }
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($this->root);
    }

    public function testStoresValidTextUploadWithRandomName(): void
    {
        $file = $this->uploaded('hello world', 'Photo.TXT');

        $stored = $this->manager->store($file, 'uploads', null, ['allowedExtensions' => ['txt'], 'allowedMimeTypes' => ['text/plain']]);

        self::assertStringStartsWith('uploads/', $stored->path);
        self::assertMatchesRegularExpression('~^uploads/[0-9a-f]{32}\.txt$~', $stored->path);
        self::assertSame('Photo.txt', $stored->originalName);
        self::assertSame(11, $stored->size);
        self::assertSame('text/plain', $stored->mimeType);
        self::assertSame('/' . $stored->path, $stored->url);
        self::assertSame('hello world', $this->filesystem->get($stored->path));
    }

    public function testStoresPngWithMimeWildcard(): void
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', true);
        $stored = $this->manager->store(
            $this->uploaded($png, 'image.png', UPLOAD_ERR_OK, 'image/png'),
            'images',
            null,
            new UploadOptions(allowedMimeTypes: ['image/*'], allowedExtensions: ['png']),
        );

        self::assertSame('image/png', $stored->mimeType);
        self::assertStringEndsWith('.png', $stored->path);
        self::assertSame($png, $this->filesystem->get($stored->path));
    }

    public function testPreserveOriginalNameAndCollisionHandling(): void
    {
        $options = new UploadOptions(randomName: false, preserveOriginalName: true);
        $first = $this->manager->store($this->uploaded('one', 'report.txt'), 'docs', null, $options);
        $second = $this->manager->store($this->uploaded('two', 'report.txt'), 'docs', null, $options);
        $third = $this->manager->store($this->uploaded('three', 'report.txt'), 'docs', null, $options);

        self::assertSame('docs/report.txt', $first->path);
        self::assertSame('docs/report-1.txt', $second->path);
        self::assertSame('docs/report-2.txt', $third->path);
        self::assertSame('one', $this->filesystem->get($first->path));
        self::assertSame('two', $this->filesystem->get($second->path));
        self::assertSame('three', $this->filesystem->get($third->path));
    }

    public function testCollisionHandlingReusesFirstFreeSuffixAndSkipsDirectories(): void
    {
        $options = new UploadOptions(randomName: false, preserveOriginalName: true);
        $this->filesystem->put('docs/report.txt', 'base');
        $this->filesystem->put('docs/report-1.txt', 'one');
        $this->filesystem->put('docs/report-3.txt', 'three');

        $gap = $this->manager->store($this->uploaded('two', 'report.txt'), 'docs', null, $options);
        self::assertSame('docs/report-2.txt', $gap->path);
        self::assertSame('two', $this->filesystem->get('docs/report-2.txt'));

        $next = $this->manager->store($this->uploaded('four', 'report.txt'), 'docs', null, $options);
        self::assertSame('docs/report-4.txt', $next->path);

        $this->filesystem->makeDirectory('other/file.txt');
        $this->filesystem->makeDirectory('other/file-1.txt');

        $afterDirectories = $this->manager->store($this->uploaded('data', 'file.txt'), 'other', null, $options);
        self::assertSame('other/file-2.txt', $afterDirectories->path);
    }

    public function testStoresLargeNonSeekableStreamAcrossMultipleChunks(): void
    {
        $content = str_repeat('0123456789abcdef', 15000);
        $file = new UploadedFile(new NonSeekableStream($content), strlen($content), UPLOAD_ERR_OK, 'large.txt', 'text/plain');

        $stored = $this->manager->store(
            $file,
            'uploads',
            'large.txt',
            new UploadOptions(allowedExtensions: ['txt'], allowedMimeTypes: ['text/plain'], maxSize: 500000),
        );

        self::assertSame(strlen($content), $stored->size);
        self::assertSame($content, $this->filesystem->get('uploads/large.txt'));
    }

    public function testSanitizesTraversalAndDoubleExtensions(): void
    {
        $stored = $this->manager->store(
            $this->uploaded('jpeg-data', '../../evil.php.jpg'),
            'uploads',
            null,
            new UploadOptions(allowedExtensions: ['jpg'], randomName: false),
        );
        self::assertSame('uploads/evil_php.jpg', $stored->path);
        self::assertStringNotContainsString('..', $stored->path);

        $explicit = $this->manager->store(
            $this->uploaded('text', 'ignored.txt'),
            'uploads',
            '..\\..\\notes.txt',
            new UploadOptions(),
        );
        self::assertSame('uploads/notes.txt', $explicit->path);
    }

    public function testRejectsDisallowedExtension(): void
    {
        $this->expectException(InvalidUploadException::class);
        $this->manager->store(
            $this->uploaded('<?php echo 1;', 'shell.php'),
            'uploads',
            null,
            new UploadOptions(deniedExtensions: ['php']),
        );
    }

    public function testRejectsExtensionNotInAllowlist(): void
    {
        $this->expectException(InvalidUploadException::class);
        $this->manager->store(
            $this->uploaded('hello', 'file.txt'),
            'uploads',
            null,
            new UploadOptions(allowedExtensions: ['jpg', 'png']),
        );
    }

    public function testRejectsMismatchedMimeTypeUsingDetectedContent(): void
    {
        $file = $this->uploaded('plain text', 'fake.png', UPLOAD_ERR_OK, 'image/png');
        $this->expectException(InvalidUploadException::class);
        $this->manager->store(
            $file,
            'uploads',
            null,
            new UploadOptions(allowedExtensions: ['png'], allowedMimeTypes: ['image/png']),
        );
    }

    public function testRejectsDeniedMimeType(): void
    {
        $this->expectException(InvalidUploadException::class);
        $this->manager->store(
            $this->uploaded('hello', 'file.txt'),
            'uploads',
            null,
            new UploadOptions(deniedMimeTypes: ['text/plain']),
        );
    }

    public function testRejectsTooLargeUpload(): void
    {
        $this->expectException(UploadTooLargeException::class);
        $this->manager->store(
            $this->uploaded('hello', 'file.txt'),
            'uploads',
            null,
            new UploadOptions(maxSize: 4),
        );
    }

    public function testRejectsNonSeekableStreamExceedingLimit(): void
    {
        $stream = new NonSeekableStream(str_repeat('x', 20));
        $file = new UploadedFile($stream, 1, UPLOAD_ERR_OK, 'file.txt', 'text/plain');

        $this->expectException(UploadTooLargeException::class);
        $this->manager->store($file, 'uploads', null, new UploadOptions(maxSize: 5));
    }

    public function testSeekableStreamWithUnknownSizeEnforcesMaxSize(): void
    {
        $file = new UploadedFile(
            new SeekableUnknownSizeStream(str_repeat('x', 20)),
            0,
            UPLOAD_ERR_OK,
            'file.txt',
            'text/plain',
        );

        try {
            $this->manager->store($file, 'uploads', null, new UploadOptions(maxSize: 5));
            self::fail('Expected UploadTooLargeException');
        } catch (UploadTooLargeException) {
            self::addToAssertionCount(1);
        }

        $content = '0123456789';
        $allowed = new UploadedFile(
            new SeekableUnknownSizeStream($content),
            0,
            UPLOAD_ERR_OK,
            'file.txt',
            'text/plain',
        );
        $stored = $this->manager->store($allowed, 'uploads', 'known-size.txt', new UploadOptions(maxSize: 10));

        self::assertSame(10, $stored->size);
        self::assertSame($content, $this->filesystem->get('uploads/known-size.txt'));
    }

    public function testStoresNonSeekableStream(): void
    {
        $content = str_repeat('streamed ', 100);
        $file = new UploadedFile(new NonSeekableStream($content), strlen($content), UPLOAD_ERR_OK, 'stream.txt', 'text/plain');

        $stored = $this->manager->store($file, 'uploads', null, new UploadOptions());

        self::assertSame($content, $this->filesystem->get($stored->path));
        self::assertSame('text/plain', $stored->mimeType);
    }

    public function testStoresNonSeekableStreamBeyondMemoryBufferUsingTempResource(): void
    {
        $content = str_repeat('0123456789abcdef', 140000);
        $file = new UploadedFile(new NonSeekableStream($content), strlen($content), UPLOAD_ERR_OK, 'big.txt', 'text/plain');

        $stored = $this->manager->store(
            $file,
            'uploads',
            'big.txt',
            new UploadOptions(allowedExtensions: ['txt'], allowedMimeTypes: ['text/plain']),
        );

        self::assertSame(strlen($content), $stored->size);
        self::assertSame(hash('sha256', $content), hash('sha256', $this->filesystem->get($stored->path)));
    }

    public function testNonSeekableTemporaryStreamIsClosedOnSuccessAndFailure(): void
    {
        $content = str_repeat('0123456789abcdef', 140000);
        $baseline = count(get_resources('stream'));

        $first = new UploadedFile(
            new NonSeekableStream($content),
            strlen($content),
            UPLOAD_ERR_OK,
            'big.txt',
            'text/plain',
        );
        $stored = $this->manager->store(
            $first,
            'uploads',
            'closed-after-success.txt',
            new UploadOptions(allowedExtensions: ['txt'], allowedMimeTypes: ['text/plain']),
        );

        self::assertSame(strlen($content), $stored->size);
        self::assertSame($baseline, count(get_resources('stream')));

        $second = new UploadedFile(
            new NonSeekableStream($content),
            strlen($content),
            UPLOAD_ERR_OK,
            'big.bin',
            'text/plain',
        );

        try {
            $this->manager->store(
                $second,
                'uploads',
                'closed-after-failure.bin',
                new UploadOptions(allowedMimeTypes: ['image/png']),
            );
            self::fail('Expected InvalidUploadException');
        } catch (InvalidUploadException) {
            self::addToAssertionCount(1);
        }

        self::assertSame($baseline, count(get_resources('stream')));
    }

    public function testUploadErrorStatusesAreMapped(): void
    {
        foreach ([UPLOAD_ERR_PARTIAL, UPLOAD_ERR_NO_FILE, UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE, UPLOAD_ERR_EXTENSION] as $status) {
            try {
                $this->manager->store(
                    new UploadedFile(new Stream(''), 0, $status, 'file.txt', 'text/plain'),
                    'uploads',
                );
                self::fail('Expected InvalidUploadException for status ' . $status);
            } catch (InvalidUploadException) {
                self::addToAssertionCount(1);
            }
        }

        foreach ([UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE] as $status) {
            try {
                $this->manager->store(
                    new UploadedFile(new Stream(''), 0, $status, 'file.txt', 'text/plain'),
                    'uploads',
                );
                self::fail('Expected UploadTooLargeException for status ' . $status);
            } catch (UploadTooLargeException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testArrayOptionsAndPutOptions(): void
    {
        $stored = $this->manager->store(
            $this->uploaded('secret text', 'secret.txt'),
            'private',
            'secret.txt',
            [
                'allowedExtensions' => ['txt'],
                'allowedMimeTypes' => ['text/plain'],
                'visibility' => 'private',
                'putOptions' => ['permissions' => 0600],
            ],
        );

        self::assertSame('private/secret.txt', $stored->path);
        self::assertSame(Visibility::Private, $stored->visibility);
        clearstatcache();
        self::assertSame(0600, fileperms($this->root . '/private/secret.txt') & 0777);
    }

    public function testDirectoryTraversalIsRejected(): void
    {
        $this->expectException(InvalidPathException::class);
        $this->manager->store($this->uploaded('hello', 'file.txt'), '../outside');
    }

    public function testInvalidUploadOptionsAreRejected(): void
    {
        try {
            UploadOptions::fromArray(['unknown' => true]);
            self::fail('Expected InvalidConfigurationException');
        } catch (InvalidConfigurationException) {
            self::addToAssertionCount(1);
        }

        $this->expectException(InvalidConfigurationException::class);
        new UploadOptions(maxSize: -1);
    }

    public function testStoredFileExposesMetadata(): void
    {
        $stored = $this->manager->store($this->uploaded('hello', 'file.txt'), 'uploads', 'custom.txt');
        self::assertInstanceOf(StoredFile::class, $stored);
        self::assertSame('uploads/custom.txt', $stored->path);
        self::assertSame('file.txt', $stored->originalName);
        self::assertSame(5, $stored->size);
    }

    public function testMimeCacheDoesNotLeakAcrossDifferentContentsWithSameClientType(): void
    {
        $text = $this->manager->store(
            $this->uploaded('plain text', 'file.txt', UPLOAD_ERR_OK, 'application/octet-stream'),
            'uploads',
            'text.txt',
            new UploadOptions(),
        );
        self::assertSame('text/plain', $text->mimeType);

        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', true);
        $image = $this->manager->store(
            $this->uploaded($png, 'file.bin', UPLOAD_ERR_OK, 'application/octet-stream'),
            'uploads',
            'image.bin',
            new UploadOptions(allowedMimeTypes: ['image/png']),
        );
        self::assertSame('image/png', $image->mimeType);

        $again = $this->manager->store(
            $this->uploaded('plain text', 'file.txt', UPLOAD_ERR_OK, 'text/plain'),
            'uploads',
            'text-again.txt',
            new UploadOptions(allowedMimeTypes: ['text/plain']),
        );
        self::assertSame('text/plain', $again->mimeType);
    }

    public function testNonSeekableStreamWithEmptyContentDetectsEmptyType(): void
    {
        $file = new UploadedFile(new NonSeekableStream(''), 0, UPLOAD_ERR_OK, 'empty.txt', 'text/plain; charset=utf-8');

        $stored = $this->manager->store($file, 'uploads', 'empty.txt', new UploadOptions(allowedExtensions: ['txt']));

        self::assertSame('application/x-empty', $stored->mimeType);
        self::assertSame('', $this->filesystem->get($stored->path));
    }

    private function uploaded(
        string $content,
        ?string $name,
        int $error = UPLOAD_ERR_OK,
        ?string $mediaType = 'text/plain',
        ?StreamInterface $stream = null,
    ): UploadedFile {
        return new UploadedFile($stream ?? new Stream($content), strlen($content), $error, $name, $mediaType);
    }
}
