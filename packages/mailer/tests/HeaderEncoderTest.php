<?php

declare(strict_types=1);

namespace Renesans\Mailer\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Mailer\Internal\HeaderEncoder;

final class HeaderEncoderTest extends TestCase
{
    #[Test]
    public function encodeWordsSplitsUtf8OnCharacterBoundariesAndFallsBackForInvalidUtf8(): void
    {
        $value = str_repeat('Привет мир ', 10);
        $encoded = HeaderEncoder::encodeWords(trim($value));
        $words = explode(' ', $encoded);

        self::assertGreaterThan(1, count($words));

        $decoded = '';

        foreach ($words as $word) {
            self::assertLessThanOrEqual(75, strlen($word));
            self::assertStringStartsWith('=?UTF-8?B?', $word);
            self::assertStringEndsWith('?=', $word);
            $decoded .= base64_decode(substr($word, 10, -2), true);
        }

        self::assertSame(trim($value), $decoded);
        self::assertSame('', HeaderEncoder::encodeWords(''));
        self::assertSame('=?UTF-8?B?/w==?=', HeaderEncoder::encodeWords("\xFF"));
    }

    #[Test]
    public function foldHeaderReturnsShortValueInlineAndFoldsLongValueWithoutLoss(): void
    {
        self::assertSame('Subject: short value', HeaderEncoder::foldHeader('Subject', 'short value'));

        $value = implode(' ', array_map(static fn (int $i): string => 'token' . $i, range(1, 30)));
        $folded = HeaderEncoder::foldHeader('X-Long', $value, 40);
        $lines = explode("\r\n", $folded);

        self::assertGreaterThan(1, count($lines));

        foreach ($lines as $line) {
            self::assertLessThanOrEqual(40, strlen($line));
        }

        self::assertSame('X-Long: ' . $value, preg_replace('/\r\n(?= )/', '', $folded));
    }

    #[Test]
    public function isSevenBitChecksCharactersAndLineLength(): void
    {
        self::assertTrue(HeaderEncoder::isSevenBit("line one\r\nline two\twith tab"));
        self::assertTrue(HeaderEncoder::isSevenBit(str_repeat('a', 998)));
        self::assertFalse(HeaderEncoder::isSevenBit(str_repeat('a', 999)));
        self::assertFalse(HeaderEncoder::isSevenBit(str_repeat('a', 999) . "\r\nb"));
        self::assertFalse(HeaderEncoder::isSevenBit(str_repeat('a', 999) . "\rb"));
        self::assertTrue(HeaderEncoder::isSevenBit(str_repeat('a', 998) . "\r\nb"));
        self::assertFalse(HeaderEncoder::isSevenBit("bad \xFF byte"));
        self::assertFalse(HeaderEncoder::isSevenBit("bad\x00byte"));
        self::assertFalse(HeaderEncoder::isSevenBit("bad\x0Bbyte"));
        self::assertFalse(HeaderEncoder::isSevenBit("bad\x7Fbyte"));
    }

    #[Test]
    public function encodeQuotedPrintableEscapesSpecialBytesTrailingWhitespaceAndFoldsLongLines(): void
    {
        $value = "line with trailing space \r\n"
            . "tab\t\r\n"
            . "equals=sign\r\n"
            . str_repeat('a', 100) . "\r\n"
            . "\r\n"
            . "Привет";

        $encoded = HeaderEncoder::encodeQuotedPrintable($value);
        $lines = explode("\r\n", $encoded);

        foreach ($lines as $line) {
            self::assertLessThanOrEqual(76, strlen($line));
        }

        self::assertStringContainsString("space=20\r\n", $encoded);
        self::assertStringContainsString("tab=09\r\n", $encoded);
        self::assertStringContainsString('equals=3Dsign', $encoded);
        self::assertSame($value, quoted_printable_decode($encoded));
    }

    #[Test]
    public function asciiFilenameAndCrlfHelpersCoverBoundaries(): void
    {
        self::assertTrue(HeaderEncoder::isAsciiFilename('report_2026-01.pdf'));
        self::assertTrue(HeaderEncoder::isAsciiFilename(''));
        self::assertFalse(HeaderEncoder::isAsciiFilename('отчёт.pdf'));
        self::assertFalse(HeaderEncoder::isAsciiFilename("report\n.pdf"));
        self::assertFalse(HeaderEncoder::isAsciiFilename("report\x7F.pdf"));
        self::assertSame('plain', HeaderEncoder::normalizeCrlf('plain'));
        self::assertSame("a\r\nb\r\nc", HeaderEncoder::normalizeCrlf("a\rb\nc"));
        self::assertSame('', HeaderEncoder::encodeBase64(''));
        self::assertSame(base64_encode('payload'), HeaderEncoder::encodeBase64('payload'));

        $longEncoded = HeaderEncoder::encodeBase64(str_repeat('x', 200));

        foreach (explode("\r\n", $longEncoded) as $line) {
            self::assertLessThanOrEqual(76, strlen($line));
        }

        self::assertSame(str_repeat('x', 200), base64_decode(str_replace("\r\n", '', $longEncoded), true));
    }
}
