<?php

declare(strict_types=1);

namespace Renesans\Http2\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Http2\Exception\FrameSizeException;
use Renesans\Http2\Exception\ProtocolException;
use Renesans\Http2\Flags;
use Renesans\Http2\Frame;
use Renesans\Http2\FrameCodec;
use Renesans\Http2\FrameType;

final class FrameCodecTest extends TestCase
{
    #[Test]
    public function encodesNineByteHeaderBigEndian(): void
    {
        $frame = new Frame(FrameType::HEADERS->value, Flags::END_HEADERS | Flags::END_STREAM, 0x7FFFFFFF, 'hi');
        $encoded = FrameCodec::encode($frame);
        self::assertSame('00000201057fffffff6869', bin2hex($encoded));
    }

    #[Test]
    public function encodesEmptyPayload(): void
    {
        $frame = new Frame(FrameType::PING->value, 0, 0, '');
        $encoded = FrameCodec::encode($frame);
        self::assertSame('000000060000000000', bin2hex($encoded));
        self::assertEquals($frame, FrameCodec::decode($encoded));
    }

    #[Test]
    public function encodesAndDecodesEmptyPayloadForEveryKnownType(): void
    {
        foreach (FrameType::cases() as $type) {
            $frame = new Frame($type->value, 0, 0, '');
            self::assertEquals($frame, FrameCodec::decode(FrameCodec::encode($frame)));
        }
    }

    #[Test]
    public function encodesAndDecodesAllFlagsAndStreamIds(): void
    {
        $frame = new Frame(FrameType::DATA->value, 0xFF, 0x7FFFFFFF, 'payload');
        $encoded = FrameCodec::encode($frame);
        self::assertSame("\xff", $encoded[4]);
        self::assertEquals($frame, FrameCodec::decode($encoded));
        $stream = unpack('N', $encoded, 5);
        self::assertIsArray($stream);
        self::assertSame(0x7FFFFFFF, $stream[1]);
    }

    /**
     * @return iterable<string, array{0: int}>
     */
    public static function unknownTypes(): iterable
    {
        yield 'type 10' => [10];
        yield 'type 11' => [11];
        yield 'type 100' => [100];
        yield 'type 255' => [255];
    }

    #[Test]
    #[DataProvider('unknownTypes')]
    public function preservesUnknownFrameTypes(int $type): void
    {
        $frame = new Frame($type, 0xAB, 42, 'unknown');
        $decoded = FrameCodec::decode(FrameCodec::encode($frame));
        self::assertSame($type, $decoded->type);
        self::assertSame(0xAB, $decoded->flags);
        self::assertSame(42, $decoded->streamId);
        self::assertSame('unknown', $decoded->payload);
        self::assertNull($decoded->getFrameType());
    }

    #[Test]
    public function decodeIgnoresReservedBitInStreamId(): void
    {
        $raw = hex2bin('000000000080000001');
        self::assertIsString($raw);
        $frame = FrameCodec::decode($raw);
        self::assertSame(1, $frame->streamId);
        self::assertSame(0, $frame->type);
        self::assertSame('', $frame->payload);

        $header = FrameCodec::decodeHeader($raw);
        self::assertSame(['length' => 0, 'type' => 0, 'flags' => 0, 'streamId' => 1], $header);
    }

    #[Test]
    public function decodeHeaderParsesAllFields(): void
    {
        $header = FrameCodec::decodeHeader("\x00\x00\x03\x01\x05\x7f\xff\xff\xff");
        self::assertSame(['length' => 3, 'type' => 1, 'flags' => 5, 'streamId' => 0x7FFFFFFF], $header);
    }

    #[Test]
    public function decodeHeaderRejectsShortHeader(): void
    {
        $this->expectException(ProtocolException::class);
        FrameCodec::decodeHeader('12345678');
    }

    #[Test]
    public function decodeRejectsShortData(): void
    {
        $this->expectException(ProtocolException::class);
        FrameCodec::decode('12345678');
    }

    #[Test]
    public function decodeRejectsTruncatedPayload(): void
    {
        $this->expectException(ProtocolException::class);
        FrameCodec::decode("\x00\x00\x05\x00\x00\x00\x00\x00\x01abc");
    }

    #[Test]
    public function decodeRejectsTrailingBytes(): void
    {
        $this->expectException(ProtocolException::class);
        FrameCodec::decode("\x00\x00\x01\x00\x00\x00\x00\x00\x01ab");
    }

    #[Test]
    public function acceptsMaximumPayloadWithAbsoluteMaxFrameSize(): void
    {
        $payload = str_repeat('x', 0xFFFFFF);
        $frame = new Frame(FrameType::DATA->value, 0, 1, $payload);
        $encoded = FrameCodec::encode($frame);
        self::assertSame(9 + 0xFFFFFF, strlen($encoded));
        self::assertSame("\xff\xff\xff", substr($encoded, 0, 3));
        $decoded = FrameCodec::decode($encoded);
        self::assertSame($payload, $decoded->payload);
    }

    #[Test]
    public function acceptsDefaultMaximumFrameSize(): void
    {
        $payload = str_repeat('a', FrameCodec::DEFAULT_MAX_FRAME_SIZE);
        $frame = new Frame(FrameType::DATA->value, Flags::END_STREAM, 1, $payload);
        $encoded = FrameCodec::encode($frame, FrameCodec::DEFAULT_MAX_FRAME_SIZE);
        self::assertEquals($frame, FrameCodec::decode($encoded));
    }

    #[Test]
    public function rejectsPayloadExceedingProvidedMaxFrameSize(): void
    {
        $frame = new Frame(FrameType::DATA->value, 0, 1, str_repeat('a', 16385));
        $this->expectException(FrameSizeException::class);
        FrameCodec::encode($frame, 16384);
    }

    #[Test]
    public function rejectsNegativeMaxFrameSize(): void
    {
        $this->expectException(InvalidArgumentException::class);
        FrameCodec::encode(new Frame(0, 0, 0, ''), -1);
    }

    #[Test]
    public function rejectsMaxFrameSizeAboveAbsoluteLimit(): void
    {
        $this->expectException(InvalidArgumentException::class);
        FrameCodec::encode(new Frame(0, 0, 0, ''), FrameCodec::MAX_FRAME_SIZE + 1);
    }

    #[Test]
    public function constantsMatchRfc(): void
    {
        self::assertSame(16384, FrameCodec::DEFAULT_MAX_FRAME_SIZE);
        self::assertSame(16777215, FrameCodec::MAX_FRAME_SIZE);
    }
}
