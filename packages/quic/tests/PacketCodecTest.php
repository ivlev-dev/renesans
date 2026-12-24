<?php

declare(strict_types=1);

namespace Renesans\Quic\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Quic\ConnectionId;
use Renesans\Quic\Packet\HandshakePacket;
use Renesans\Quic\Packet\InitialPacket;
use Renesans\Quic\Packet\RetryPacket;
use Renesans\Quic\Packet\ShortPacket;
use Renesans\Quic\Packet\VersionNegotiationPacket;
use Renesans\Quic\Packet\ZeroRttPacket;
use Renesans\Quic\PacketCodec;
use Renesans\Quic\QuicException;

final class PacketCodecTest extends TestCase
{
    #[Test]
    public function initialPacketHasRfc9000LongHeaderLayoutAndRoundTrips(): void
    {
        $dcid = ConnectionId::fromHex('8394c8f03e515708');
        $scid = ConnectionId::fromHex('aabbcc');
        $packet = new InitialPacket(
            PacketCodec::VERSION_1,
            $dcid,
            $scid,
            token: "token\x00bytes",
            packetNumber: 2,
            payload: "\x01\x06\x00\x40\x01",
            packetNumberLength: 1,
        );

        $wire = PacketCodec::encode($packet);
        $expectedPrefix = "\xc0" . "\x00\x00\x00\x01"
            . "\x08" . $dcid->bytes
            . "\x03" . $scid->bytes
            . "\x0b" . "token\x00bytes"
            . "\x06" . "\x02" . "\x01\x06\x00\x40\x01";
        self::assertSame($expectedPrefix, $wire);

        $offset = 0;
        $decoded = PacketCodec::decode($wire, $offset);
        self::assertInstanceOf(InitialPacket::class, $decoded);
        self::assertSame(\strlen($wire), $offset);
        self::assertEquals($packet, $decoded);
    }

    #[Test]
    public function coalescedDatagramDecodesLongPacketsAndFinalShortPacket(): void
    {
        $dcid = new ConnectionId("\x01\x02\x03\x04");
        $scid = new ConnectionId("\x05\x06");
        $initial = new InitialPacket(PacketCodec::VERSION_1, $dcid, $scid, payload: 'crypto-0');
        $handshake = new HandshakePacket(
            PacketCodec::VERSION_1,
            $dcid,
            $scid,
            packetNumber: 0x1234,
            payload: 'crypto-1',
            packetNumberLength: 2,
        );
        $short = new ShortPacket(
            $dcid,
            packetNumber: 7,
            payload: 'app-data',
            packetNumberLength: 1,
            spinBit: true,
            keyPhase: true,
            reserved: 1,
        );

        $datagram = PacketCodec::encode($initial)
            . PacketCodec::encode($handshake)
            . PacketCodec::encode($short);
        $packets = PacketCodec::decodeDatagram($datagram, $dcid->length());

        self::assertCount(3, $packets);
        self::assertEquals($initial, $packets[0]);
        self::assertEquals($handshake, $packets[1]);
        self::assertInstanceOf(ShortPacket::class, $packets[2]);
        self::assertSame(7, $packets[2]->packetNumber);
        self::assertSame('app-data', $packets[2]->payload);
        self::assertTrue($packets[2]->spinBit);
        self::assertTrue($packets[2]->keyPhase);
        self::assertSame(1, $packets[2]->reserved);
    }

    #[Test]
    public function splitDatagramReturnsIndividualCoalescedPacketBytes(): void
    {
        $dcid = new ConnectionId("\x01\x02\x03\x04");
        $scid = new ConnectionId("\x05\x06");
        $initialWire = PacketCodec::encode(new InitialPacket(
            PacketCodec::VERSION_1,
            $dcid,
            $scid,
            payload: 'crypto-0',
        ));
        $handshakeWire = PacketCodec::encode(new HandshakePacket(
            PacketCodec::VERSION_1,
            $dcid,
            $scid,
            packetNumber: 0x1234,
            payload: 'crypto-1',
            packetNumberLength: 2,
        ));
        $shortWire = PacketCodec::encode(new ShortPacket(
            $dcid,
            packetNumber: 7,
            payload: 'app-data',
            packetNumberLength: 1,
        ));

        $split = PacketCodec::splitDatagram($initialWire . $handshakeWire . $shortWire, $dcid->length());

        self::assertSame([$initialWire, $handshakeWire, $shortWire], $split);
        self::assertSame([], PacketCodec::splitDatagram(''));
    }

    #[Test]
    public function retryAndVersionNegotiationRoundTrip(): void
    {
        $dcid = ConnectionId::fromHex('00112233');
        $scid = ConnectionId::fromHex('445566');
        $retry = new RetryPacket(
            PacketCodec::VERSION_1,
            $dcid,
            $scid,
            retryToken: 'retry-token',
            integrityTag: \str_repeat("\xaa", 16),
        );
        self::assertSame("\xf0", \substr(PacketCodec::encode($retry), 0, 1));
        self::assertEquals($retry, PacketCodec::decode(PacketCodec::encode($retry)));

        $vn = new VersionNegotiationPacket(
            $dcid,
            $scid,
            [PacketCodec::VERSION_1, 0x0A0A_0A0A],
        );
        $wire = PacketCodec::encode($vn);
        self::assertSame("\x80\x00\x00\x00\x00", \substr($wire, 0, 5));
        self::assertEquals($vn, PacketCodec::decode($wire));
    }

    #[Test]
    public function zeroRttRoundTripsAndTruncatedInputFails(): void
    {
        $packet = new ZeroRttPacket(
            PacketCodec::VERSION_2,
            new ConnectionId(''),
            new ConnectionId("\x01"),
            packetNumber: 0xABCD,
            payload: 'early-data',
            packetNumberLength: 3,
        );

        self::assertEquals($packet, PacketCodec::decode(PacketCodec::encode($packet)));

        foreach (["\xc0\x00\x00", "\x40", "\xc0\x00\x00\x00\x01\x00", "\xc0\x00\x00\x00\x01\x00\x00\x00\x05\x00"] as $truncated) {
            try {
                PacketCodec::decode($truncated);
                self::fail('Truncated packet must fail');
            } catch (QuicException) {
            }
        }

        $this->expectException(QuicException::class);
        PacketCodec::decode("\x1f");
    }
}
