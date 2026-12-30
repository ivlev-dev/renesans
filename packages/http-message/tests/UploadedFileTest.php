<?php

declare(strict_types=1);

namespace Renesans\Http\Message\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UploadedFileInterface;
use Renesans\Http\Message\Stream;
use Renesans\Http\Message\UploadedFile;
use RuntimeException;

final class UploadedFileTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/renesans_upload_' . bin2hex(random_bytes(8));
        mkdir($this->tempDir);
    }

    protected function tearDown(): void
    {
        $files = glob($this->tempDir . '/*');
        if ($files !== false) {
            foreach ($files as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
        if (is_dir($this->tempDir)) {
            rmdir($this->tempDir);
        }
    }

    #[Test]
    public function implementsPsrInterface(): void
    {
        self::assertInstanceOf(UploadedFileInterface::class, new UploadedFile(new Stream('x'), 1, UPLOAD_ERR_OK));
    }

    #[Test]
    public function accessors(): void
    {
        $file = new UploadedFile(new Stream('hello'), 5, UPLOAD_ERR_OK, 'photo.jpg', 'image/jpeg');
        self::assertSame(5, $file->getSize());
        self::assertSame(UPLOAD_ERR_OK, $file->getError());
        self::assertSame('photo.jpg', $file->getClientFilename());
        self::assertSame('image/jpeg', $file->getClientMediaType());
        self::assertSame('', (string) $file);
        self::assertInstanceOf(StreamInterface::class, $file->getStream());
        self::assertSame('hello', (string) $file->getStream());
    }

    #[Test]
    public function defaultsForOptionalFields(): void
    {
        $file = new UploadedFile(new Stream(''), 0, UPLOAD_ERR_OK);
        self::assertSame(0, $file->getSize());
        self::assertNull($file->getClientFilename());
        self::assertNull($file->getClientMediaType());
    }

    #[Test]
    public function invalidErrorCodeThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new UploadedFile(new Stream(''), 0, 999);
    }

    #[Test]
    public function negativeSizeThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new UploadedFile(new Stream(''), -1, UPLOAD_ERR_OK);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function validErrorProvider(): iterable
    {
        yield 'ok' => [UPLOAD_ERR_OK];
        yield 'ini size' => [UPLOAD_ERR_INI_SIZE];
        yield 'form size' => [UPLOAD_ERR_FORM_SIZE];
        yield 'partial' => [UPLOAD_ERR_PARTIAL];
        yield 'no file' => [UPLOAD_ERR_NO_FILE];
        yield 'no tmp dir' => [UPLOAD_ERR_NO_TMP_DIR];
        yield 'cant write' => [UPLOAD_ERR_CANT_WRITE];
        yield 'extension' => [UPLOAD_ERR_EXTENSION];
    }

    #[Test]
    #[DataProvider('validErrorProvider')]
    public function acceptsValidErrorCodes(int $error): void
    {
        $file = new UploadedFile(new Stream('x'), 1, $error);
        self::assertSame($error, $file->getError());
    }

    #[Test]
    public function getStreamWithErrorThrows(): void
    {
        $file = new UploadedFile(new Stream('x'), 1, UPLOAD_ERR_INI_SIZE);
        $this->expectException(RuntimeException::class);
        $file->getStream();
    }

    #[Test]
    public function moveToWithErrorThrows(): void
    {
        $file = new UploadedFile(new Stream('x'), 1, UPLOAD_ERR_PARTIAL);
        $this->expectException(RuntimeException::class);
        $file->moveTo($this->tempDir . '/target');
    }

    #[Test]
    public function lazyStreamFromPathAndMoveTo(): void
    {
        $source = $this->tempDir . '/source.txt';
        file_put_contents($source, 'file-content');

        $file = new UploadedFile($source, 12, UPLOAD_ERR_OK, 'source.txt', 'text/plain');
        $stream = $file->getStream();
        self::assertSame('file-content', $stream->getContents());

        $target = $this->tempDir . '/moved.txt';
        $file->moveTo($target);
        self::assertFileExists($target);
        self::assertSame('file-content', file_get_contents($target));
        self::assertFileDoesNotExist($source);
    }

    #[Test]
    public function moveToWithMissingPathThrows(): void
    {
        $file = new UploadedFile($this->tempDir . '/missing.txt', 0, UPLOAD_ERR_OK);
        $this->expectException(RuntimeException::class);
        $file->moveTo($this->tempDir . '/target.txt');
    }

    #[Test]
    public function getStreamFromMissingFileThrows(): void
    {
        $file = new UploadedFile($this->tempDir . '/missing.txt', 0, UPLOAD_ERR_OK);
        $this->expectException(RuntimeException::class);
        $file->getStream();
    }

    #[Test]
    public function secondMoveToThrows(): void
    {
        $source = $this->tempDir . '/source.txt';
        file_put_contents($source, 'data');
        $file = new UploadedFile($source, 4, UPLOAD_ERR_OK);
        $file->moveTo($this->tempDir . '/first.txt');

        $this->expectException(RuntimeException::class);
        $file->moveTo($this->tempDir . '/second.txt');
    }

    #[Test]
    public function getStreamAfterMoveToThrows(): void
    {
        $source = $this->tempDir . '/source.txt';
        file_put_contents($source, 'data');
        $file = new UploadedFile($source, 4, UPLOAD_ERR_OK);
        $file->moveTo($this->tempDir . '/target.txt');

        $this->expectException(RuntimeException::class);
        $file->getStream();
    }

    #[Test]
    public function moveToFromStreamSource(): void
    {
        $source = $this->tempDir . '/stream-source.txt';
        file_put_contents($source, 'stream-data');
        $stream = (new \Renesans\Http\Message\StreamFactory())->createStreamFromFile($source, 'r');

        $file = new UploadedFile($stream, 11, UPLOAD_ERR_OK);
        $target = $this->tempDir . '/stream-target.txt';
        $file->moveTo($target);

        self::assertSame('stream-data', file_get_contents($target));

        $this->expectException(RuntimeException::class);
        $file->getStream();
    }

    #[Test]
    public function moveToEmptyTargetThrows(): void
    {
        $source = $this->tempDir . '/source.txt';
        file_put_contents($source, 'data');
        $file = new UploadedFile($source, 4, UPLOAD_ERR_OK);
        $this->expectException(InvalidArgumentException::class);
        $file->moveTo('');
    }

    #[Test]
    public function moveToInvalidDirectoryThrows(): void
    {
        $source = $this->tempDir . '/source.txt';
        file_put_contents($source, 'data');
        $file = new UploadedFile($source, 4, UPLOAD_ERR_OK);
        $this->expectException(RuntimeException::class);
        $file->moveTo($this->tempDir . '/no-such-dir/target.txt');
    }

    #[Test]
    public function moveToFromStreamHandlesShortReads(): void
    {
        $stream = new ShortReadStream('stream-data-with-short-reads');
        $file = new UploadedFile($stream, \strlen('stream-data-with-short-reads'), UPLOAD_ERR_OK);
        $target = $this->tempDir . '/short-read-target.txt';
        $file->moveTo($target);

        self::assertSame('stream-data-with-short-reads', file_get_contents($target));
    }

    #[Test]
    public function moveToFromStreamCompletesPartialWrites(): void
    {
        if (!\in_array('renesans-partial-write', \stream_get_wrappers(), true)) {
            \stream_wrapper_register('renesans-partial-write', PartialWriteWrapper::class);
        }

        PartialWriteWrapper::$written = '';
        $stream = new Stream('partial-write-payload');
        $file = new UploadedFile($stream, \strlen('partial-write-payload'), UPLOAD_ERR_OK);
        $file->moveTo('renesans-partial-write://target');

        self::assertSame('partial-write-payload', PartialWriteWrapper::$written);
    }
}

final class ShortReadStream implements StreamInterface
{
    private int $position = 0;

    private bool $closed = false;

    public function __construct(private readonly string $content)
    {
    }

    public function __toString(): string
    {
        return $this->content;
    }

    public function close(): void
    {
        $this->closed = true;
    }

    public function detach()
    {
        $this->close();

        return null;
    }

    public function getSize(): int
    {
        return \strlen($this->content);
    }

    public function tell(): int
    {
        return $this->position;
    }

    public function eof(): bool
    {
        return $this->position >= \strlen($this->content);
    }

    public function isSeekable(): bool
    {
        return true;
    }

    public function seek(int $offset, int $whence = \SEEK_SET): void
    {
        $this->position = $offset;
    }

    public function rewind(): void
    {
        $this->position = 0;
    }

    public function isWritable(): bool
    {
        return false;
    }

    public function write(string $string): int
    {
        throw new RuntimeException('Not writable');
    }

    public function isReadable(): bool
    {
        return !$this->closed;
    }

    public function read(int $length): string
    {
        $take = \min(2, $length);
        $chunk = \substr($this->content, $this->position, $take);
        $this->position += \strlen($chunk);

        return $chunk;
    }

    public function getContents(): string
    {
        $chunk = \substr($this->content, $this->position);
        $this->position = \strlen($this->content);

        return $chunk;
    }

    public function getMetadata(?string $key = null)
    {
        return $key === null ? [] : null;
    }
}

final class PartialWriteWrapper
{
    public static string $written = '';

    /** @var resource|null */
    public $context;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    public function stream_write(string $data): int
    {
        self::$written .= \substr($data, 0, 1);

        return \min(1, \strlen($data));
    }

    public function stream_close(): void
    {
    }

    public function stream_eof(): bool
    {
        return true;
    }

    public function stream_flush(): bool
    {
        return true;
    }
}
