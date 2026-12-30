<?php

declare(strict_types=1);

namespace Renesans\Validation\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UploadedFileInterface;
use Renesans\Http\Message\Stream;
use Renesans\Http\Message\StreamFactory;
use Renesans\Http\Message\UploadedFile;
use Renesans\Validation\Attribute\File;
use Renesans\Validation\Attribute\Image;
use Renesans\Validation\Attribute\MaxSize;
use Renesans\Validation\Attribute\Mimes;
use Renesans\Validation\Validator;
use RuntimeException;

final class FileRulesTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/renesans-validation-files-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->dir)) {
            foreach (glob($this->dir . '/*') ?: [] as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }
            @rmdir($this->dir);
        }
    }

    private function pngBytes(): string
    {
        $bytes = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
            true,
        );
        return $bytes;
    }

    #[Test]
    public function fileAcceptsLocalFilesAndUploadedFilesAndRejectsInvalidValues(): void
    {
        $textPath = $this->dir . '/note.txt';
        file_put_contents($textPath, 'hello');
        $dirPath = $this->dir . '/nested';
        mkdir($dirPath);

        $validator = new Validator();
        $file = new File();

        self::assertTrue($validator->validateValue(null, $file)->isValid());
        self::assertTrue($validator->validateValue($textPath, $file)->isValid());
        self::assertTrue($validator->validateValue(new \SplFileInfo($textPath), $file)->isValid());

        $upload = new UploadedFile($this->pngBytes(), 68, UPLOAD_ERR_OK, 'pixel.png', 'image/png');
        self::assertTrue($validator->validateValue($upload, $file)->isValid());

        $failedUpload = new UploadedFile('', 0, UPLOAD_ERR_NO_FILE, 'empty.txt', 'text/plain');
        $invalidValues = [
            $this->dir . '/missing.txt',
            $dirPath,
            '',
            123,
            [],
            new \stdClass(),
            $failedUpload,
        ];

        foreach ($invalidValues as $value) {
            $result = $validator->validateValue($value, $file, 'attachment');
            self::assertFalse($result->isValid());
            self::assertSame('file', $result->firstViolation()?->code);
            self::assertSame('This value must be a valid file.', $result->firstViolation()->message);
        }
    }

    #[Test]
    public function imageAcceptsImagesAndRejectsFilesWithSpoofedExtension(): void
    {
        $pngPath = $this->dir . '/pixel.png';
        file_put_contents($pngPath, $this->pngBytes());
        $textPath = $this->dir . '/note.txt';
        file_put_contents($textPath, 'plain text');
        $spoofPath = $this->dir . '/fake.png';
        file_put_contents($spoofPath, 'not a real png');

        $validator = new Validator();
        $image = new Image();

        self::assertTrue($validator->validateValue(null, $image)->isValid());
        self::assertTrue($validator->validateValue($pngPath, $image)->isValid());

        $stream = (new StreamFactory())->createStream($this->pngBytes());
        $upload = new UploadedFile($stream, $stream->getSize() ?? 0, UPLOAD_ERR_OK, 'pixel.png', 'image/png');
        self::assertTrue($validator->validateValue($upload, $image)->isValid());

        foreach ([$textPath, $spoofPath] as $value) {
            $result = $validator->validateValue($value, $image, 'avatar');
            self::assertFalse($result->isValid());
            self::assertSame('image', $result->firstViolation()?->code);
            self::assertSame('This value must be a valid image.', $result->firstViolation()->message);
        }
    }

    #[Test]
    public function mimesAcceptsExtensionsAndMimePatternsAndRejectsMismatches(): void
    {
        $pngPath = $this->dir . '/pixel.png';
        file_put_contents($pngPath, $this->pngBytes());
        $textPath = $this->dir . '/note.txt';
        file_put_contents($textPath, 'hello');
        $spoofPath = $this->dir . '/fake.png';
        file_put_contents($spoofPath, 'not a real png');

        $validator = new Validator();

        self::assertTrue($validator->validateValue(null, new Mimes(['jpg', 'png']))->isValid());
        self::assertTrue($validator->validateValue($pngPath, new Mimes(['jpg', 'png']))->isValid());
        self::assertTrue($validator->validateValue($pngPath, new Mimes('.png'))->isValid());
        self::assertTrue($validator->validateValue($pngPath, new Mimes('image/*'))->isValid());
        self::assertTrue($validator->validateValue($pngPath, new Mimes('image/png'))->isValid());
        self::assertFalse($validator->validateValue($textPath, new Mimes(['jpg', 'png']))->isValid());
        self::assertFalse($validator->validateValue($spoofPath, new Mimes(['png']))->isValid());

        $result = $validator->validateValue($textPath, new Mimes(['image/*'], message: 'Allowed: {{mimes}}; got {{value}}'), 'photo');
        self::assertFalse($result->isValid());
        self::assertSame('mimes', $result->firstViolation()?->code);
        self::assertSame('Allowed: image/*; got ' . $textPath, $result->firstViolation()->message);

        try {
            new Mimes([]);
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        try {
            new Mimes(['']);
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }
    }

    #[Test]
    public function mimesAndImageRejectClientMediaTypeFallbackForEmptyOrUnknownUploads(): void
    {
        $validator = new Validator();
        $emptyPng = new UploadedFile(new Stream(''), 0, UPLOAD_ERR_OK, 'empty.png', 'image/png');
        $unknownExtension = new UploadedFile(
            new Stream("\x01\x02\x03"),
            3,
            UPLOAD_ERR_OK,
            'payload.unknownext',
            'image/png',
        );
        $spoofedEmpty = new UploadedFile(new Stream(''), 0, UPLOAD_ERR_OK, 'file', 'image/png');

        foreach ([$emptyPng, $unknownExtension, $spoofedEmpty] as $upload) {
            self::assertFalse($validator->validateValue($upload, new Mimes('image/png'))->isValid());
            self::assertFalse($validator->validateValue($upload, new Image())->isValid());
        }
    }

    #[Test]
    public function maxSizeChecksBytesAndHumanReadableUnits(): void
    {
        $path = $this->dir . '/data.txt';
        file_put_contents($path, str_repeat('a', 2048));

        $validator = new Validator();

        self::assertTrue($validator->validateValue(null, new MaxSize(10))->isValid());
        self::assertTrue($validator->validateValue($path, new MaxSize(2048))->isValid());
        self::assertFalse($validator->validateValue($path, new MaxSize(2047))->isValid());
        self::assertTrue($validator->validateValue($path, new MaxSize('2K'))->isValid());
        self::assertFalse($validator->validateValue($path, new MaxSize('1K'))->isValid());

        self::assertSame(1024, (new MaxSize('1K'))->maxBytes());
        self::assertSame(1536, (new MaxSize('1.5KB'))->maxBytes());
        self::assertSame(1024 * 1024, (new MaxSize('1M'))->maxBytes());
        self::assertSame(512, (new MaxSize(512))->maxBytes());

        $result = $validator->validateValue($path, new MaxSize('1K'), 'document');
        self::assertFalse($result->isValid());
        self::assertSame('max_size', $result->firstViolation()?->code);
        self::assertSame('The file size must not exceed 1K.', $result->firstViolation()->message);

        $nonFile = $validator->validateValue($this->dir . '/missing', new MaxSize(10), 'document');
        self::assertFalse($nonFile->isValid());
        self::assertSame('file', $nonFile->firstViolation()?->code);

        foreach (['', 'abc', '-1K', '1XB'] as $invalid) {
            try {
                new MaxSize($invalid);
                self::fail('Expected InvalidArgumentException for ' . $invalid);
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }

        try {
            new MaxSize(-1);
            self::fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }
    }

    #[Test]
    public function maxSizeRejectsFilesWithUnknownSizeFailClosed(): void
    {
        $unknownSizeUpload = new class () implements UploadedFileInterface {
            public function getStream(): StreamInterface
            {
                throw new RuntimeException('stream is unavailable');
            }

            public function moveTo(string $targetPath): void
            {
                throw new RuntimeException('not supported');
            }

            public function getSize(): ?int
            {
                return null;
            }

            public function getError(): int
            {
                return UPLOAD_ERR_OK;
            }

            public function getClientFilename(): string
            {
                return 'unknown.bin';
            }

            public function getClientMediaType(): string
            {
                return 'application/octet-stream';
            }
        };

        $validator = new Validator();

        self::assertTrue($validator->validateValue($unknownSizeUpload, new File())->isValid());

        $result = $validator->validateValue($unknownSizeUpload, new MaxSize(1024), 'upload');
        self::assertFalse($result->isValid());
        self::assertSame('max_size', $result->firstViolation()?->code);
        self::assertSame('The file size could not be determined.', $result->firstViolation()->message);

        $custom = $validator->validateValue(
            $unknownSizeUpload,
            new MaxSize(1024, message: 'Cannot verify size of {{filename}}'),
            'upload',
        );
        self::assertSame('Cannot verify size of unknown.bin', $custom->firstViolation()?->message);
    }
}
