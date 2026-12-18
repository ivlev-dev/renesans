<?php

declare(strict_types=1);

namespace Renesans\Http2\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Http2\Frame;
use Renesans\Http2\FrameCodec;
use Renesans\Http2\FrameParser;

final class FrameStressTest extends TestCase
{
    #[Test]
    public function randomFramesSurviveEncodeParserDecode(): void
    {
        mt_srand(424242);
        $frames = [];
        $stream = '';
        for ($i = 0; $i < 2000; $i++) {
            $payloadLength = mt_rand(0, 250);
            $payload = '';
            for ($j = 0; $j < $payloadLength; $j++) {
                $payload .= chr(mt_rand(0, 255));
            }
            $frame = new Frame(
                mt_rand(0, 255),
                mt_rand(0, 255),
                mt_rand(0, Frame::MAX_STREAM_ID),
                $payload,
            );
            $frames[] = $frame;
            $stream .= FrameCodec::encode($frame);
        }

        $parser = new FrameParser();
        $parsed = [];
        $offset = 0;
        $length = strlen($stream);
        while ($offset < $length) {
            $chunkSize = mt_rand(1, 500);
            $chunk = substr($stream, $offset, $chunkSize);
            $offset += strlen($chunk);
            array_push($parsed, ...$parser->push($chunk));
        }

        self::assertCount(count($frames), $parsed);
        foreach ($frames as $i => $frame) {
            $decoded = $parsed[$i];
            self::assertSame($frame->type, $decoded->type);
            self::assertSame($frame->flags, $decoded->flags);
            self::assertSame($frame->streamId, $decoded->streamId);
            self::assertSame($frame->payload, $decoded->payload);
            self::assertEquals($frame, FrameCodec::decode(FrameCodec::encode($decoded)));
        }
        self::assertSame(0, $parser->getBufferedBytes());
        self::assertFalse($parser->hasBufferedData());
    }

    #[Test]
    public function streamsTenThousandSmallFrames(): void
    {
        $parser = new FrameParser();
        $stream = '';
        for ($i = 0; $i < 10000; $i++) {
            $stream .= FrameCodec::encode(new Frame(
                $i % 10,
                $i % 256,
                $i % 2 === 0 ? 0 : ($i % 100000) + 1,
                $i % 3 === 0 ? 'payload-' . $i : '',
            ));
        }
        $parsed = [];
        $offset = 0;
        $length = strlen($stream);
        while ($offset < $length) {
            $chunk = substr($stream, $offset, 777);
            $offset += strlen($chunk);
            array_push($parsed, ...$parser->push($chunk));
        }
        self::assertCount(10000, $parsed);
        self::assertSame(9999 % 10, $parsed[9999]->type);
        self::assertSame('payload-9999', $parsed[9999]->payload);
        self::assertFalse($parser->hasBufferedData());
    }
}
