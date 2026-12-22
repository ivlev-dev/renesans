<?php

declare(strict_types=1);

namespace Renesans\Quic\Observability;

/**
 * Immutable snapshot of QUIC connection transport and recovery metrics.
 */
final readonly class QuicMetrics
{
    public function __construct(
        public string $role,
        public bool $connected,
        public bool $closed,
        public bool $earlyDataAccepted,
        public bool $pathValidated,
        public float $smoothedRttMs,
        public float $latestRttMs,
        public float $minRttMs,
        public int $congestionWindow,
        public int $bytesInFlight,
        public int $slowStartThreshold,
        public int $packetsSent,
        public int $packetsReceived,
        public int $packetsLost,
        public int $retransmissions,
        public int $bytesSent,
        public int $bytesReceived,
        public int $pendingSendFrames,
    ) {
    }

    /**
     * @return array<string, bool|float|int|string>
     */
    public function toArray(): array
    {
        return [
            'role' => $this->role,
            'connected' => $this->connected,
            'closed' => $this->closed,
            'early_data_accepted' => $this->earlyDataAccepted,
            'path_validated' => $this->pathValidated,
            'smoothed_rtt_ms' => $this->smoothedRttMs,
            'latest_rtt_ms' => $this->latestRttMs,
            'min_rtt_ms' => $this->minRttMs,
            'congestion_window' => $this->congestionWindow,
            'bytes_in_flight' => $this->bytesInFlight,
            'slow_start_threshold' => $this->slowStartThreshold,
            'packets_sent' => $this->packetsSent,
            'packets_received' => $this->packetsReceived,
            'packets_lost' => $this->packetsLost,
            'retransmissions' => $this->retransmissions,
            'bytes_sent' => $this->bytesSent,
            'bytes_received' => $this->bytesReceived,
            'pending_send_frames' => $this->pendingSendFrames,
        ];
    }
}
