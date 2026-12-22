<?php

declare(strict_types=1);

namespace Renesans\Mailer\Tests;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Mailer\Address;
use Renesans\Mailer\Attachment;
use Renesans\Mailer\Message;
use Renesans\Mailer\MessageRenderer;

final class MessageRendererTest extends TestCase
{
    #[Test]
    public function rendersPlainTextMessageWithExpectedHeaders(): void
    {
        $message = new Message(
            from: new Address('sender@example.com', 'Sender Name'),
            to: [new Address('to@example.com', 'Recipient')],
            subject: 'Hello',
            textBody: "Hello\r\nworld",
            cc: [new Address('cc@example.com')],
            replyTo: [new Address('reply@example.com')],
            sender: new Address('bounce@example.com'),
            headers: ['X-Custom' => 'custom value'],
            messageId: '<fixed@example.com>',
            date: new DateTimeImmutable('2026-01-02 03:04:05 +0000'),
        );

        $mime = new MessageRenderer()->render($message);
        self::assertCrlfOnly($mime);

        [$headers, $body] = self::splitMessage($mime);
        self::assertSame('Fri, 02 Jan 2026 03:04:05 +0000', self::header($headers, 'Date'));
        self::assertSame('<fixed@example.com>', self::header($headers, 'Message-ID'));
        self::assertSame('Sender Name <sender@example.com>', self::header($headers, 'From'));
        self::assertSame('bounce@example.com', self::header($headers, 'Sender'));
        self::assertSame('Recipient <to@example.com>', self::header($headers, 'To'));
        self::assertSame('cc@example.com', self::header($headers, 'Cc'));
        self::assertSame('reply@example.com', self::header($headers, 'Reply-To'));
        self::assertSame('Hello', self::header($headers, 'Subject'));
        self::assertSame('custom value', self::header($headers, 'X-Custom'));
        self::assertSame('1.0', self::header($headers, 'MIME-Version'));
        self::assertSame('text/plain; charset=UTF-8', self::header($headers, 'Content-Type'));
        self::assertSame('7bit', self::header($headers, 'Content-Transfer-Encoding'));
        self::assertSame("Hello\r\nworld", $body);
    }

    #[Test]
    public function generatesMessageIdAndDateWhenMissing(): void
    {
        $message = new Message(
            from: new Address('sender@example.com'),
            to: [new Address('to@example.com')],
            textBody: 'body',
        );

        $mime = new MessageRenderer()->render($message);
        [$headers] = self::splitMessage($mime);

        self::assertMatchesRegularExpression('/^<[0-9a-f]+@example\.com>$/', self::requiredHeader($headers, 'Message-ID'));
        self::assertMatchesRegularExpression(
            '/^[A-Z][a-z]{2}, \d{2} [A-Z][a-z]{2} \d{4} \d{2}:\d{2}:\d{2} [+-]\d{4}$/',
            self::requiredHeader($headers, 'Date'),
        );
    }

    #[Test]
    public function rendersHtmlOnlyMessage(): void
    {
        $message = new Message(
            from: new Address('sender@example.com'),
            to: [new Address('to@example.com')],
            htmlBody: '<h1>Hello</h1>',
        );

        $mime = new MessageRenderer()->render($message);
        [$headers, $body] = self::splitMessage($mime);

        self::assertSame('text/html; charset=UTF-8', self::header($headers, 'Content-Type'));
        self::assertSame('7bit', self::header($headers, 'Content-Transfer-Encoding'));
        self::assertSame('<h1>Hello</h1>', $body);
    }

    #[Test]
    public function encodesNonAsciiTextAsQuotedPrintable(): void
    {
        $text = "Привет, мир!\r\nThis line has a = sign and trailing space \r\n"
            . str_repeat('long line ', 20);
        $message = new Message(
            from: new Address('sender@example.com'),
            to: [new Address('to@example.com')],
            textBody: $text,
        );

        $mime = new MessageRenderer()->render($message);
        self::assertCrlfOnly($mime);
        [$headers, $body] = self::splitMessage($mime);

        self::assertSame('quoted-printable', self::header($headers, 'Content-Transfer-Encoding'));
        self::assertStringContainsString('=D0=9F', $body);

        foreach (explode("\r\n", $body) as $line) {
            self::assertLessThanOrEqual(76, strlen($line));
        }

        $decoded = quoted_printable_decode($body);
        self::assertSame(str_replace("\n", "\r\n", str_replace("\r\n", "\n", $text)), $decoded);
    }

    #[Test]
    public function rendersMultipartAlternativeForTextAndHtml(): void
    {
        $message = new Message(
            from: new Address('sender@example.com'),
            to: [new Address('to@example.com')],
            subject: 'Alternative',
            textBody: 'plain version',
            htmlBody: '<p>html version</p>',
        );

        $mime = new MessageRenderer()->render($message);
        self::assertCrlfOnly($mime);
        [$headers, $body] = self::splitMessage($mime);
        $contentType = self::requiredHeader($headers, 'Content-Type');

        self::assertStringStartsWith('multipart/alternative; boundary="', $contentType);
        $boundary = self::boundaryFromContentType($contentType);
        self::assertStringNotContainsString('boundary', self::header($headers, 'Content-Transfer-Encoding') ?? '');
        $parts = self::splitMultipart($body, $boundary);
        self::assertCount(2, $parts);

        self::assertSame('text/plain; charset=UTF-8', self::header($parts[0]['headers'], 'Content-Type'));
        self::assertSame('plain version', $parts[0]['body']);
        self::assertSame('text/html; charset=UTF-8', self::header($parts[1]['headers'], 'Content-Type'));
        self::assertSame('<p>html version</p>', $parts[1]['body']);
        self::assertStringEndsWith('--' . $boundary . "--\r\n", $body);
    }

    #[Test]
    public function rendersMultipartMixedWithAttachmentsAndInlineContentId(): void
    {
        $binary = str_repeat("\x00\x01\x02\xFF", 2000);
        $message = new Message(
            from: new Address('sender@example.com'),
            to: [new Address('to@example.com')],
            textBody: 'See attachment',
            attachments: [
                Attachment::fromString($binary, 'data.bin', 'application/octet-stream'),
                Attachment::fromString('inline logo', 'logo.png', 'image/png', 'inline', 'logo-cid'),
                Attachment::fromString('report', 'отчёт 2026.pdf', 'application/pdf'),
            ],
        );

        $mime = new MessageRenderer()->render($message);
        self::assertCrlfOnly($mime);
        [$headers, $body] = self::splitMessage($mime);
        $contentType = self::requiredHeader($headers, 'Content-Type');

        self::assertStringStartsWith('multipart/mixed; boundary="', $contentType);
        $boundary = self::boundaryFromContentType($contentType);
        $parts = self::splitMultipart($body, $boundary);
        self::assertCount(4, $parts);

        self::assertSame('text/plain; charset=UTF-8', self::header($parts[0]['headers'], 'Content-Type'));

        self::assertSame('application/octet-stream; name="data.bin"', self::header($parts[1]['headers'], 'Content-Type'));
        self::assertSame('attachment; filename="data.bin"', self::header($parts[1]['headers'], 'Content-Disposition'));
        self::assertSame('base64', self::header($parts[1]['headers'], 'Content-Transfer-Encoding'));

        foreach (explode("\r\n", $parts[1]['body']) as $line) {
            self::assertLessThanOrEqual(76, strlen($line));
        }

        self::assertSame($binary, base64_decode($parts[1]['body'], true));

        self::assertSame('inline; filename="logo.png"', self::header($parts[2]['headers'], 'Content-Disposition'));
        self::assertSame('<logo-cid>', self::header($parts[2]['headers'], 'Content-ID'));
        self::assertSame('inline logo', base64_decode($parts[2]['body'], true));

        $disposition = self::requiredHeader($parts[3]['headers'], 'Content-Disposition');
        self::assertStringContainsString("filename*=UTF-8''", $disposition);
        self::assertStringContainsString(rawurlencode('отчёт 2026.pdf'), $disposition);
        self::assertSame('report', base64_decode($parts[3]['body'], true));
    }

    #[Test]
    public function combinesAlternativeAndMixedMultipart(): void
    {
        $message = new Message(
            from: new Address('sender@example.com'),
            to: [new Address('to@example.com')],
            textBody: 'text',
            htmlBody: '<p>html</p>',
            attachments: [Attachment::fromString('file', 'file.txt', 'text/plain')],
        );

        $mime = new MessageRenderer()->render($message);
        [$headers, $body] = self::splitMessage($mime);
        $mixedBoundary = self::boundaryFromContentType(self::header($headers, 'Content-Type') ?? '');
        $mixedParts = self::splitMultipart($body, $mixedBoundary);

        self::assertCount(2, $mixedParts);
        $mainContentType = self::requiredHeader($mixedParts[0]['headers'], 'Content-Type');
        self::assertStringStartsWith('multipart/alternative; boundary="', $mainContentType);
        $altBoundary = self::boundaryFromContentType($mainContentType);
        $altParts = self::splitMultipart($mixedParts[0]['body'], $altBoundary);
        self::assertCount(2, $altParts);
        self::assertSame('text', $altParts[0]['body']);
        self::assertSame('<p>html</p>', $altParts[1]['body']);
        self::assertSame('file', base64_decode($mixedParts[1]['body'], true));
    }

    #[Test]
    public function encodesUnicodeSubjectAndFoldsLongHeaders(): void
    {
        $subject = 'Привет, это длинная тема письма с юникодом ' . str_repeat('тест ', 10);
        $longHeader = trim(str_repeat('word ', 40));
        $message = new Message(
            from: new Address('sender@example.com'),
            to: [new Address('to@example.com', 'Длинное имя получателя для проверки переноса строк')],
            subject: $subject,
            textBody: 'body',
            headers: ['X-Long' => $longHeader],
        );

        $mime = new MessageRenderer()->render($message);
        [$headers, $rawHeaderBlock] = self::splitRaw($mime);

        $encodedSubject = self::requiredHeader($headers, 'Subject');
        self::assertStringContainsString('=?UTF-8?B?', $encodedSubject);
        self::assertSame($subject, self::decodeEncodedWords($encodedSubject));
        $unfoldedLong = preg_replace('/\r\n(?=[ \t])/', '', self::header($headers, 'X-Long') ?? '');
        self::assertSame($longHeader, $unfoldedLong);

        foreach (explode("\r\n", $rawHeaderBlock) as $line) {
            self::assertLessThanOrEqual(78, strlen($line));
        }
    }

    #[Test]
    public function bccIsNotRenderedInHeaders(): void
    {
        $message = new Message(
            from: new Address('sender@example.com'),
            to: [new Address('to@example.com')],
            bcc: [new Address('hidden@example.com'), new Address('hidden2@example.com')],
            textBody: 'body',
        );

        $mime = new MessageRenderer()->render($message);

        self::assertStringNotContainsString('hidden@example.com', $mime);
        self::assertStringNotContainsString('hidden2@example.com', $mime);
        self::assertStringNotContainsString('Bcc:', $mime);
    }

    #[Test]
    public function rendersUnicodeDisplayNameInFromAndToHeaders(): void
    {
        $message = new Message(
            from: new Address('sender@example.com', 'Отправитель'),
            to: [new Address('to@example.com', 'Получатель')],
            textBody: 'body',
        );

        $mime = new MessageRenderer()->render($message);
        [$headers] = self::splitMessage($mime);

        self::assertSame('Отправитель', self::decodeEncodedWords(self::header($headers, 'From') ?? ''));
        self::assertSame('Получатель', self::decodeEncodedWords(self::header($headers, 'To') ?? ''));
    }

    #[Test]
    public function rendersEmptyBody(): void
    {
        $message = new Message(
            from: new Address('sender@example.com'),
            to: [new Address('to@example.com')],
            textBody: '',
        );

        $mime = new MessageRenderer()->render($message);
        [$headers, $body] = self::splitMessage($mime);

        self::assertSame('7bit', self::header($headers, 'Content-Transfer-Encoding'));
        self::assertSame('', $body);
    }

    /**
     * @return array{array<string, string>, string}
     */
    private static function splitMessage(string $mime): array
    {
        $position = strpos($mime, "\r\n\r\n");
        self::assertNotFalse($position);
        $headerBlock = substr($mime, 0, $position);
        $body = substr($mime, $position + 4);
        $headers = [];
        $currentName = null;
        $currentRaw = '';

        foreach (explode("\r\n", $headerBlock) as $line) {
            if ($line !== '' && ($line[0] === ' ' || $line[0] === "\t")) {
                self::assertNotNull($currentName);
                $currentRaw .= "\r\n" . $line;

                continue;
            }

            if ($currentName !== null) {
                $headers[$currentName] = preg_replace('/\r\n(?=[ \t])/', '', $currentRaw) ?? $currentRaw;
            }

            $colon = strpos($line, ':');
            self::assertNotFalse($colon);
            $currentName = strtolower(substr($line, 0, $colon));
            $currentRaw = trim(substr($line, $colon + 1), " \t");
        }

        $headers[$currentName] = preg_replace('/\r\n(?=[ \t])/', '', $currentRaw) ?? $currentRaw;

        return [$headers, $body];
    }

    /**
     * @return array{array<string, string>, string}
     */
    private static function splitRaw(string $mime): array
    {
        $position = strpos($mime, "\r\n\r\n");
        self::assertNotFalse($position);
        $headerBlock = substr($mime, 0, $position);
        $headers = [];
        $currentName = null;
        $currentRaw = '';

        foreach (explode("\r\n", $headerBlock) as $line) {
            if ($line !== '' && ($line[0] === ' ' || $line[0] === "\t")) {
                $currentRaw .= "\r\n" . $line;

                continue;
            }

            if ($currentName !== null) {
                $headers[$currentName] = trim($currentRaw, " \t");
            }

            $colon = strpos($line, ':');
            self::assertNotFalse($colon);
            $currentName = strtolower(substr($line, 0, $colon));
            $currentRaw = trim(substr($line, $colon + 1), " \t");
        }

        if ($currentName !== null) {
            $headers[$currentName] = trim($currentRaw, " \t");
        }

        return [$headers, $headerBlock];
    }

    /**
     * @param array<string, string> $headers
     */
    private static function header(array $headers, string $name): ?string
    {
        return $headers[strtolower($name)] ?? null;
    }

    /**
     * @param array<string, string> $headers
     */
    private static function requiredHeader(array $headers, string $name): string
    {
        $value = self::header($headers, $name);
        self::assertNotNull($value, 'Missing header: ' . $name);

        return $value;
    }

    private static function boundaryFromContentType(string $contentType): string
    {
        if (preg_match('/boundary="([^"]+)"/', $contentType, $matches) !== 1) {
            self::fail('Content-Type must contain a boundary');
        }

        return $matches[1];
    }

    /**
     * @return list<array{headers: array<string, string>, body: string}>
     */
    private static function splitMultipart(string $body, string $boundary): array
    {
        $segments = explode('--' . $boundary, $body);
        array_shift($segments);
        $parts = [];

        foreach ($segments as $segment) {
            if (str_starts_with($segment, '--')) {
                break;
            }

            if (str_starts_with($segment, "\r\n")) {
                $segment = substr($segment, 2);
            }

            if (str_ends_with($segment, "\r\n")) {
                $segment = substr($segment, 0, -2);
            }

            [$headers, $partBody] = self::splitMessage($segment);
            $parts[] = ['headers' => $headers, 'body' => $partBody];
        }

        return $parts;
    }

    private static function decodeEncodedWords(string $value): string
    {
        preg_match_all('/=\?UTF-8\?B\?([^?]+)\?=/', $value, $matches);
        $decoded = '';

        foreach ($matches[1] as $encoded) {
            $decoded .= base64_decode($encoded, true);
        }

        return $decoded;
    }

    private static function assertCrlfOnly(string $value): void
    {
        $withoutCrlf = str_replace("\r\n", '', $value);
        self::assertStringNotContainsString("\n", $withoutCrlf);
        self::assertStringNotContainsString("\r", $withoutCrlf);
    }
}
