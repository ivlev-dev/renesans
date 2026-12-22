<?php

declare(strict_types=1);

namespace Renesans\Quic\Internal;

use Closure;
use Renesans\Quic\Frame\Frame;
use Renesans\Quic\QuicException;
use Renesans\Quic\Tls\ClientResumptionTicket;
use Renesans\Quic\Tls\Tls13Client;
use Renesans\Quic\Tls\Tls13Server;

/**
 * Tracks 0-RTT early-data accounting, queued frames and rejection fallback.
 *
 * @internal
 */
final class ConnectionEarlyData
{
    private bool $rejected = false;

    private bool $decisionHandled = false;

    /** @var list<Frame> */
    private array $frames = [];

    /** @var list<Frame> */
    private array $fallbackFrames = [];

    private int $bytesSent = 0;

    private int $bytesReceived = 0;

    public function __construct(private readonly bool $isClient)
    {
    }

    public function canSend(
        bool $closed,
        bool $started,
        bool $handshakeComplete,
        ?Tls13Client $tlsClient,
    ): bool {
        if (!$this->isClient || $closed || !$started || $handshakeComplete || $this->rejected) {
            return false;
        }

        return $tlsClient?->earlyKeys() !== null;
    }

    public function recordOutboundFrame(Frame $frame): void
    {
        $this->frames[] = $frame;
    }

    public function reserveSendBytes(int $bytes, ?ClientResumptionTicket $ticket): void
    {
        $limit = $ticket === null ? 0 : $ticket->maxEarlyDataSize;

        if ($this->bytesSent + $bytes > $limit) {
            throw new QuicException('0-RTT data exceeds max_early_data_size');
        }

        $this->bytesSent += $bytes;
    }

    public function recordReceivedBytes(int $bytes, ?Tls13Server $tlsServer): void
    {
        if ($this->isClient) {
            return;
        }

        $limit = $tlsServer?->earlyDataLimit() ?? 0;

        if ($limit <= 0) {
            throw new QuicException('Server did not accept 0-RTT data');
        }

        $this->bytesReceived += $bytes;

        if ($this->bytesReceived > $limit) {
            throw new QuicException('0-RTT data exceeds max_early_data_size');
        }
    }

    public function resolve(
        ?Tls13Client $tlsClient,
        Closure $discardEarlyPackets,
        Closure $dropEarlyPending,
    ): void {
        if (!$this->isClient || $this->decisionHandled) {
            return;
        }

        $decision = $tlsClient?->earlyDataAccepted();

        if ($decision === null) {
            return;
        }

        $this->decisionHandled = true;

        if ($decision) {
            // Accepted 0-RTT payload has been delivered; keep sent packet
            // accounting so ACK/loss recovery can retransmit lost frames in 1-RTT.
            $this->frames = [];

            return;
        }

        $this->rejected = true;
        $this->fallbackFrames = $this->frames;
        $this->frames = [];
        $discardEarlyPackets();
        $dropEarlyPending();
    }

    public function isRejected(): bool
    {
        return $this->rejected;
    }

    /**
     * @return list<Frame>
     */
    public function takeFallbackFrames(): array
    {
        if ($this->fallbackFrames === []) {
            return [];
        }

        $frames = $this->fallbackFrames;
        $this->fallbackFrames = [];

        return $frames;
    }
}
