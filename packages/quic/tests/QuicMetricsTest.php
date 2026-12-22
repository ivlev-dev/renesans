<?php

declare(strict_types=1);

namespace Renesans\Quic\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Quic\Observability\QuicMetrics;

final class QuicMetricsTest extends TestCase
{
    #[Test]
    public function exposesTransportAndRecoverySnapshotAsArray(): void
    {
        $metrics = new QuicMetrics(
            role: 'client',
            connected: true,
            closed: false,
            earlyDataAccepted: true,
            pathValidated: true,
            smoothedRttMs: 1.5,
            latestRttMs: 1.2,
            minRttMs: 0.8,
            congestionWindow: 14_720,
            bytesInFlight: 1_200,
            slowStartThreshold: 9_600,
            packetsSent: 10,
            packetsReceived: 9,
            packetsLost: 1,
            retransmissions: 1,
            bytesSent: 8_000,
            bytesReceived: 7_500,
            pendingSendFrames: 2,
        );
        $array = $metrics->toArray();

        self::assertSame('client', $array['role']);
        self::assertTrue($array['connected']);
        self::assertTrue($array['early_data_accepted']);
        self::assertTrue($array['path_validated']);
        self::assertSame(1.5, $array['smoothed_rtt_ms']);
        self::assertSame(14_720, $array['congestion_window']);
        self::assertSame(1, $array['packets_lost']);
        self::assertSame(2, $array['pending_send_frames']);
    }
}
