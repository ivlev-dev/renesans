<?php

declare(strict_types=1);

namespace Renesans\Http2\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Http2\ErrorCode;
use Renesans\Http2\Exception\ProtocolException;
use Renesans\Http2\Flags;
use Renesans\Http2\Frame;
use Renesans\Http2\FrameCodec;
use Renesans\Http2\FrameType;
use Renesans\Http2\GoAway;
use Renesans\Http2\Ping;
use Renesans\Http2\RstStream;
use Renesans\Http2\WindowUpdate;

final class ControlFramesTest extends TestCase
{
    #[Test]
    public function errorCodeEnumValuesMatchRfc(): void
    {
        self::assertSame(0, ErrorCode::NO_ERROR->value);
        self::assertSame(1, ErrorCode::PROTOCOL_ERROR->value);
        self::assertSame(2, ErrorCode::INTERNAL_ERROR->value);
        self::assertSame(3, ErrorCode::FLOW_CONTROL_ERROR->value);
        self::assertSame(4, ErrorCode::SETTINGS_TIMEOUT->value);
        self::assertSame(5, ErrorCode::STREAM_CLOSED->value);
        self::assertSame(6, ErrorCode::FRAME_SIZE_ERROR->value);
        self::assertSame(7, ErrorCode::REFUSED_STREAM->value);
        self::assertSame(8, ErrorCode::CANCEL->value);
        self::assertSame(9, ErrorCode::COMPRESSION_ERROR->value);
        self::assertSame(10, ErrorCode::CONNECT_ERROR->value);
        self::assertSame(11, ErrorCode::ENHANCE_YOUR_CALM->value);
        self::assertSame(12, ErrorCode::INADEQUATE_SECURITY->value);
        self::assertSame(13, ErrorCode::HTTP_1_1_REQUIRED->value);
        self::assertCount(14, ErrorCode::cases());
    }

    #[Test]
    public function windowUpdateRoundTrip(): void
    {
        $frame = WindowUpdate::encode(5, 123);
        self::assertSame(FrameType::WINDOW_UPDATE->value, $frame->type);
        self::assertSame(5, $frame->streamId);
        self::assertSame('0000007b', bin2hex($frame->payload));
        self::assertSame(['streamId' => 5, 'increment' => 123], WindowUpdate::decode($frame));
        self::assertEquals($frame, FrameCodec::decode(FrameCodec::encode($frame)));
    }

    #[Test]
    public function windowUpdateConnectionLevelAndMaximumIncrement(): void
    {
        $frame = WindowUpdate::encode(0, 0x7FFFFFFF);
        self::assertSame('7fffffff', bin2hex($frame->payload));
        self::assertSame(['streamId' => 0, 'increment' => 0x7FFFFFFF], WindowUpdate::decode($frame));
    }

    #[Test]
    public function windowUpdateDecodeIgnoresReservedBit(): void
    {
        $frame = new Frame(FrameType::WINDOW_UPDATE->value, 0, 3, "\x80\x00\x00\x01");
        self::assertSame(['streamId' => 3, 'increment' => 1], WindowUpdate::decode($frame));
    }

    #[Test]
    public function windowUpdateRejectsZeroIncrementOnDecode(): void
    {
        $frame = new Frame(FrameType::WINDOW_UPDATE->value, 0, 0, "\x00\x00\x00\x00");
        $this->expectException(ProtocolException::class);
        WindowUpdate::decode($frame);
    }

    #[Test]
    public function windowUpdateRejectsZeroIncrementOnEncode(): void
    {
        $this->expectException(InvalidArgumentException::class);
        WindowUpdate::encode(0, 0);
    }

    #[Test]
    public function windowUpdateRejectsIncrementAboveMaximum(): void
    {
        $this->expectException(InvalidArgumentException::class);
        WindowUpdate::encode(0, 0x80000000);
    }

    #[Test]
    public function windowUpdateRejectsInvalidPayloadLength(): void
    {
        $frame = new Frame(FrameType::WINDOW_UPDATE->value, 0, 0, "\x00\x00\x01");
        $this->expectException(ProtocolException::class);
        WindowUpdate::decode($frame);
    }

    #[Test]
    public function windowUpdateRejectsWrongFrameType(): void
    {
        $frame = Frame::settings();
        $this->expectException(ProtocolException::class);
        WindowUpdate::decode($frame);
    }

    #[Test]
    public function windowUpdateEncodeRejectsInvalidStreamId(): void
    {
        $this->expectException(InvalidArgumentException::class);
        WindowUpdate::encode(0x80000000, 1);
    }

    #[Test]
    public function rstStreamRoundTripWithEnum(): void
    {
        $frame = RstStream::encode(7, ErrorCode::CANCEL);
        self::assertSame(FrameType::RST_STREAM->value, $frame->type);
        self::assertSame(7, $frame->streamId);
        self::assertSame(0, $frame->flags);
        self::assertSame('00000008', bin2hex($frame->payload));
        self::assertSame(8, RstStream::decode($frame));
        self::assertEquals($frame, FrameCodec::decode(FrameCodec::encode($frame)));
    }

    #[Test]
    public function rstStreamRoundTripWithUnknownCode(): void
    {
        $frame = RstStream::encode(1, 0xABCD);
        self::assertSame(0xABCD, RstStream::decode($frame));
        $max = RstStream::encode(1, 0xFFFFFFFF);
        self::assertSame(0xFFFFFFFF, RstStream::decode($max));
    }

    #[Test]
    public function rstStreamEncodeRejectsInvalidStreamId(): void
    {
        $this->expectException(InvalidArgumentException::class);
        RstStream::encode(0, ErrorCode::NO_ERROR);
    }

    #[Test]
    public function rstStreamEncodeRejectsInvalidErrorCode(): void
    {
        $this->expectException(InvalidArgumentException::class);
        RstStream::encode(1, -1);
    }

    #[Test]
    public function rstStreamDecodeRejectsZeroStreamId(): void
    {
        $frame = new Frame(FrameType::RST_STREAM->value, 0, 0, "\x00\x00\x00\x00");
        $this->expectException(ProtocolException::class);
        RstStream::decode($frame);
    }

    #[Test]
    public function rstStreamDecodeRejectsInvalidLength(): void
    {
        $frame = new Frame(FrameType::RST_STREAM->value, 0, 1, "\x00\x00\x01");
        $this->expectException(ProtocolException::class);
        RstStream::decode($frame);
    }

    #[Test]
    public function rstStreamDecodeRejectsWrongType(): void
    {
        $frame = Frame::settings();
        $this->expectException(ProtocolException::class);
        RstStream::decode($frame);
    }

    #[Test]
    public function pingRoundTrip(): void
    {
        $opaque = 'abcdefgh';
        $frame = Ping::encode($opaque);
        self::assertSame(FrameType::PING->value, $frame->type);
        self::assertSame(0, $frame->streamId);
        self::assertSame(0, $frame->flags);
        self::assertSame($opaque, $frame->payload);
        self::assertSame(['opaqueData' => $opaque, 'ack' => false], Ping::decode($frame));

        $ack = Ping::encode($opaque, true);
        self::assertSame(Flags::ACK, $ack->flags);
        self::assertSame(['opaqueData' => $opaque, 'ack' => true], Ping::decode($ack));
        self::assertEquals($ack, FrameCodec::decode(FrameCodec::encode($ack)));
    }

    #[Test]
    public function pingEmptyDataIsEncodedAsEightZeros(): void
    {
        $frame = Ping::encode();
        self::assertSame("0000000000000000", bin2hex($frame->payload));
        self::assertSame(['opaqueData' => "\0\0\0\0\0\0\0\0", 'ack' => false], Ping::decode($frame));
    }

    #[Test]
    public function pingRejectsWrongLengthOnEncode(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Ping::encode('1234567');
    }

    #[Test]
    public function pingRejectsTooLongDataOnEncode(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Ping::encode('123456789');
    }

    #[Test]
    public function pingRejectsWrongLengthOnDecode(): void
    {
        $frame = new Frame(FrameType::PING->value, 0, 0, '1234567');
        $this->expectException(ProtocolException::class);
        Ping::decode($frame);
    }

    #[Test]
    public function pingRejectsNonZeroStreamIdOnDecode(): void
    {
        $frame = new Frame(FrameType::PING->value, 0, 1, '12345678');
        $this->expectException(ProtocolException::class);
        Ping::decode($frame);
    }

    #[Test]
    public function pingRejectsWrongType(): void
    {
        $frame = Frame::settings();
        $this->expectException(ProtocolException::class);
        Ping::decode($frame);
    }

    #[Test]
    public function goAwayRoundTrip(): void
    {
        $frame = GoAway::encode(123, ErrorCode::ENHANCE_YOUR_CALM, 'debug info');
        self::assertSame(FrameType::GOAWAY->value, $frame->type);
        self::assertSame(0, $frame->streamId);
        self::assertSame(0, $frame->flags);
        self::assertSame(pack('NN', 123, 11) . 'debug info', $frame->payload);
        self::assertSame(
            ['lastStreamId' => 123, 'errorCode' => 11, 'debugData' => 'debug info'],
            GoAway::decode($frame),
        );
        self::assertEquals($frame, FrameCodec::decode(FrameCodec::encode($frame)));
    }

    #[Test]
    public function goAwayRoundTripWithoutDebugDataAndUnknownCode(): void
    {
        $frame = GoAway::encode(0, 0x12345678);
        self::assertSame('0000000012345678', bin2hex($frame->payload));
        self::assertSame(
            ['lastStreamId' => 0, 'errorCode' => 0x12345678, 'debugData' => ''],
            GoAway::decode($frame),
        );
    }

    #[Test]
    public function goAwayDecodeIgnoresReservedBitInLastStreamId(): void
    {
        $frame = new Frame(FrameType::GOAWAY->value, 0, 0, "\x80\x00\x00\x05\x00\x00\x00\x00");
        $decoded = GoAway::decode($frame);
        self::assertSame(5, $decoded['lastStreamId']);
        self::assertSame(0, $decoded['errorCode']);
        self::assertSame('', $decoded['debugData']);
    }

    #[Test]
    public function goAwayDecodeRejectsShortPayload(): void
    {
        $frame = new Frame(FrameType::GOAWAY->value, 0, 0, str_repeat("\0", 7));
        $this->expectException(ProtocolException::class);
        GoAway::decode($frame);
    }

    #[Test]
    public function goAwayDecodeRejectsNonZeroStreamId(): void
    {
        $frame = new Frame(FrameType::GOAWAY->value, 0, 1, str_repeat("\0", 8));
        $this->expectException(ProtocolException::class);
        GoAway::decode($frame);
    }

    #[Test]
    public function goAwayDecodeRejectsWrongType(): void
    {
        $frame = Frame::settings();
        $this->expectException(ProtocolException::class);
        GoAway::decode($frame);
    }

    #[Test]
    public function goAwayEncodeRejectsInvalidLastStreamId(): void
    {
        $this->expectException(InvalidArgumentException::class);
        GoAway::encode(-1, ErrorCode::NO_ERROR);
    }

    #[Test]
    public function goAwayEncodeRejectsReservedStreamIdBit(): void
    {
        $this->expectException(InvalidArgumentException::class);
        GoAway::encode(0x80000000, ErrorCode::NO_ERROR);
    }

    #[Test]
    public function goAwayEncodeRejectsInvalidErrorCode(): void
    {
        $this->expectException(InvalidArgumentException::class);
        GoAway::encode(0, 0x100000000);
    }
}
