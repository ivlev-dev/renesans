<?php

declare(strict_types=1);

namespace Renesans\Http2\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Http2\Exception\FrameSizeException;
use Renesans\Http2\Frame;
use Renesans\Http2\FrameCodec;
use Renesans\Http2\FrameParser;

final class FrameParserTest extends TestCase
{
    #[Test]
    public function parsesSingleFrameInOnePush(): void
    {
        $parser = new FrameParser();
        $frame = new Frame(0, 0x1, 5, 'hello');
        $frames = $parser->push(FrameCodec::encode($frame));
        self::assertCount(1, $frames);
        self::assertSame($frame->type, $frames[0]->type);
        self::assertSame($frame->flags, $frames[0]->flags);
        self::assertSame($frame->streamId, $frames[0]->streamId);
        self::assertSame($frame->payload, $frames[0]->payload);
        self::assertSame(0, $parser->getBufferedBytes());
        self::assertFalse($parser->hasBufferedData());
    }

    #[Test]
    public function emptyPushReturnsNothing(): void
    {
        $parser = new FrameParser();
        self::assertSame([], $parser->push(''));
        self::assertSame(0, $parser->getBufferedBytes());
        self::assertFalse($parser->hasBufferedData());
    }

    #[Test]
    public function parsesByteByByte(): void
    {
        $parser = new FrameParser();
        $frame = new Frame(1, 0x4, 3, 'header-block');
        $bytes = FrameCodec::encode($frame);
        $collected = [];
        $total = strlen($bytes);
        for ($i = 0; $i < $total; $i++) {
            $chunk = $bytes[$i];
            $result = $parser->push($chunk);
            self::assertLessThanOrEqual(1, count($result));
            if ($i < $total - 1) {
                self::assertSame([], $result);
                self::assertTrue($parser->hasBufferedData());
                self::assertSame($i + 1, $parser->getBufferedBytes());
            } else {
                self::assertCount(1, $result);
            }
            array_push($collected, ...$result);
        }
        self::assertCount(1, $collected);
        self::assertSame($frame->payload, $collected[0]->payload);
        self::assertSame(0, $parser->getBufferedBytes());
    }

    #[Test]
    public function parsesSeveralFramesInSingleChunk(): void
    {
        $parser = new FrameParser();
        $frames = [
            new Frame(0, 0x1, 1, 'one'),
            new Frame(1, 0x4, 1, 'two'),
            new Frame(4, 0x1, 0, ''),
            new Frame(6, 0x0, 0, '12345678'),
        ];
        $stream = '';
        foreach ($frames as $frame) {
            $stream .= FrameCodec::encode($frame);
        }
        $parsed = $parser->push($stream);
        self::assertCount(4, $parsed);
        foreach ($frames as $i => $frame) {
            self::assertSame($frame->type, $parsed[$i]->type);
            self::assertSame($frame->flags, $parsed[$i]->flags);
            self::assertSame($frame->streamId, $parsed[$i]->streamId);
            self::assertSame($frame->payload, $parsed[$i]->payload);
        }
        self::assertSame(0, $parser->getBufferedBytes());
    }

    #[Test]
    public function buffersPartialHeaderAndPayload(): void
    {
        $parser = new FrameParser();
        $frame = new Frame(0, 0, 9, str_repeat('z', 20));
        $encoded = FrameCodec::encode($frame);
        self::assertSame([], $parser->push(substr($encoded, 0, 4)));
        self::assertSame(4, $parser->getBufferedBytes());
        self::assertTrue($parser->hasBufferedData());
        self::assertSame([], $parser->push(substr($encoded, 4, 5)));
        self::assertSame(9, $parser->getBufferedBytes());
        self::assertSame([], $parser->push(substr($encoded, 9, 10)));
        self::assertSame(19, $parser->getBufferedBytes());
        $result = $parser->push(substr($encoded, 19));
        self::assertCount(1, $result);
        self::assertSame($frame->payload, $result[0]->payload);
        self::assertFalse($parser->hasBufferedData());
    }

    #[Test]
    public function buffersTrailingPartialFrameAfterCompleteOnes(): void
    {
        $parser = new FrameParser();
        $first = FrameCodec::encode(new Frame(0, 0, 1, 'first'));
        $second = new Frame(0, 0, 1, 'second-frame');
        $secondBytes = FrameCodec::encode($second);
        $result = $parser->push($first . substr($secondBytes, 0, 11));
        self::assertCount(1, $result);
        self::assertSame('first', $result[0]->payload);
        self::assertTrue($parser->hasBufferedData());
        self::assertSame(11, $parser->getBufferedBytes());
        $result2 = $parser->push(substr($secondBytes, 11));
        self::assertCount(1, $result2);
        self::assertSame($second->payload, $result2[0]->payload);
        self::assertSame(0, $parser->getBufferedBytes());
    }

    #[Test]
    public function randomChunkingProducesSameFrames(): void
    {
        mt_srand(777);
        $frames = [];
        $stream = '';
        for ($i = 0; $i < 200; $i++) {
            $frame = new Frame(
                mt_rand(0, 255),
                mt_rand(0, 255),
                mt_rand(0, 1000),
                substr(str_repeat(chr(mt_rand(0, 255)), 100), 0, mt_rand(0, 100)),
            );
            $frames[] = $frame;
            $stream .= FrameCodec::encode($frame);
        }
        $parser = new FrameParser();
        $parsed = [];
        $offset = 0;
        $length = strlen($stream);
        while ($offset < $length) {
            $chunkSize = mt_rand(1, 80);
            $chunk = substr($stream, $offset, $chunkSize);
            $offset += strlen($chunk);
            array_push($parsed, ...$parser->push($chunk));
        }
        self::assertCount(count($frames), $parsed);
        foreach ($frames as $i => $frame) {
            self::assertSame($frame->type, $parsed[$i]->type);
            self::assertSame($frame->flags, $parsed[$i]->flags);
            self::assertSame($frame->streamId, $parsed[$i]->streamId);
            self::assertSame($frame->payload, $parsed[$i]->payload);
        }
        self::assertSame(0, $parser->getBufferedBytes());
    }

    #[Test]
    public function rejectsFrameExceedingDefaultMaxFrameSize(): void
    {
        $parser = new FrameParser();
        $header = "\x00\x40\x01\x00\x00\x00\x00\x00\x01";
        $this->expectException(FrameSizeException::class);
        $parser->push($header);
    }

    #[Test]
    public function rejectsFrameExceedingCustomMaxFrameSize(): void
    {
        $parser = new FrameParser(50);
        $header = "\x00\x00\x33\x00\x00\x00\x00\x00\x01";
        $this->expectException(FrameSizeException::class);
        $parser->push($header);
    }

    #[Test]
    public function acceptsFrameAtMaxFrameSize(): void
    {
        $parser = new FrameParser(50);
        $frame = new Frame(0, 0, 1, str_repeat('a', 50));
        $result = $parser->push(FrameCodec::encode($frame, 50));
        self::assertCount(1, $result);
        self::assertSame(50, strlen($result[0]->payload));
    }

    #[Test]
    public function rejectsZeroLengthTooLargeHeaderOnlyWhenHeaderArrives(): void
    {
        $parser = new FrameParser(10);
        self::assertSame([], $parser->push("\x00\x00\x0b\x00"));
        self::assertSame(4, $parser->getBufferedBytes());
        $this->expectException(FrameSizeException::class);
        $parser->push("\x00\x00\x00\x00\x01");
    }

    #[Test]
    public function resetClearsBuffer(): void
    {
        $parser = new FrameParser();
        $encoded = FrameCodec::encode(new Frame(0, 0, 1, 'abcdef'));
        $parser->push(substr($encoded, 0, 12));
        self::assertTrue($parser->hasBufferedData());
        self::assertSame(12, $parser->getBufferedBytes());
        $parser->reset();
        self::assertFalse($parser->hasBufferedData());
        self::assertSame(0, $parser->getBufferedBytes());
        $fresh = FrameCodec::encode(new Frame(0, 0, 2, 'ok'));
        $result = $parser->push($fresh);
        self::assertCount(1, $result);
        self::assertSame('ok', $result[0]->payload);
        self::assertSame(2, $result[0]->streamId);
    }

    #[Test]
    public function ignoresReservedBitInStreamId(): void
    {
        $parser = new FrameParser();
        $raw = hex2bin('0000020004800000076869');
        self::assertIsString($raw);
        $result = $parser->push($raw);
        self::assertCount(1, $result);
        self::assertSame(7, $result[0]->streamId);
        self::assertSame('hi', $result[0]->payload);
    }

    #[Test]
    public function rejectsInvalidMaxFrameSizeInConstructor(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new FrameParser(FrameCodec::MAX_FRAME_SIZE + 1);
    }

    #[Test]
    public function handlesLargePayloadFragmentedOneByteAtATime(): void
    {
        $parser = new FrameParser(32768);
        $frame = new Frame(0, 0, 7, \str_repeat('x', 20000));
        $encoded = FrameCodec::encode($frame);
        $complete = null;
        $length = \strlen($encoded);

        for ($i = 0; $i < $length; $i++) {
            $frames = $parser->push($encoded[$i]);

            if ($i < $length - 1) {
                self::assertSame([], $frames);
            } else {
                self::assertCount(1, $frames);
                $complete = $frames[0];
            }
        }

        self::assertNotNull($complete);
        self::assertSame($frame->payload, $complete->payload);
        self::assertSame(0, $parser->getBufferedBytes());
    }

    #[Test]
    public function callbackParseHandlesByteByByteFragmentation(): void
    {
        $parser = new FrameParser();
        $first = FrameCodec::encode(new Frame(1, 4, 3, 'header-block'));
        $second = FrameCodec::encode(new Frame(0, 1, 5, 'data'));
        $wire = $first . $second;
        $collected = [];
        $length = \strlen($wire);

        for ($i = 0; $i < $length; $i++) {
            $parser->parse($wire[$i], static function (
                int $type,
                int $flags,
                int $streamId,
                string $payload,
            ) use (&$collected): bool {
                $collected[] = [$type, $flags, $streamId, $payload];

                return true;
            });
        }

        self::assertSame(
            [
                [1, 4, 3, 'header-block'],
                [0, 1, 5, 'data'],
            ],
            $collected,
        );
        self::assertFalse($parser->hasBufferedData());
    }

    #[Test]
    public function parseStoppedByCallbackPreservesRemainderForNextCall(): void
    {
        $parser = new FrameParser();
        $first = new Frame(0, 1, 1, 'first');
        $second = new Frame(1, 4, 3, 'second');
        $wire = FrameCodec::encode($first) . FrameCodec::encode($second);
        $seen = [];
        $parser->parse($wire, static function (
            int $type,
            int $flags,
            int $streamId,
            string $payload,
        ) use (&$seen): bool {
            $seen[] = [$type, $flags, $streamId, $payload];

            return false;
        });
        self::assertCount(1, $seen);
        self::assertGreaterThan(0, $parser->getBufferedBytes());

        $rest = $parser->push('');
        self::assertCount(1, $rest);
        self::assertSame($second->payload, $rest[0]->payload);
        self::assertSame(0, $parser->getBufferedBytes());
    }

    #[Test]
    public function streamsTenThousandFrames(): void
    {
        $parser = new FrameParser();
        $count = 10000;
        $encoded = '';
        for ($i = 0; $i < $count; $i++) {
            $encoded .= FrameCodec::encode(new Frame(0, $i % 2, $i % 1000, 'p' . ($i % 10)));
        }
        $parsedCount = 0;
        $chunkSize = 4096;
        $length = strlen($encoded);
        for ($offset = 0; $offset < $length; $offset += $chunkSize) {
            $parsedCount += count($parser->push(substr($encoded, $offset, $chunkSize)));
        }
        self::assertSame($count, $parsedCount);
        self::assertFalse($parser->hasBufferedData());
    }
}
