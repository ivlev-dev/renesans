<?php

declare(strict_types=1);

namespace Renesans\Quic\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Quic\ConnectionId;
use Renesans\Quic\PacketNumber;
use Renesans\Quic\QuicException;
use Renesans\Quic\VarInt;

final class VarIntTest extends TestCase
{
    /**
     * @return list<array{int, string}>
     */
    public static function vectors(): array
    {
        return [
            [0, "\x00"],
            [63, "\x3f"],
            [64, "\x40\x40"],
            [16383, "\x7f\xff"],
            [16384, "\x80\x00\x40\x00"],
            [1_073_741_823, "\xbf\xff\xff\xff"],
            [1_073_741_824, "\xc0\x00\x00\x00\x40\x00\x00\x00"],
            [VarInt::MAX, "\xff\xff\xff\xff\xff\xff\xff\xff"],
        ];
    }

    #[Test]
    #[DataProvider('vectors')]
    public function encodesAndDecodesRfc9000Varints(int $value, string $wire): void
    {
        self::assertSame($wire, VarInt::encode($value));

        $offset = 0;
        self::assertSame($value, VarInt::decode($wire, $offset));
        self::assertSame(\strlen($wire), $offset);

        $read = VarInt::read($wire, 0);
        self::assertSame($value, $read['value']);
        self::assertSame(\strlen($wire), $read['next']);
    }

    #[Test]
    public function decodesAtNonZeroOffsetAndRejectsInvalidInput(): void
    {
        $data = 'x' . VarInt::encode(494_878_333) . 'y';
        $offset = 1;
        self::assertSame(494_878_333, VarInt::decode($data, $offset));
        self::assertSame(5, $offset);

        try {
            VarInt::encode(-1);
            self::fail('Negative varint must fail');
        } catch (\InvalidArgumentException) {
        }

        try {
            VarInt::encode(VarInt::MAX + 1);
            self::fail('Overflow varint must fail');
        } catch (\InvalidArgumentException) {
        }

        $offset = 0;
        $this->expectException(QuicException::class);
        VarInt::decode("\x40", $offset);
    }

    #[Test]
    public function packetNumberEncodingDoesNotExceedTick(): void
    {
        self::assertSame(1, PacketNumber::fieldLength(0, -1));
        self::assertSame(1, PacketNumber::fieldLength(63, 0));
        self::assertSame(2, PacketNumber::fieldLength(255, 0));
        self::assertSame(4, PacketNumber::fieldLength(0xFFFF_FFFF, 0));
        self::assertSame("\x05", PacketNumber::encodeWithLength(0x1234_05, 1));
        self::assertSame("\x34\x05", PacketNumber::encodeWithLength(0x1234_05, 2));
        self::assertSame("\x12\x34\x05", PacketNumber::encodeWithLength(0x1234_05, 3));
    }

    #[Test]
    public function packetNumberDecodingHandlesWrapAndRfcVector(): void
    {
        // RFC 9000 Appendix A.3 example.
        self::assertSame(0xA82F_9B32, PacketNumber::decode("\x9b\x32", 0xA82F_30EA));

        self::assertSame(0x100, PacketNumber::decode("\x00", 0xFE));
        self::assertSame(0x101, PacketNumber::decode("\x01", 0xFF));
        self::assertSame(0x102, PacketNumber::decode("\x02", 0x100));
        self::assertSame(0x1_0000_0001, PacketNumber::decode("\x00\x00\x00\x01", 0xFFFF_FFFF));
        self::assertSame("\x00\x00\x00\x01", PacketNumber::encodeWithLength(0x1_0000_0001, 4));
        self::assertSame(1, PacketNumber::fieldLength(0x1_0000_0001, 0xFFFF_FFFF));
    }

    #[Test]
    public function connectionIdValidatesLengthAndHex(): void
    {
        $id = ConnectionId::fromHex('8394c8f03e515708');
        self::assertSame(8, $id->length());
        self::assertSame('8394c8f03e515708', $id->toHex());
        self::assertTrue($id->equals(new ConnectionId($id->bytes)));
        self::assertTrue(ConnectionId::empty()->isEmpty());

        try {
            new ConnectionId(\str_repeat('x', 21));
            self::fail('Connection ID longer than 20 bytes must fail');
        } catch (\InvalidArgumentException) {
        }

        $this->expectException(\InvalidArgumentException::class);
        ConnectionId::fromHex('xyz');
    }
}
