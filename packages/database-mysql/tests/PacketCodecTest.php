<?php

declare(strict_types=1);

namespace Renesans\Database\Mysql\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Database\Mysql\Internal\PacketCodec;
use Renesans\Database\Mysql\Internal\Protocol;
use Renesans\Database\Mysql\Internal\ProtocolException;

final class PacketCodecTest extends TestCase
{
    #[Test]
    public function encodesFrameHeaderWithThreeByteLengthAndSequence(): void
    {
        $frame = PacketCodec::encodeFrame('hello', 7);

        self::assertSame("\x05\x00\x00\x07hello", $frame);
        self::assertSame(
            ['length' => 5, 'sequence' => 7],
            PacketCodec::decodeFrameHeader(substr($frame, 0, 4)),
        );
    }

    #[Test]
    public function rejectsOversizedFrame(): void
    {
        $this->expectException(InvalidArgumentException::class);
        PacketCodec::encodeFrame(str_repeat('a', Protocol::MAX_PACKET_LENGTH + 1), 0);
    }

    #[Test]
    public function rejectsInvalidHeaderLength(): void
    {
        $this->expectException(ProtocolException::class);
        PacketCodec::decodeFrameHeader("\x01\x02\x03");
    }

    #[Test]
    public function splitsLongPayloadIntoContinuationPackets(): void
    {
        $payload = str_repeat('a', Protocol::MAX_PACKET_LENGTH) . 'xyz';
        $sequence = 10;
        $frames = PacketCodec::encodePackets($payload, $sequence);

        self::assertCount(2, $frames);
        self::assertSame(12, $sequence);

        $firstHeader = PacketCodec::decodeFrameHeader(substr($frames[0], 0, 4));
        self::assertSame(Protocol::MAX_PACKET_LENGTH, $firstHeader['length']);
        self::assertSame(10, $firstHeader['sequence']);

        $secondHeader = PacketCodec::decodeFrameHeader(substr($frames[1], 0, 4));
        self::assertSame(3, $secondHeader['length']);
        self::assertSame(11, $secondHeader['sequence']);
        self::assertSame('xyz', substr($frames[1], 4));
    }

    #[Test]
    public function appendsEmptyPacketWhenPayloadLengthIsExactMultiple(): void
    {
        $payload = str_repeat('b', Protocol::MAX_PACKET_LENGTH);
        $sequence = 255;
        $frames = PacketCodec::encodePackets($payload, $sequence);

        self::assertCount(2, $frames);
        self::assertSame(1, $sequence);

        $firstHeader = PacketCodec::decodeFrameHeader(substr($frames[0], 0, 4));
        self::assertSame(Protocol::MAX_PACKET_LENGTH, $firstHeader['length']);
        self::assertSame(255, $firstHeader['sequence']);

        $secondHeader = PacketCodec::decodeFrameHeader(substr($frames[1], 0, 4));
        self::assertSame(0, $secondHeader['length']);
        self::assertSame(0, $secondHeader['sequence']);
    }

    #[Test]
    public function encodesEmptyPayloadAsSingleEmptyFrame(): void
    {
        $sequence = 0;
        $frames = PacketCodec::encodePackets('', $sequence);

        self::assertSame(["\x00\x00\x00\x00"], $frames);
        self::assertSame(1, $sequence);
    }

    #[Test]
    public function encodesAndDecodesLengthEncodedIntegersAtBoundaries(): void
    {
        $values = [0, 1, 250, 251, 252, 65535, 65536, 16777215, 16777216, 4294967296, PHP_INT_MAX];

        foreach ($values as $value) {
            $encoded = PacketCodec::encodeLenencInt($value);
            $offset = 0;

            self::assertSame($value, PacketCodec::readLenencInt($encoded, $offset));
            self::assertSame(strlen($encoded), $offset);
        }

        self::assertSame("\xFA", PacketCodec::encodeLenencInt(250));
        self::assertSame("\xFC\xFB\x00", PacketCodec::encodeLenencInt(251));
        self::assertSame("\xFD\x00\x00\x01", PacketCodec::encodeLenencInt(65536));
        self::assertSame("\xFE\x00\x00\x00\x00\x01\x00\x00\x00", PacketCodec::encodeLenencInt(4294967296));
    }

    #[Test]
    public function readsIntegersFromNonZeroOffsets(): void
    {
        $data = "prefix" . PacketCodec::encodeLenencInt(65536) . "middle" . PacketCodec::encodeLenencInt(4294967296);
        $offset = 6;

        self::assertSame(65536, PacketCodec::readLenencInt($data, $offset));
        self::assertSame(10, $offset);
        $offset += 6;
        self::assertSame(4294967296, PacketCodec::readLenencInt($data, $offset));
        self::assertSame(25, $offset);

        $offset = 2;
        self::assertSame(0x1234, PacketCodec::readUnsignedShort("xx\x34\x12yy", $offset));
        self::assertSame(4, $offset);

        $offset = 1;
        self::assertSame(0x12345678, PacketCodec::readUnsignedInt("x\x78\x56\x34\x12", $offset));
        self::assertSame(5, $offset);
    }

    #[Test]
    public function encodesAndDecodesLengthEncodedStringsIncludingNull(): void
    {
        $offset = 0;
        self::assertSame(null, PacketCodec::readLenencString("\xFB", $offset));
        self::assertSame(1, $offset);

        $encoded = PacketCodec::encodeLenencString('hello') . PacketCodec::encodeLenencString('');
        $offset = 0;
        self::assertSame('hello', PacketCodec::readLenencString($encoded, $offset));
        self::assertSame('', PacketCodec::readLenencString($encoded, $offset));
        self::assertSame(strlen($encoded), $offset);
    }

    #[Test]
    public function rejectsTruncatedEncodedValues(): void
    {
        $offset = 0;
        $this->expectException(ProtocolException::class);
        PacketCodec::readLenencString("\x05ab", $offset);
    }
}
