<?php

declare(strict_types=1);

namespace Renesans\Http2\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Http2\Exception\FrameSizeException;
use Renesans\Http2\Frame;
use Renesans\Http2\FrameCodec;
use Renesans\Http2\FrameParser;
use Renesans\Http2\Hpack\HpackDecoder;
use Renesans\Http2\Hpack\HpackEncoder;
use Renesans\Http2\Server\RequestHead;
use Renesans\Http2\Server\RequestHeaderValidator;

final class FastPathTest extends TestCase
{
    #[Test]
    public function parserFlatCallbackMatchesBufferedParsing(): void
    {
        $frames = [];
        $wire = '';
        for ($i = 0; $i < 40; $i++) {
            $frame = new Frame(
                $i % 10,
                $i % 256,
                $i === 0 ? 0 : $i * 2 + 1,
                $i % 3 === 0 ? '' : str_repeat(chr($i), ($i % 17) + 1),
            );
            $frames[] = $frame;
            $wire .= FrameCodec::encode($frame);
        }

        $parser = new FrameParser();
        $collected = [];
        $offset = 0;
        $length = \strlen($wire);

        while ($offset < $length) {
            $chunk = \substr($wire, $offset, 37);
            $offset += \strlen($chunk);
            $parser->parse($chunk, static function (int $type, int $flags, int $streamId, string $payload) use (&$collected): bool {
                $collected[] = [$type, $flags, $streamId, $payload];

                return true;
            });
        }

        self::assertCount(\count($frames), $collected);
        foreach ($frames as $i => $frame) {
            self::assertSame([$frame->type, $frame->flags, $frame->streamId, $frame->payload], $collected[$i]);
        }
        self::assertSame(0, $parser->getBufferedBytes());
        self::assertFalse($parser->hasBufferedData());
    }

    #[Test]
    public function parserFlatCallbackStopsWhenCallbackReturnsFalse(): void
    {
        $first = new Frame(0, 1, 1, 'first');
        $second = new Frame(1, 4, 3, 'second');
        $secondBytes = FrameCodec::encode($second);
        $parser = new FrameParser();
        $seen = [];

        $parser->parse(FrameCodec::encode($first) . $secondBytes, static function (
            int $type,
            int $flags,
            int $streamId,
            string $payload,
        ) use (&$seen): bool {
            $seen[] = [$type, $flags, $streamId, $payload];

            return false;
        });

        self::assertSame([[$first->type, $first->flags, $first->streamId, $first->payload]], $seen);
        self::assertSame(\strlen($secondBytes), $parser->getBufferedBytes());
        self::assertTrue($parser->hasBufferedData());
    }

    #[Test]
    public function parserFlatCallbackRejectsOversizedFrameWithoutInvokingCallback(): void
    {
        $parser = new FrameParser(10);
        $called = false;

        try {
            $parser->parse("\x00\x00\x0b\x00\x00\x00\x00\x00\x01", static function () use (&$called): bool {
                $called = true;

                return true;
            });
            self::fail('Expected FrameSizeException');
        } catch (FrameSizeException) {
            self::assertFalse($called);
            self::assertSame(9, $parser->getBufferedBytes());
        }
    }

    #[Test]
    public function encoderHeaderApiMatchesBatchEncoding(): void
    {
        $headers = [
            [':method', 'POST'],
            [':scheme', 'https'],
            [':path', '/fast/path'],
            [':authority', 'example.test'],
            ['cookie', 'session=abc; theme=dark'],
            ['x-custom', 'value'],
            ['x-custom', 'value'],
            ['x-empty', ''],
        ];

        $batch = new HpackEncoder(256);
        $streaming = new HpackEncoder(256);
        $expected = $batch->encode($headers);
        $actual = $streaming->beginBlock();

        foreach ($headers as [$name, $value]) {
            $actual .= $streaming->encodeHeader($name, $value);
        }

        self::assertSame($expected, $actual);
        self::assertSame($batch->getDynamicTable(), $streaming->getDynamicTable());
        self::assertSame($batch->getTableSize(), $streaming->getTableSize());
    }

    #[Test]
    public function encoderHeaderAloneEmitsPendingSizeUpdate(): void
    {
        $encoder = new HpackEncoder(0);
        $single = $encoder->encodeHeader(':method', 'GET');
        $expected = (new HpackEncoder(0))->encode([[':method', 'GET']]);

        self::assertSame($expected, $single);
        self::assertSame("\x20\x82", $single);
    }

    #[Test]
    public function decoderReportsHeaderListStatsForStaticDynamicAndLiteralEntries(): void
    {
        $encoder = new HpackEncoder();
        $decoder = new HpackDecoder();
        $headers = [
            [':method', 'GET'],
            [':scheme', 'https'],
            [':path', '/api/items?page=2'],
            [':authority', 'example.test'],
            ['cookie', 'a=b; c=d'],
            ['x-custom', 'value'],
            ['x-custom', 'value'],
        ];

        $decoded = $decoder->decode($encoder->encode($headers));
        self::assertSame($headers, $decoded);
        $expectedSize = 0;
        foreach ($headers as [$name, $value]) {
            $expectedSize += \strlen($name) + \strlen($value) + 32;
        }
        self::assertSame(\count($headers), $decoder->getLastHeaderCount());
        self::assertSame($expectedSize, $decoder->getLastHeaderSize());

        $decoder->decode('');
        self::assertSame(0, $decoder->getLastHeaderCount());
        self::assertSame(0, $decoder->getLastHeaderSize());
    }

    #[Test]
    public function validatorExposesNormalizedContentLengthWithoutRescanning(): void
    {
        $head = RequestHeaderValidator::validate([
            [':method', 'POST'],
            [':scheme', 'http'],
            [':authority', 'example.test'],
            [':path', '/'],
            ['content-length', '0005'],
        ]);

        $firstLength = $head->getContentLength();
        $secondLength = $head->getContentLength();
        self::assertSame(5, $firstLength);
        self::assertSame(5, $secondLength);

        $direct = new RequestHead('GET', 'http', 'example.test', '/', [['content-length', '0007']]);
        $firstDirectLength = $direct->getContentLength();
        $secondDirectLength = $direct->getContentLength();
        self::assertSame(7, $firstDirectLength);
        self::assertSame(7, $secondDirectLength);
    }
}
