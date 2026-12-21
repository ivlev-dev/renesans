<?php

declare(strict_types=1);

namespace Renesans\Http\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Http\Internal\Http2BodyStream;
use Renesans\Http\Internal\Http2ConnectionError;
use Renesans\Http\Internal\Http2HeaderBlockAssembler;
use Renesans\Http\Internal\Http2Stream;
use Renesans\Http\Internal\Http2StreamRegistry;
use Renesans\Http2\ErrorCode;
use Renesans\Http2\Flags;
use Renesans\Http2\Frame;
use Renesans\Http2\FrameType;
use RuntimeException;

final class Http2InternalComponentsTest extends TestCase
{
    #[Test]
    public function assemblerReturnsSingleFrameBlockImmediately(): void
    {
        $assembler = new Http2HeaderBlockAssembler();
        $frame = new Frame(
            FrameType::HEADERS->value,
            Flags::END_HEADERS | Flags::END_STREAM,
            1,
            'block',
        );

        $result = $assembler->start($frame, 1024);

        $this->assertNull($assembler->pendingStreamId());
        $this->assertSame(['streamId' => 1, 'block' => 'block', 'endStream' => true], $result);
    }

    #[Test]
    public function assemblerStripsPriorityAndPadding(): void
    {
        $assembler = new Http2HeaderBlockAssembler();
        $payload = "\x02" . "\x00\x00\x00\x00\x01" . 'abc' . "\x00\x00";
        $frame = new Frame(
            FrameType::HEADERS->value,
            Flags::END_HEADERS | Flags::PADDED | Flags::PRIORITY,
            3,
            $payload,
        );

        $result = $assembler->start($frame, 1024);

        $this->assertSame(['streamId' => 3, 'block' => 'abc', 'endStream' => false], $result);
    }

    #[Test]
    public function assemblerRejectsInvalidPadding(): void
    {
        $assembler = new Http2HeaderBlockAssembler();
        $frame = new Frame(FrameType::HEADERS->value, Flags::PADDED | Flags::END_HEADERS, 1, "\x05ab");

        try {
            $assembler->start($frame, 1024);
            $this->fail('Expected Http2ConnectionError');
        } catch (Http2ConnectionError $error) {
            $this->assertSame(ErrorCode::PROTOCOL_ERROR, $error->errorCode);
        }
    }

    #[Test]
    public function assemblerConcatenatesContinuationFrames(): void
    {
        $assembler = new Http2HeaderBlockAssembler();
        $first = new Frame(FrameType::HEADERS->value, 0, 5, 'first');
        $middle = new Frame(FrameType::CONTINUATION->value, 0, 5, '-mid-');
        $last = new Frame(FrameType::CONTINUATION->value, Flags::END_HEADERS, 5, 'last');

        $this->assertNull($assembler->start($first, 1024));
        $this->assertSame(5, $assembler->pendingStreamId());
        $this->assertNull($assembler->append($middle, 1024));
        $this->assertSame(5, $assembler->pendingStreamId());
        $this->assertSame(
            ['streamId' => 5, 'block' => 'first-mid-last', 'endStream' => false],
            $assembler->append($last, 1024),
        );
        $this->assertNull($assembler->pendingStreamId());
    }

    #[Test]
    public function assemblerRejectsOversizedBlocks(): void
    {
        $assembler = new Http2HeaderBlockAssembler();
        $first = new Frame(FrameType::HEADERS->value, 0, 1, '12345');

        try {
            $assembler->start($first, 4);
            $this->fail('Expected Http2ConnectionError');
        } catch (Http2ConnectionError $error) {
            $this->assertSame(ErrorCode::ENHANCE_YOUR_CALM, $error->errorCode);
        }

        $this->assertNull($assembler->start(new Frame(FrameType::HEADERS->value, 0, 1, '1234'), 4));

        try {
            $assembler->append(new Frame(FrameType::CONTINUATION->value, Flags::END_HEADERS, 1, '5'), 4);
            $this->fail('Expected Http2ConnectionError');
        } catch (Http2ConnectionError $error) {
            $this->assertSame(ErrorCode::ENHANCE_YOUR_CALM, $error->errorCode);
        }
    }

    #[Test]
    public function assemblerValidatesHeaderListLimits(): void
    {
        $assembler = new Http2HeaderBlockAssembler();
        $headers = [
            [':method', 'GET'],
            ['x-test', 'value'],
        ];

        $this->assertTrue($assembler->fitsHeaderListLimits($headers, 2, 1024));
        $this->assertFalse($assembler->fitsHeaderListLimits($headers, 1, 1024));
        $this->assertFalse($assembler->fitsHeaderListLimits($headers, 2, 84));
        $this->assertTrue($assembler->fitsHeaderListLimits($headers, 2, 85));
    }

    #[Test]
    public function assemblerFlatMethodsMatchFrameMethods(): void
    {
        $assembler = new Http2HeaderBlockAssembler();
        $block = 'stale';
        $endStream = true;
        $completed = $assembler->startFlat(
            3,
            Flags::END_HEADERS | Flags::PADDED | Flags::PRIORITY,
            "\x02" . "\x00\x00\x00\x00\x01" . 'abc' . "\x00\x00",
            1024,
            $block,
            $endStream,
        );

        $this->assertTrue($completed);
        $this->assertSame('abc', $block);
        $this->assertFalse($endStream);
        $this->assertNull($assembler->pendingStreamId());

        $this->assertFalse($assembler->startFlat(5, 0, 'first', 1024, $block, $endStream));
        $this->assertNull($block);
        $this->assertSame(5, $assembler->pendingStreamId());

        $this->assertNull($assembler->appendFlat(0, '-mid-', 1024, $block, $endStream));
        $this->assertNull($block);
        $this->assertSame(5, $assembler->pendingStreamId());

        $streamId = $assembler->appendFlat(Flags::END_HEADERS, 'last', 1024, $block, $endStream);
        $this->assertSame(5, $streamId);
        $this->assertSame('first-mid-last', $block);
        $this->assertFalse($endStream);
        $this->assertNull($assembler->pendingStreamId());
    }

    #[Test]
    public function bodyStreamReportsConsumptionAndDiscardsUnreadOnCloseAndFail(): void
    {
        $events = [];
        $stream = new Http2BodyStream(null, static function (int $bytes) use (&$events): void {
            $events[] = $bytes;
        });
        $stream->push('ab');
        $stream->push('cd');
        $stream->finish();

        $this->assertSame(4, $stream->getUnreadBytes());
        $this->assertSame('ab', $stream->read(3));
        $this->assertSame([2], $events);
        $this->assertSame(2, $stream->getUnreadBytes());
        $this->assertSame('cd', $stream->read(10));
        $this->assertSame([2, 2], $events);
        $this->assertSame('', $stream->read(10));
        $this->assertTrue($stream->eof());
        $this->assertSame(0, $stream->getUnreadBytes());

        $closedEvents = [];
        $closed = new Http2BodyStream(null, static function (int $bytes) use (&$closedEvents): void {
            $closedEvents[] = $bytes;
        });
        $closed->push('unread');
        $closed->close();
        $this->assertSame([6], $closedEvents);
        $this->assertSame(0, $closed->getUnreadBytes());

        $failedEvents = [];
        $failed = new Http2BodyStream(null, static function (int $bytes) use (&$failedEvents): void {
            $failedEvents[] = $bytes;
        });
        $failed->push('buffered');
        $failed->fail(new RuntimeException('boom'));
        $this->assertSame([8], $failedEvents);
        try {
            $failed->read(1);
            $this->fail('Expected exception');
        } catch (RuntimeException $error) {
            $this->assertSame('boom', $error->getMessage());
        }
    }

    #[Test]
    public function bodyStreamConsumesManySmallChunksWithoutKeepingConsumedEntries(): void
    {
        $consumed = 0;
        $stream = new Http2BodyStream(null, static function (int $bytes) use (&$consumed): void {
            $consumed += $bytes;
        });
        $expected = '';

        for ($index = 0; $index < 300; $index++) {
            $chunk = \str_repeat(chr(65 + ($index % 26)), 3);
            $expected .= $chunk;
            $stream->push($chunk);
        }

        $stream->finish();
        $this->assertSame($expected, $stream->getContents());
        $this->assertSame(\strlen($expected), $consumed);
        $this->assertSame(0, $stream->getUnreadBytes());
        $this->assertSame(0, $stream->getMetadata('unread_bytes'));
        $this->assertTrue($stream->eof());
    }

    #[Test]
    public function bodyStreamDrainConsumesAllBufferedData(): void
    {
        $consumed = 0;
        $stream = new Http2BodyStream(null, static function (int $bytes) use (&$consumed): void {
            $consumed += $bytes;
        });
        $stream->push('hello ');
        $stream->push('world');
        $stream->finish();
        $stream->drain();
        $this->assertSame(11, $consumed);
        $this->assertSame(0, $stream->getUnreadBytes());
        $this->assertSame('', $stream->read(4));
    }

    #[Test]
    public function registryTracksStreamsIdsAndIdleState(): void
    {
        $registry = new Http2StreamRegistry();
        $stream = new Http2Stream(1, 65535);
        $other = new Http2Stream(1, 65535);
        $registry->advanceClientStreamId(1);
        $registry->add($stream);

        $this->assertSame($stream, $registry->get(1));
        $this->assertTrue($registry->has(1));
        $this->assertTrue($registry->isIdleStream(3));
        $this->assertFalse($registry->isIdleStream(1));

        $registry->advanceClientStreamId(3);
        $this->assertFalse($registry->isIdleStream(3));
        $this->assertTrue($registry->isIdleStream(5));

        $registry->setLastServerStreamId(Frame::MAX_STREAM_ID - 3);
        $this->assertSame(Frame::MAX_STREAM_ID - 1, $registry->nextServerStreamId());
        $registry->setLastServerStreamId(Frame::MAX_STREAM_ID - 1);
        $this->assertNull($registry->nextServerStreamId());

        $registry->remove($other);
        $this->assertTrue($registry->has(1));
        $registry->remove($stream);
        $this->assertFalse($registry->has(1));
        $this->assertTrue($registry->isEmpty());
    }
}
