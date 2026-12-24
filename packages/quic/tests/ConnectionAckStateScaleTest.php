<?php

declare(strict_types=1);

namespace Renesans\Quic\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Quic\Frame\AckFrame;
use Renesans\Quic\FrameCodec;
use Renesans\Quic\Internal\ConnectionAckState;

final class ConnectionAckStateScaleTest extends TestCase
{
    #[Test]
    public function handlesLargeSequentialAndSparseStreamsWithBoundedRanges(): void
    {
        $ack = new ConnectionAckState();
        $started = \hrtime(true);

        for ($packetNumber = 0; $packetNumber < 50_000; $packetNumber++) {
            self::assertTrue($ack->registerReceived(2, 2, $packetNumber));
        }

        self::assertSame(49_999, $ack->largestReceived(2));
        self::assertFalse($ack->registerReceived(2, 2, 49_999));
        self::assertFalse($ack->registerReceived(2, 2, 25_000));

        $payload = $ack->buildPayload(2);
        self::assertNotNull($payload);
        $frame = FrameCodec::decode($payload);
        self::assertInstanceOf(AckFrame::class, $frame);
        self::assertSame(49_999, $frame->largestAcknowledged);
        self::assertSame(49_999, $frame->firstAckRange);
        self::assertSame([], $frame->ackRanges);

        $ack->reset(2);
        self::assertNull($ack->buildPayload(2));

        for ($index = 0; $index < 20_000; $index++) {
            $packetNumber = $index * 2;
            self::assertTrue($ack->registerReceived(2, 2, $packetNumber));

            if ($index % 100 === 0) {
                self::assertNotNull($ack->buildPayload(2));
            }
        }

        self::assertLessThanOrEqual(256, $ack->trackedRangeCount(2));
        self::assertSame(39_998, $ack->largestReceived(2));
        self::assertFalse($ack->registerReceived(2, 2, 39_998));

        $sparseFrame = FrameCodec::decode(self::requirePayload($ack, 2));
        self::assertInstanceOf(AckFrame::class, $sparseFrame);
        self::assertSame(39_998, $sparseFrame->largestAcknowledged);
        self::assertCount(255, $sparseFrame->ackRanges);

        $elapsedSeconds = (\hrtime(true) - $started) / 1_000_000_000;

        self::assertLessThan(5.0, $elapsedSeconds);
    }

    private static function requirePayload(ConnectionAckState $ack, int $level): string
    {
        $payload = $ack->buildPayload($level);
        self::assertNotNull($payload);

        return $payload;
    }
}
