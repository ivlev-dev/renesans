<?php

declare(strict_types=1);

namespace Renesans\Mailer\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Http\Message\Stream;
use Renesans\Mailer\Attachment;
use Renesans\Mailer\Exception\InvalidMessageException;
use Renesans\Mailer\Exception\MailerException;

final class AttachmentTest extends TestCase
{
    #[Test]
    public function fromStringStoresContentAndMetadata(): void
    {
        $attachment = Attachment::fromString('hello', 'hello.txt', 'text/plain');

        self::assertSame('hello.txt', $attachment->filename);
        self::assertSame('text/plain', $attachment->contentType);
        self::assertSame('attachment', $attachment->disposition);
        self::assertNull($attachment->contentId);
        self::assertSame('hello', $attachment->content());
        self::assertSame(5, $attachment->size());
    }

    #[Test]
    public function fromStreamReadsSeekableStream(): void
    {
        $stream = new Stream('stream-content');
        $attachment = Attachment::fromStream($stream, 'stream.bin', 'application/octet-stream', 'inline', '<cid1>');

        self::assertSame('stream-content', $attachment->content());
        self::assertSame(14, $attachment->size());
        self::assertSame('inline', $attachment->disposition);
        self::assertSame('cid1', $attachment->contentId);
        self::assertSame('stream-content', $attachment->content());
    }

    #[Test]
    public function fromFileReadsFileAndGuessesContentType(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'mailer-att-');

        if ($path === false) {
            self::fail('Unable to create temporary file');
        }

        $dotPath = $path . '.pdf';
        file_put_contents($dotPath, '%PDF-1.4 test');
        @unlink($path);

        try {
            $attachment = Attachment::fromFile($dotPath);

            self::assertSame(basename($dotPath), $attachment->filename);
            self::assertSame('application/pdf', $attachment->contentType);
            self::assertSame('%PDF-1.4 test', $attachment->content());
            self::assertSame(13, $attachment->size());

            $named = Attachment::fromFile($dotPath, 'report.pdf', 'application/custom');
            self::assertSame('report.pdf', $named->filename);
            self::assertSame('application/custom', $named->contentType);
        } finally {
            @unlink($dotPath);
        }
    }

    #[Test]
    public function fromFileFailsForMissingFile(): void
    {
        $this->expectException(MailerException::class);
        Attachment::fromFile('/nonexistent/file-' . uniqid('', true) . '.txt');
    }

    #[Test]
    public function rejectsUnsafeFilenameContentTypeDispositionAndContentId(): void
    {
        $cases = [
            fn () => new Attachment('', 'text/plain', 'x'),
            fn () => new Attachment("file\r\nname.txt", 'text/plain', 'x'),
            fn () => new Attachment("file\nname.txt", 'text/plain', 'x'),
            fn () => new Attachment('../evil.txt', 'text/plain', 'x'),
            fn () => new Attachment('dir/evil.txt', 'text/plain', 'x'),
            fn () => new Attachment('dir\\evil.txt', 'text/plain', 'x'),
            fn () => new Attachment('.', 'text/plain', 'x'),
            fn () => new Attachment('file.txt', "text/plain\r\nX: y", 'x'),
            fn () => new Attachment('file.txt', 'invalid', 'x'),
            fn () => new Attachment('file.txt', 'text/plain', 'x', 'other'),
            fn () => new Attachment('file.txt', 'text/plain', 'x', 'inline', "cid\r\ninjected"),
            fn () => new Attachment('file.txt', 'text/plain', 'x', 'inline', ''),
        ];

        foreach ($cases as $case) {
            try {
                $case();
                self::fail('Expected InvalidMessageException');
            } catch (InvalidMessageException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function supportsUnicodeFilename(): void
    {
        $attachment = Attachment::fromString('data', 'отчёт 2026.pdf', 'application/pdf', 'inline', '<logo>');

        self::assertSame('отчёт 2026.pdf', $attachment->filename);
        self::assertSame('logo', $attachment->contentId);
    }
}
