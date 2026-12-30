<?php

declare(strict_types=1);

namespace Renesans\Http2\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Http2\Exception\ProtocolException;
use Renesans\Http2\Flags;
use Renesans\Http2\Frame;
use Renesans\Http2\FrameType;
use Renesans\Http2\Settings;

final class SettingsTest extends TestCase
{
    #[Test]
    public function defaultsMatchRfc(): void
    {
        $settings = new Settings();
        self::assertSame(4096, $settings->headerTableSize);
        self::assertTrue($settings->enablePush);
        self::assertSame(Settings::UNLIMITED, $settings->maxConcurrentStreams);
        self::assertSame(65535, $settings->initialWindowSize);
        self::assertSame(16384, $settings->maxFrameSize);
        self::assertSame(0, $settings->maxHeaderListSize);
    }

    #[Test]
    public function settingIdsMatchRfc(): void
    {
        self::assertSame(1, Settings::HEADER_TABLE_SIZE);
        self::assertSame(2, Settings::ENABLE_PUSH);
        self::assertSame(3, Settings::MAX_CONCURRENT_STREAMS);
        self::assertSame(4, Settings::INITIAL_WINDOW_SIZE);
        self::assertSame(5, Settings::MAX_FRAME_SIZE);
        self::assertSame(6, Settings::MAX_HEADER_LIST_SIZE);
    }

    #[Test]
    public function encodesAllFieldsToFrame(): void
    {
        $settings = new Settings(65536, false, 100, 131072, 32768, 8192);
        $frame = $settings->toFrame();
        self::assertSame(FrameType::SETTINGS->value, $frame->type);
        self::assertSame(0, $frame->streamId);
        self::assertSame(0, $frame->flags);
        self::assertSame(36, strlen($frame->payload));
        self::assertSame(
            '000100010000000200000000000300000064000400020000000500008000000600002000',
            bin2hex($frame->payload),
        );
        self::assertEquals($settings, Settings::fromFrame($frame));
    }

    #[Test]
    public function roundTripsDefaults(): void
    {
        $settings = new Settings();
        $frame = $settings->toFrame();
        self::assertSame(36, strlen($frame->payload));
        self::assertEquals($settings, Settings::fromFrame($frame));
    }

    #[Test]
    public function decodesEmptyPayloadAsDefaults(): void
    {
        $frame = Frame::settings();
        self::assertEquals(new Settings(), Settings::fromFrame($frame));
    }

    #[Test]
    public function encodesAndDecodesAck(): void
    {
        $settings = new Settings(123, false, 5, 1000, 20000, 3000);
        $ack = $settings->toFrame(true);
        self::assertSame(FrameType::SETTINGS->value, $ack->type);
        self::assertSame(0, $ack->streamId);
        self::assertSame(Flags::ACK, $ack->flags);
        self::assertSame('', $ack->payload);
        self::assertTrue(Settings::isAck($ack));
        self::assertFalse(Settings::isAck($settings->toFrame()));
        $this->expectException(ProtocolException::class);
        Settings::fromFrame($ack);
    }

    #[Test]
    public function rejectsNonEmptyAckPayload(): void
    {
        $frame = Frame::settings("\x00\x01\x00\x00\x10\x00", true);
        $this->expectException(ProtocolException::class);
        Settings::fromFrame($frame);
    }

    #[Test]
    public function isAckRejectsWrongType(): void
    {
        $this->expectException(ProtocolException::class);
        Settings::isAck(Frame::ping(str_repeat("\0", 8)));
    }

    #[Test]
    public function fromFrameRejectsWrongType(): void
    {
        $this->expectException(ProtocolException::class);
        Settings::fromFrame(Frame::ping(str_repeat("\0", 8)));
    }

    #[Test]
    public function fromFrameRejectsNonZeroStreamId(): void
    {
        $frame = new Frame(FrameType::SETTINGS->value, 0, 1, '');
        $this->expectException(ProtocolException::class);
        Settings::fromFrame($frame);
    }

    #[Test]
    public function fromFrameRejectsPayloadLengthNotMultipleOfSix(): void
    {
        $frame = Frame::settings("\x00\x01\x00\x00\x10");
        $this->expectException(ProtocolException::class);
        Settings::fromFrame($frame);
    }

    #[Test]
    public function rejectsEnablePushValueOtherThanZeroOrOne(): void
    {
        $frame = Frame::settings(pack('nN', Settings::ENABLE_PUSH, 2));
        $this->expectException(ProtocolException::class);
        Settings::fromFrame($frame);
    }

    #[Test]
    public function acceptsEnablePushZeroAndOne(): void
    {
        $off = Settings::fromFrame(Frame::settings(pack('nN', Settings::ENABLE_PUSH, 0)));
        self::assertFalse($off->enablePush);
        $on = Settings::fromFrame(Frame::settings(pack('nN', Settings::ENABLE_PUSH, 1)));
        self::assertTrue($on->enablePush);
    }

    #[Test]
    public function rejectsInitialWindowSizeAboveTwoTo31MinusOne(): void
    {
        $frame = Frame::settings(pack('nN', Settings::INITIAL_WINDOW_SIZE, 0x80000000));
        $this->expectException(ProtocolException::class);
        Settings::fromFrame($frame);
    }

    #[Test]
    public function acceptsInitialWindowSizeAtMaximum(): void
    {
        $settings = Settings::fromFrame(Frame::settings(pack('nN', Settings::INITIAL_WINDOW_SIZE, 0x7FFFFFFF)));
        self::assertSame(0x7FFFFFFF, $settings->initialWindowSize);
    }

    #[Test]
    public function rejectsMaxFrameSizeTooSmall(): void
    {
        $frame = Frame::settings(pack('nN', Settings::MAX_FRAME_SIZE, 16383));
        $this->expectException(ProtocolException::class);
        Settings::fromFrame($frame);
    }

    #[Test]
    public function rejectsMaxFrameSizeTooLarge(): void
    {
        $frame = Frame::settings(pack('nN', Settings::MAX_FRAME_SIZE, 16777216));
        $this->expectException(ProtocolException::class);
        Settings::fromFrame($frame);
    }

    #[Test]
    public function acceptsMaxFrameSizeBoundaries(): void
    {
        $min = Settings::fromFrame(Frame::settings(pack('nN', Settings::MAX_FRAME_SIZE, 16384)));
        self::assertSame(16384, $min->maxFrameSize);
        $max = Settings::fromFrame(Frame::settings(pack('nN', Settings::MAX_FRAME_SIZE, 16777215)));
        self::assertSame(16777215, $max->maxFrameSize);
    }

    #[Test]
    public function ignoresUnknownSettings(): void
    {
        $payload = pack('nNnN', 0x1234, 777, Settings::HEADER_TABLE_SIZE, 1024);
        $settings = Settings::fromFrame(Frame::settings($payload));
        self::assertSame(1024, $settings->headerTableSize);
        self::assertSame(65535, $settings->initialWindowSize);
    }

    #[Test]
    public function duplicateSettingsUseLastValue(): void
    {
        $payload = pack(
            'nNnNnNnN',
            Settings::HEADER_TABLE_SIZE,
            100,
            Settings::HEADER_TABLE_SIZE,
            200,
            Settings::ENABLE_PUSH,
            0,
            Settings::ENABLE_PUSH,
            1,
        );
        $settings = Settings::fromFrame(Frame::settings($payload));
        self::assertSame(200, $settings->headerTableSize);
        self::assertTrue($settings->enablePush);
    }

    #[Test]
    public function acceptsLargeUnsignedValuesFromWire(): void
    {
        $payload = pack(
            'nNnN',
            Settings::MAX_CONCURRENT_STREAMS,
            0xFFFFFFFF,
            Settings::MAX_HEADER_LIST_SIZE,
            0xFFFFFFFF,
        );
        $settings = Settings::fromFrame(Frame::settings($payload));
        self::assertSame(0xFFFFFFFF, $settings->maxConcurrentStreams);
        self::assertSame(0xFFFFFFFF, $settings->maxHeaderListSize);
        self::assertEquals($settings, Settings::fromFrame($settings->toFrame()));
    }

    #[Test]
    public function rejectsInvalidFrameSizeInConstructor(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Settings(maxFrameSize: 100);
    }

    #[Test]
    public function rejectsInvalidInitialWindowSizeInConstructor(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Settings(initialWindowSize: -1);
    }

    #[Test]
    public function rejectsInvalidHeaderTableSizeInConstructor(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Settings(headerTableSize: -1);
    }
}
