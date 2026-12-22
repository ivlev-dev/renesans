<?php

declare(strict_types=1);

namespace Renesans\Http2\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Http2\Exception\CompressionException;
use Renesans\Http2\Exception\FrameSizeException;
use Renesans\Http2\Exception\Http2Exception;
use Renesans\Http2\Exception\ProtocolException;
use Renesans\Http2\Flags;
use Renesans\Http2\Frame;
use Renesans\Http2\FrameType;

final class FrameTest extends TestCase
{
    #[Test]
    public function exceptionHierarchyIsConsistent(): void
    {
        self::assertInstanceOf(\RuntimeException::class, new Http2Exception());
        self::assertInstanceOf(Http2Exception::class, new ProtocolException());
        self::assertInstanceOf(ProtocolException::class, new FrameSizeException());
        self::assertInstanceOf(Http2Exception::class, new CompressionException());
        self::assertInstanceOf(\RuntimeException::class, new CompressionException());
    }

    #[Test]
    public function frameTypeEnumValuesMatchRfc(): void
    {
        self::assertSame(0, FrameType::DATA->value);
        self::assertSame(1, FrameType::HEADERS->value);
        self::assertSame(2, FrameType::PRIORITY->value);
        self::assertSame(3, FrameType::RST_STREAM->value);
        self::assertSame(4, FrameType::SETTINGS->value);
        self::assertSame(5, FrameType::PUSH_PROMISE->value);
        self::assertSame(6, FrameType::PING->value);
        self::assertSame(7, FrameType::GOAWAY->value);
        self::assertSame(8, FrameType::WINDOW_UPDATE->value);
        self::assertSame(9, FrameType::CONTINUATION->value);
        foreach (self::unknownFrameTypes() as $unknownType) {
            self::assertNull(FrameType::tryFrom($unknownType));
        }
    }

    #[Test]
    public function flagsConstantsMatchRfc(): void
    {
        self::assertSame(0x1, Flags::END_STREAM);
        self::assertSame(0x1, Flags::ACK);
        self::assertSame(0x4, Flags::END_HEADERS);
        self::assertSame(0x8, Flags::PADDED);
        self::assertSame(0x20, Flags::PRIORITY);
    }

    #[Test]
    public function frameExposesPropertiesAndHelpers(): void
    {
        $frame = new Frame(FrameType::HEADERS->value, Flags::END_HEADERS | Flags::END_STREAM, 3, 'abc');
        self::assertSame(1, $frame->type);
        self::assertSame(0x5, $frame->flags);
        self::assertSame(3, $frame->streamId);
        self::assertSame('abc', $frame->payload);
        self::assertTrue($frame->is(FrameType::HEADERS));
        self::assertFalse($frame->is(FrameType::DATA));
        self::assertTrue($frame->hasFlag(Flags::END_HEADERS));
        self::assertTrue($frame->hasFlag(Flags::END_STREAM));
        self::assertFalse($frame->hasFlag(Flags::PADDED));
        self::assertSame(FrameType::HEADERS, $frame->getFrameType());
    }

    #[Test]
    public function unknownFrameTypeIsPreserved(): void
    {
        $frame = new Frame(200, 0xFF, 0, '');
        self::assertSame(200, $frame->type);
        self::assertSame(0xFF, $frame->flags);
        self::assertNull($frame->getFrameType());
        self::assertFalse($frame->is(FrameType::DATA));
    }

    #[Test]
    public function frameHelpersBuildValidFrames(): void
    {
        $data = Frame::data(5, 'body', true);
        self::assertSame(FrameType::DATA->value, $data->type);
        self::assertSame(Flags::END_STREAM, $data->flags);
        self::assertSame(5, $data->streamId);
        self::assertSame('body', $data->payload);

        $headers = Frame::headers(5, 'hp', Flags::END_HEADERS);
        self::assertSame(FrameType::HEADERS->value, $headers->type);
        self::assertSame(Flags::END_HEADERS, $headers->flags);
        self::assertSame(5, $headers->streamId);

        $settings = Frame::settings();
        self::assertSame(FrameType::SETTINGS->value, $settings->type);
        self::assertSame(0, $settings->flags);
        self::assertSame(0, $settings->streamId);
        self::assertSame('', $settings->payload);
        self::assertTrue(Frame::settings('', true)->hasFlag(Flags::ACK));

        $ping = Frame::ping('12345678', true);
        self::assertSame(FrameType::PING->value, $ping->type);
        self::assertSame(Flags::ACK, $ping->flags);
        self::assertSame('12345678', $ping->payload);

        $goAway = Frame::goAway(str_repeat("\0", 8));
        self::assertSame(FrameType::GOAWAY->value, $goAway->type);
        self::assertSame(0, $goAway->streamId);

        $rst = Frame::rstStream(7, str_repeat("\0", 4));
        self::assertSame(FrameType::RST_STREAM->value, $rst->type);
        self::assertSame(7, $rst->streamId);

        $window = Frame::windowUpdate(7, str_repeat("\0", 4));
        self::assertSame(FrameType::WINDOW_UPDATE->value, $window->type);
        self::assertSame(7, $window->streamId);
    }

    #[Test]
    public function pushPromiseHelperPrependsPromisedStreamId(): void
    {
        $frame = Frame::pushPromise(3, 4, 'block', Flags::END_HEADERS);
        self::assertSame(FrameType::PUSH_PROMISE->value, $frame->type);
        self::assertSame(Flags::END_HEADERS, $frame->flags);
        self::assertSame(3, $frame->streamId);
        self::assertSame(\pack('N', 4) . 'block', $frame->payload);
    }

    #[Test]
    public function pushPromiseHelperRejectsInvalidPromisedStreamId(): void
    {
        foreach ([0, 1, 3, -2, Frame::MAX_STREAM_ID + 1] as $promisedStreamId) {
            try {
                Frame::pushPromise(1, $promisedStreamId, 'block');
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function rejectsInvalidType(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Frame(-1, 0, 0, '');
    }

    #[Test]
    public function rejectsTypeAbove255(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Frame(256, 0, 0, '');
    }

    #[Test]
    public function rejectsInvalidFlags(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Frame(0, 256, 0, '');
    }

    #[Test]
    public function rejectsNegativeFlags(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Frame(0, -1, 0, '');
    }

    #[Test]
    public function rejectsNegativeStreamId(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Frame(0, 0, -1, '');
    }

    #[Test]
    public function rejectsStreamIdWithReservedBitSet(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Frame(0, 0, 0x80000000, '');
    }

    #[Test]
    public function acceptsMaximumStreamId(): void
    {
        $frame = new Frame(0, 0, 0x7FFFFFFF, '');
        self::assertSame(0x7FFFFFFF, $frame->streamId);
    }

    #[Test]
    public function rejectsPayloadAbove24BitLimit(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Frame(0, 0, 0, str_repeat("\0", 0x1000000));
    }

    /**
     * @return list<int>
     */
    private static function unknownFrameTypes(): array
    {
        return [10, 255];
    }
}
