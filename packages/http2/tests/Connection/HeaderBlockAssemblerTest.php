<?php

declare(strict_types=1);

namespace Renesans\Http2\Tests\Connection;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Http2\Connection\ConnectionError;
use Renesans\Http2\Connection\HeaderBlockAssembler;
use Renesans\Http2\Connection\HeaderBlockType;
use Renesans\Http2\ErrorCode;
use Renesans\Http2\Flags;
use Renesans\Http2\Frame;
use Renesans\Http2\FrameType;

final class HeaderBlockAssemblerTest extends TestCase
{
    #[Test]
    public function parsesHeadersPriorityPaddingAndEndStream(): void
    {
        $assembler = new HeaderBlockAssembler();
        $payload = "\x02" . \pack('NC', 0x80000003, 15) . 'block' . "\x00\x00";
        $frame = new Frame(
            FrameType::HEADERS->value,
            Flags::END_HEADERS | Flags::END_STREAM | Flags::PADDED | Flags::PRIORITY,
            1,
            $payload,
        );

        $block = $assembler->startFrame($frame, 1024);
        self::assertNotNull($block);
        self::assertSame(1, $block->streamId);
        self::assertSame('block', $block->block);
        self::assertTrue($block->endStream);
        self::assertSame(HeaderBlockType::Headers, $block->type);
        self::assertNull($block->promisedStreamId);
        self::assertNull($assembler->pendingStreamId());
        self::assertSame(false, $assembler->hasPending());

        $priority = $assembler->lastPriority();
        self::assertNotNull($priority);
        self::assertSame(3, $priority['dependency']);
        self::assertSame(16, $priority['weight']);
        self::assertTrue($priority['exclusive']);
    }

    #[Test]
    public function assemblesHeadersAcrossContinuationFrames(): void
    {
        $assembler = new HeaderBlockAssembler();
        self::assertNull($assembler->startFrame(
            new Frame(FrameType::HEADERS->value, 0, 5, 'first'),
            1024,
        ));
        self::assertSame(5, $assembler->pendingStreamId());
        self::assertSame(HeaderBlockType::Headers, $assembler->pendingType());
        self::assertNull($assembler->appendFrame(
            new Frame(FrameType::CONTINUATION->value, 0, 5, '-mid-'),
            1024,
        ));
        self::assertSame(1, $assembler->pendingContinuationFrames());

        $complete = $assembler->appendFrame(
            new Frame(FrameType::CONTINUATION->value, Flags::END_HEADERS, 5, 'last'),
            1024,
        );
        self::assertNotNull($complete);
        self::assertSame(5, $complete->streamId);
        self::assertSame('first-mid-last', $complete->block);
        self::assertFalse($complete->endStream);
        self::assertNull($assembler->pendingStreamId());
        self::assertSame(0, $assembler->pendingContinuationFrames());
    }

    #[Test]
    public function assemblesPushPromiseBlocksAndRejectsInvalidIdentifiers(): void
    {
        $assembler = new HeaderBlockAssembler();
        self::assertNull($assembler->startFrame(
            new Frame(FrameType::PUSH_PROMISE->value, 0, 1, \pack('N', 2) . 'part1'),
            1024,
        ));
        self::assertSame(HeaderBlockType::PushPromise, $assembler->pendingType());
        self::assertSame(2, $assembler->pendingPromisedStreamId());

        $complete = $assembler->appendFrame(
            new Frame(FrameType::CONTINUATION->value, Flags::END_HEADERS, 1, 'part2'),
            1024,
        );
        self::assertNotNull($complete);
        self::assertSame(HeaderBlockType::PushPromise, $complete->type);
        self::assertSame(2, $complete->promisedStreamId);
        self::assertSame('part1part2', $complete->block);
        self::assertFalse($complete->endStream);

        $immediate = $assembler->startFrame(
            new Frame(FrameType::PUSH_PROMISE->value, Flags::END_HEADERS | Flags::PADDED, 1, "\x01" . \pack('N', 4) . 'block' . "\x00"),
            1024,
        );
        self::assertNotNull($immediate);
        self::assertSame(4, $immediate->promisedStreamId);
        self::assertSame('block', $immediate->block);

        $invalidPayloads = [
            [Flags::END_HEADERS, \pack('N', 3) . 'block'],
            [Flags::END_HEADERS, 'ab'],
            [Flags::END_HEADERS | Flags::PADDED, "\x05" . \pack('N', 2) . 'x'],
            [Flags::PADDED, ''],
        ];

        foreach ($invalidPayloads as [$flags, $payload]) {
            try {
                $assembler->startFrame(new Frame(FrameType::PUSH_PROMISE->value, $flags, 1, $payload), 1024);
                self::fail('Expected ConnectionError');
            } catch (ConnectionError $error) {
                self::assertSame(ErrorCode::PROTOCOL_ERROR, $error->errorCode);
            }
        }
    }

    #[Test]
    public function rejectsNewHeaderBlocksWhileContinuationIsPending(): void
    {
        $assembler = new HeaderBlockAssembler();
        $headers = new Frame(FrameType::HEADERS->value, 0, 5, 'first');
        self::assertNull($assembler->startFrame($headers, 1024));

        foreach ([
            new Frame(FrameType::HEADERS->value, Flags::END_HEADERS, 7, 'second'),
            new Frame(FrameType::PUSH_PROMISE->value, Flags::END_HEADERS, 5, \pack('N', 2) . 'push'),
        ] as $frame) {
            try {
                $assembler->startFrame($frame, 1024);
                self::fail('Expected pending header block error');
            } catch (ConnectionError $error) {
                self::assertSame(ErrorCode::PROTOCOL_ERROR, $error->errorCode);
            }
        }

        self::assertSame(5, $assembler->pendingStreamId());
        $complete = $assembler->appendFrame(
            new Frame(FrameType::CONTINUATION->value, Flags::END_HEADERS, 5, 'last'),
            1024,
        );
        self::assertNotNull($complete);
        self::assertSame('firstlast', $complete->block);
    }

    #[Test]
    public function pushPromiseIgnoresReservedBitAndEnforcesStreamIdRange(): void
    {
        $assembler = new HeaderBlockAssembler();
        $reserved = $assembler->startFrame(
            new Frame(FrameType::PUSH_PROMISE->value, Flags::END_HEADERS, 1, \pack('N', 0x80000002) . 'block'),
            1024,
        );
        self::assertNotNull($reserved);
        self::assertSame(2, $reserved->promisedStreamId);

        $max = $assembler->startFrame(
            new Frame(FrameType::PUSH_PROMISE->value, Flags::END_HEADERS, 1, \pack('N', 0xFFFFFFFE) . 'block'),
            1024,
        );
        self::assertNotNull($max);
        self::assertSame(Frame::MAX_STREAM_ID & ~1, $max->promisedStreamId);

        foreach ([0x80000000, 0x80000001] as $invalidId) {
            try {
                $assembler->startFrame(
                    new Frame(FrameType::PUSH_PROMISE->value, Flags::END_HEADERS, 1, \pack('N', $invalidId) . 'block'),
                    1024,
                );
                self::fail('Expected invalid promised stream error');
            } catch (ConnectionError $error) {
                self::assertSame(ErrorCode::PROTOCOL_ERROR, $error->errorCode);
            }
        }
    }

    #[Test]
    public function rejectsHeadersPrioritySelfDependency(): void
    {
        $assembler = new HeaderBlockAssembler();
        $frame = new Frame(
            FrameType::HEADERS->value,
            Flags::END_HEADERS | Flags::PRIORITY,
            1,
            \pack('NC', 1, 0) . 'block',
        );

        try {
            $assembler->startFrame($frame, 1024);
            self::fail('Expected self dependency error');
        } catch (ConnectionError $error) {
            self::assertSame(ErrorCode::PROTOCOL_ERROR, $error->errorCode);
            self::assertSame(1, $error->streamId);
            self::assertTrue($error->streamError);
        }
    }

    #[Test]
    public function enforcesContinuationCountBlockLimitAndReset(): void
    {
        $assembler = new HeaderBlockAssembler(2);
        self::assertNull($assembler->startFrame(new Frame(FrameType::HEADERS->value, 0, 1, 'ab'), 1024));
        self::assertNull($assembler->appendFrame(new Frame(FrameType::CONTINUATION->value, 0, 1, 'cd'), 1024));
        self::assertNull($assembler->appendFrame(new Frame(FrameType::CONTINUATION->value, 0, 1, 'ef'), 1024));

        try {
            $assembler->appendFrame(new Frame(FrameType::CONTINUATION->value, Flags::END_HEADERS, 1, 'gh'), 1024);
            self::fail('Expected too many continuation error');
        } catch (ConnectionError $error) {
            self::assertSame(ErrorCode::ENHANCE_YOUR_CALM, $error->errorCode);
        }

        $assembler->reset();
        self::assertNull($assembler->pendingStreamId());

        try {
            $assembler->startFrame(new Frame(FrameType::HEADERS->value, Flags::END_HEADERS, 1, '12345'), 4);
            self::fail('Expected oversized header block');
        } catch (ConnectionError $error) {
            self::assertSame(ErrorCode::ENHANCE_YOUR_CALM, $error->errorCode);
        }

        $assembler->reset();

        try {
            $assembler->startFrame(new Frame(FrameType::HEADERS->value, Flags::PADDED | Flags::END_HEADERS, 1, "\x05ab"), 1024);
            self::fail('Expected invalid padding');
        } catch (ConnectionError $error) {
            self::assertSame(ErrorCode::PROTOCOL_ERROR, $error->errorCode);
        }

        $assembler->reset();

        try {
            $assembler->appendFrame(new Frame(FrameType::CONTINUATION->value, Flags::END_HEADERS, 1, 'x'), 1024);
            self::fail('Expected unexpected continuation');
        } catch (ConnectionError $error) {
            self::assertSame(ErrorCode::PROTOCOL_ERROR, $error->errorCode);
        }

        self::assertTrue($assembler->fitsHeaderListLimits([[':method', 'GET'], ['x-test', 'value']], 2, 85));
        self::assertFalse($assembler->fitsHeaderListLimits([[':method', 'GET'], ['x-test', 'value']], 2, 84));
        self::assertFalse($assembler->fitsHeaderListLimits([[':method', 'GET'], ['x-test', 'value']], 1, 1024));
    }
}
