<?php

declare(strict_types=1);

namespace Renesans\Quic\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Quic\ConnectionId;
use Renesans\Quic\Frame\AckEcnCounts;
use Renesans\Quic\Frame\AckFrame;
use Renesans\Quic\Frame\ConnectionCloseFrame;
use Renesans\Quic\Frame\CryptoFrame;
use Renesans\Quic\Frame\DataBlockedFrame;
use Renesans\Quic\Frame\Frame;
use Renesans\Quic\Frame\HandshakeDoneFrame;
use Renesans\Quic\Frame\MaxDataFrame;
use Renesans\Quic\Frame\MaxStreamDataFrame;
use Renesans\Quic\Frame\MaxStreamsFrame;
use Renesans\Quic\Frame\NewConnectionIdFrame;
use Renesans\Quic\Frame\NewTokenFrame;
use Renesans\Quic\Frame\PaddingFrame;
use Renesans\Quic\Frame\PathChallengeFrame;
use Renesans\Quic\Frame\PathResponseFrame;
use Renesans\Quic\Frame\PingFrame;
use Renesans\Quic\Frame\ResetStreamFrame;
use Renesans\Quic\Frame\RetireConnectionIdFrame;
use Renesans\Quic\Frame\StopSendingFrame;
use Renesans\Quic\Frame\StreamDataBlockedFrame;
use Renesans\Quic\Frame\StreamFrame;
use Renesans\Quic\Frame\StreamsBlockedFrame;
use Renesans\Quic\FrameCodec;
use Renesans\Quic\QuicException;
use Renesans\Quic\VarInt;

final class FrameCodecTest extends TestCase
{
    /**
     * @return list<array{Frame, string}>
     */
    public static function exactFrames(): array
    {
        return [
            [new PingFrame(), "\x01"],
            [new HandshakeDoneFrame(), "\x1e"],
            [new PaddingFrame(3), "\x00\x00\x00"],
            [new MaxDataFrame(1000), "\x10\x43\xe8"],
            [new CryptoFrame(0x400, 'hello'), "\x06\x44\x00\x05hello"],
            [new ResetStreamFrame(4, 3, 2048), "\x04\x04\x03\x48\x00"],
            [new StopSendingFrame(4, 3), "\x05\x04\x03"],
            [new StreamFrame(4, 0, 'abc', true), "\x0b\x04\x03abc"],
            [new MaxStreamsFrame(16), "\x12\x10"],
            [new MaxStreamsFrame(16, false), "\x13\x10"],
            [new ConnectionCloseFrame(0x0a, 0x06, 'boom'), "\x1c\x0a\x06\x04boom"],
            [new ConnectionCloseFrame(1, 0, 'app', true), "\x1d\x01\x03app"],
            [new PathChallengeFrame('12345678'), "\x1a12345678"],
            [new PathResponseFrame('87654321'), "\x1b87654321"],
        ];
    }

    #[Test]
    public function encodesExpectedRfc9000FrameBytesAndDecodesBack(): void
    {
        foreach (self::exactFrames() as [$frame, $expected]) {
            $wire = FrameCodec::encode($frame);
            self::assertSame($expected, $wire, $frame::class);
            $decoded = FrameCodec::decode($wire);
            self::assertEquals($frame, $decoded, $frame::class);
        }
    }

    #[Test]
    public function handlesComplexFramesAndStreamVariants(): void
    {
        $ack = new AckFrame(
            largestAcknowledged: 120,
            ackDelay: 25,
            firstAckRange: 5,
            ackRanges: [
                ['gap' => 2, 'length' => 3],
                ['gap' => 0, 'length' => 9],
            ],
            ecn: new AckEcnCounts(10, 20, 30),
        );
        self::assertEquals($ack, FrameCodec::decode(FrameCodec::encode($ack)));

        $stream = new StreamFrame(8, 100, 'payload', fin: false, lengthPresent: true);
        $decoded = FrameCodec::decode(FrameCodec::encode($stream));
        self::assertEquals($stream, $decoded);

        $last = FrameCodec::decode(VarInt::encode(0x0D) . VarInt::encode(8) . VarInt::encode(100) . 'payload');
        self::assertEquals(new StreamFrame(8, 100, 'payload', fin: true, lengthPresent: false), $last);

        $newCid = new NewConnectionIdFrame(
            1,
            0,
            new ConnectionId('cid-1234'),
            \str_repeat("\x11", 16),
        );
        self::assertEquals($newCid, FrameCodec::decode(FrameCodec::encode($newCid)));

        self::assertEquals(
            new \Renesans\Quic\Frame\DatagramFrame('datagram', true),
            FrameCodec::decode(FrameCodec::encode(new \Renesans\Quic\Frame\DatagramFrame('datagram', true))),
        );
        self::assertEquals(
            new \Renesans\Quic\Frame\DatagramFrame('last-frame', false),
            FrameCodec::decode(FrameCodec::encode(new \Renesans\Quic\Frame\DatagramFrame('last-frame', false))),
        );

        foreach ([
            new NewTokenFrame('new-token'),
            new MaxStreamDataFrame(4, 100000),
            new DataBlockedFrame(4096),
            new StreamDataBlockedFrame(4, 4096),
            new StreamsBlockedFrame(12),
            new StreamsBlockedFrame(12, false),
            new RetireConnectionIdFrame(7),
        ] as $frame) {
            self::assertEquals($frame, FrameCodec::decode(FrameCodec::encode($frame)), $frame::class);
        }
    }

    #[Test]
    public function decodesFrameSequenceAndPaddingRuns(): void
    {
        $payload = FrameCodec::encode(new PingFrame())
            . "\x00\x00\x00\x00"
            . FrameCodec::encode(new MaxDataFrame(64))
            . FrameCodec::encode(new CryptoFrame(0, 'tls'));
        $frames = FrameCodec::decodeAll($payload);

        self::assertCount(4, $frames);
        self::assertInstanceOf(PingFrame::class, $frames[0]);
        self::assertEquals(new PaddingFrame(4), $frames[1]);
        self::assertEquals(new MaxDataFrame(64), $frames[2]);
        self::assertEquals(new CryptoFrame(0, 'tls'), $frames[3]);
    }

    #[Test]
    public function rejectsUnknownTypesAndTruncatedFrames(): void
    {
        self::assertSame([], FrameCodec::decodeAll(''));

        foreach (["\x1f", "\x06", "\x06\x00\x05ab", "\x18\x01\x00\x03ab", "\x08\x40"] as $invalid) {
            try {
                $frames = FrameCodec::decodeAll($invalid);
                self::fail('Invalid frame payload must fail: ' . \bin2hex($invalid) . ' -> ' . \count($frames));
            } catch (QuicException|\InvalidArgumentException) {
            }
        }

        $this->expectException(QuicException::class);
        FrameCodec::decode("\x06\x00");
    }
}
