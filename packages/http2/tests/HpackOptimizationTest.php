<?php

declare(strict_types=1);

namespace Renesans\Http2\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Http2\Connection\HpackBlockScanner;
use Renesans\Http2\ErrorCode;
use Renesans\Http2\Exception\CompressionException;
use Renesans\Http2\Exception\HeaderListLimitException;
use Renesans\Http2\Hpack\HpackDecoder;
use Renesans\Http2\Hpack\HpackEncoder;
use Renesans\Http2\Hpack\HpackHuffman;
use Renesans\Http2\Connection\ConnectionError;

final class HpackOptimizationTest extends TestCase
{
    #[Test]
    public function decoderRollsBackEvictionsClearsVariablesAndSizeUpdatesOnError(): void
    {
        $decoder = new HpackDecoder(80);
        self::assertSame(
            [['a', 'b'], ['c', 'd']],
            $decoder->decode("\x40\x01a\x01b\x40\x01c\x01d"),
        );
        $before = $decoder->getDynamicTable();
        $sizeBefore = $decoder->getTableSize();
        $maxBefore = $decoder->getMaxTableSize();
        $countBefore = $decoder->getLastHeaderCount();
        $headerSizeBefore = $decoder->getLastHeaderSize();

        $broken = "\x20"
            . "\x40\x01x\x01y"
            . "\x40\x03big\x50" . \str_repeat('z', 80)
            . "\x7f";
        try {
            $decoder->decode($broken);
            self::fail('Expected truncated integer error');
        } catch (CompressionException) {
            self::assertSame($before, $decoder->getDynamicTable());
            self::assertSame($sizeBefore, $decoder->getTableSize());
            self::assertSame($maxBefore, $decoder->getMaxTableSize());
            self::assertSame($countBefore, $decoder->getLastHeaderCount());
            self::assertSame($headerSizeBefore, $decoder->getLastHeaderSize());
        }

        self::assertSame([['c', 'd']], $decoder->decode("\xbe"));
    }

    #[Test]
    public function decoderPrunesEvictedEntriesAfterSuccessfulBlocks(): void
    {
        $decoder = new HpackDecoder(80);
        $blocks = [
            "\x40\x01a\x01b\x40\x01c\x01d",
            "\x40\x01x\x01y",
            "\x40\x01p\x01q",
            "\x40\x01r\x01s\x40\x03big\x50" . \str_repeat('z', 80),
            "\x40\x01a\x01b\x40\x01c\x01d",
        ];

        foreach ($blocks as $block) {
            $headers = $decoder->decode($block);
            self::assertNotEmpty($headers);
            $table = $decoder->getDynamicTable();
            $property = new \ReflectionProperty(HpackDecoder::class, 'entries');
            /** @var array<int, array{0: string, 1: string, 2: int}> $entries */
            $entries = $property->getValue($decoder);
            self::assertCount(\count($table), $entries);
        }
    }

    #[Test]
    public function decoderLimitExceptionExposesKindAndRollsBackTable(): void
    {
        $decoder = new HpackDecoder(4096, 2, 0);
        self::assertSame([['a', 'b']], $decoder->decode("\x40\x01a\x01b"));
        $tableBefore = $decoder->getDynamicTable();
        $sizeBefore = $decoder->getTableSize();
        $countBefore = $decoder->getLastHeaderCount();
        $headerSizeBefore = $decoder->getLastHeaderSize();

        try {
            $decoder->decode("\x40\x01c\x01d\x40\x01e\x01f\x40\x01g\x01h");
            self::fail('Expected header count limit exception');
        } catch (HeaderListLimitException $error) {
            self::assertInstanceOf(CompressionException::class, $error);
            self::assertTrue($error->countExceeded);
            self::assertSame('HPACK header count exceeds limit', $error->getMessage());
            self::assertSame($tableBefore, $decoder->getDynamicTable());
            self::assertSame($sizeBefore, $decoder->getTableSize());
            self::assertSame($countBefore, $decoder->getLastHeaderCount());
            self::assertSame($headerSizeBefore, $decoder->getLastHeaderSize());
        }

        $sizeLimited = new HpackDecoder(4096, 0, 10);
        try {
            $sizeLimited->decode("\x82");
            self::fail('Expected header list size limit exception');
        } catch (HeaderListLimitException $error) {
            self::assertFalse($error->countExceeded);
            self::assertSame('HPACK header list size exceeds limit', $error->getMessage());
        }
    }

    #[Test]
    public function huffmanDecodeSliceMatchesDecodeForCachedAndUncachedLengths(): void
    {
        foreach ([0, 1, 7, 128, 8000] as $length) {
            $payload = \str_repeat('abcdefghij', \intdiv($length, 10)) . \substr('abcdefghij', 0, $length % 10);
            $encoded = HpackHuffman::encode($payload);
            $wrapped = 'PREFIX' . $encoded . 'SUFFIX';

            self::assertSame(
                $payload,
                HpackHuffman::decodeSlice($wrapped, 6, \strlen($encoded)),
            );
            self::assertSame($payload, HpackHuffman::decode($encoded));
        }

        try {
            HpackHuffman::decodeSlice('xx' . "\xff" . 'yy', 2, 1);
            self::fail('Invalid Huffman padding must be rejected');
        } catch (CompressionException) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function scannerTracksDynamicTableEvictionsAndMatchesDecoderLimits(): void
    {
        $encoder = new HpackEncoder(128);
        $decoder = new HpackDecoder(128);
        $regexHeaders = [];
        for ($i = 0; $i < 60; $i++) {
            $headers = [
                ['x-series-' . ($i % 5), 'value-' . $i],
                ['x-named', 'v' . ($i % 7)],
            ];
            $block = $encoder->encode($headers);
            HpackBlockScanner::validate($block, 1024, 0, $decoder);
            HpackBlockScanner::validate($block, 1024);
            $decoded = $decoder->decode($block);
            self::assertSame($headers, $decoded);
            $regexHeaders[] = $block;
        }

        $first = $regexHeaders[0];
        $truncated = \substr($first, 0, -1);
        try {
            HpackBlockScanner::validate($truncated, 100);
            self::fail('Expected compression error for truncated block');
        } catch (ConnectionError $error) {
            self::assertSame(ErrorCode::COMPRESSION_ERROR, $error->errorCode);
        }

        try {
            HpackBlockScanner::validate(\str_repeat("\x82", 4), 3);
            self::fail('Expected header count limit error');
        } catch (ConnectionError $error) {
            self::assertSame(ErrorCode::ENHANCE_YOUR_CALM, $error->errorCode);
        }
    }
}
