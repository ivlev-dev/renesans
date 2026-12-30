<?php

declare(strict_types=1);

namespace Renesans\Quic\Internal;

use Closure;
use Renesans\Quic\Congestion\CongestionController;
use Renesans\Quic\Congestion\Pacer;
use Renesans\Quic\Frame\AckFrame;
use Renesans\Quic\Frame\Frame;
use Renesans\Quic\QuicException;
use Renesans\Quic\Internal\MonotonicClock;

/**
 * Tracks sent packets, RTT estimates, loss detection, PTO timers and ACK processing.
 *
 * @internal
 */
final class ConnectionLossRecovery
{
    private const int PACKET_THRESHOLD = 3;
    private const float TIME_THRESHOLD = 1.125;
    private const float GRANULARITY = 0.001;
    private const int LEVEL_APPLICATION = 2;
    private const int LEVEL_EARLY = 3;
    private const int MAX_CONSECUTIVE_PTO = 6;

    /** @var array<int, array<int, array{sentAt: float|null, size: int, frames: list<Frame>, level: int}>> */
    private array $sentPackets = [];

    /** @var array<int, int> */
    private array $largestSent = [
        0 => -1,
        1 => -1,
        2 => -1,
        3 => -1,
    ];

    private bool $inCongestionRecovery = false;

    private float $recoveryStartTime = 0.0;

    /** @var array<int, int> */
    private array $ptoCount = [
        0 => 0,
        1 => 0,
        2 => 0,
        3 => 0,
    ];

    private int $ackSampleCounter = 0;

    private ?float $untimedPacketSince = null;

    private float $smoothedRtt = 0.0;

    private float $rttVariance = 0.0;

    private float $minRtt = 0.0;

    private float $latestRtt = 0.0;

    private bool $rttInitialized = false;

    private int $packetsLost = 0;

    private int $retransmissions = 0;

    private bool $ptoTimedOut = false;

    /**
     * @param Closure(int, list<Frame>): void $queuePacket
     * @param Closure(?float): void $flushPending
     * @param Closure(int): ?int $retransmissionLevel
     */
    public function __construct(
        private readonly CongestionController $congestion,
        private readonly Pacer $pacer,
        private readonly Closure $queuePacket,
        private readonly Closure $flushPending,
        private readonly Closure $retransmissionLevel,
        private readonly ?Closure $clock = null,
    ) {
    }

    private function now(?float $now = null): float
    {
        if ($now !== null) {
            return $now;
        }

        return $this->clock !== null ? ($this->clock)() : MonotonicClock::now();
    }

    /**
     * @param list<Frame> $frames
     */
    public function recordSent(
        int $numberSpace,
        int $packetNumber,
        ?float $sentAt,
        int $size,
        array $frames,
        int $level,
    ): void {
        $this->sentPackets[$numberSpace][$packetNumber] = [
            'sentAt' => $sentAt,
            'size' => $size,
            'frames' => $frames,
            'level' => $level,
        ];

        $this->recordSentPacketNumber($numberSpace, $packetNumber);
    }

    public function recordSentPacketNumber(int $numberSpace, int $packetNumber): void
    {
        if ($packetNumber > $this->largestSent[$numberSpace]) {
            $this->largestSent[$numberSpace] = $packetNumber;
        }
    }

    /**
     * Returns the earliest PTO deadline (absolute time) among unacknowledged packets.
     */
    public function earliestDeadline(float $now, float $maxAckDelay): ?float
    {
        $earliest = null;
        $hasUntimed = false;

        foreach ($this->sentPackets as $level => $packets) {
            if ($packets === []) {
                continue;
            }

            $timeout = $this->ptoTimeout($level, $maxAckDelay);

            foreach ($packets as $packet) {
                if ($packet['sentAt'] === null) {
                    $hasUntimed = true;

                    continue;
                }

                $deadline = $packet['sentAt'] + $timeout;

                if ($earliest === null || $deadline < $earliest) {
                    $earliest = $deadline;
                }
            }
        }

        if ($hasUntimed) {
            $this->untimedPacketSince ??= $now;
            $deadline = $this->untimedPacketSince + 0.025;

            if ($earliest === null || $deadline < $earliest) {
                $earliest = $deadline;
            }
        } else {
            $this->untimedPacketSince = null;
        }

        return $earliest;
    }

    public function onTimeout(float $now, float $maxAckDelay): void
    {
        $due = [];
        $congestionLoss = false;
        $hasUntimed = false;

        foreach ($this->sentPackets as $level => $packets) {
            if ($packets === []) {
                continue;
            }

            $timeout = $this->ptoTimeout($level, $maxAckDelay);

            foreach ($packets as $packetNumber => $packet) {
                $sentAt = $packet['sentAt'];

                if ($sentAt === null) {
                    if ($this->untimedPacketSince === null) {
                        $this->untimedPacketSince = $now;
                        $hasUntimed = true;

                        continue;
                    }

                    if ($now < $this->untimedPacketSince + 0.025) {
                        $hasUntimed = true;

                        continue;
                    }
                } elseif ($sentAt + $timeout > $now) {
                    continue;
                }

                $this->packetsLost++;

                if ($level === self::LEVEL_APPLICATION) {
                    $this->congestion->onPacketsLost($packet['size']);
                    $congestionLoss = true;
                }

                if ($packet['frames'] !== []) {
                    $retransmitLevel = ($this->retransmissionLevel)($packet['level']);

                    if ($retransmitLevel !== null) {
                        $due[] = [$retransmitLevel, $packet['frames']];
                    }
                }

                unset($this->sentPackets[$level][$packetNumber]);
            }
        }

        if ($congestionLoss) {
            $this->enterCongestionRecovery($now);
        }

        $this->untimedPacketSince = $hasUntimed ? $this->untimedPacketSince : null;

        $spaces = [];

        foreach ($due as [$level, $_]) {
            $spaces[self::packetNumberSpace($level)] = true;
        }

        foreach (\array_keys($spaces) as $space) {
            if (++$this->ptoCount[$space] > self::MAX_CONSECUTIVE_PTO) {
                $this->ptoTimedOut = true;
            }
        }

        if ($this->ptoTimedOut) {
            ($this->flushPending)($now);

            return;
        }

        foreach ($due as [$level, $frames]) {
            $this->retransmissions++;
            ($this->queuePacket)($level, $frames);
        }

        ($this->flushPending)($now);
    }

    public function acknowledge(
        int $level,
        AckFrame $ack,
        ?float $now = null,
        int $ackDelayExponent = 3,
        float $maxAckDelay = 0.025,
    ): void {
        $largestAcknowledged = $ack->largestAcknowledged;

        if ($this->largestSent[$level] >= 0 && $largestAcknowledged > $this->largestSent[$level]) {
            throw new QuicException('ACK acknowledges an unsent packet number', 0x0A);
        }

        if ($ack->firstAckRange > $largestAcknowledged) {
            throw new QuicException('ACK first range exceeds largest acknowledged', 0x07);
        }

        if (!isset($this->sentPackets[$level]) || $this->sentPackets[$level] === []) {
            return;
        }

        $lowestAcknowledged = $largestAcknowledged - $ack->firstAckRange;
        $hasExtraRanges = $ack->ackRanges !== [];
        $ackSampleNow = $this->now($now);
        $ackDelay = $level === self::LEVEL_APPLICATION
            ? \min($maxAckDelay, $ack->ackDelay * (2 ** $ackDelayExponent) / 1_000_000.0)
            : 0.0;

        if ($this->handleSingleAck($level, $ack, $largestAcknowledged, $lowestAcknowledged, $hasExtraRanges, $now, $ackSampleNow, $ackDelay)) {
            return;
        }

        $ranges = self::buildAckRanges($ack, $lowestAcknowledged, $largestAcknowledged);
        $acknowledged = $this->removeAcknowledgedPackets(
            $level,
            $lowestAcknowledged,
            $largestAcknowledged,
            $hasExtraRanges,
            $ranges,
        );
        $acknowledgedBytes = $acknowledged['bytes'];
        $largestSentAt = $acknowledged['largestSentAt'];

        if ($acknowledgedBytes > 0) {
            $this->pacer->onAck($acknowledgedBytes);
        }

        if ($acknowledged['latestSentAt'] !== null && $this->inCongestionRecovery
            && $acknowledged['latestSentAt'] > $this->recoveryStartTime) {
            $this->inCongestionRecovery = false;
        }

        if ($largestSentAt !== null) {
            $this->ackSampleCounter++;
            $sample = \max(0.0, $ackSampleNow - $largestSentAt);
            $this->updateRtt(self::applyAckDelay($sample, $ackDelay, $this->minRtt, $this->rttInitialized));
        }

        if ($this->sentPackets[$level] !== []) {
            $this->detectLostPackets($level, $largestAcknowledged, $now);
        }

        if ($this->sentPackets[$level] === []) {
            $this->ptoCount[$level] = 0;
        }

        ($this->flushPending)($now);
    }

    private function handleSingleAck(
        int $level,
        AckFrame $ack,
        int $largestAcknowledged,
        int $lowestAcknowledged,
        bool $hasExtraRanges,
        ?float $now,
        float $sampleNow,
        float $ackDelay,
    ): bool {
        if ($hasExtraRanges || \count($this->sentPackets[$level]) !== 1) {
            return false;
        }

        $packetNumber = \array_key_first($this->sentPackets[$level]);

        if ($packetNumber < $lowestAcknowledged || $packetNumber > $largestAcknowledged) {
            return false;
        }

        $packet = $this->sentPackets[$level][$packetNumber];
        unset($this->sentPackets[$level][$packetNumber]);

        if ($level === self::LEVEL_APPLICATION) {
            $this->congestion->onPacketsAcked($packet['size']);
        }

        $this->pacer->onAck($packet['size']);

        if ($packet['sentAt'] !== null) {
            $this->ackSampleCounter++;
            $sample = \max(0.0, $sampleNow - $packet['sentAt']);
            $this->updateRtt(self::applyAckDelay($sample, $ackDelay, $this->minRtt, $this->rttInitialized));

            if ($this->inCongestionRecovery && $packet['sentAt'] > $this->recoveryStartTime) {
                $this->inCongestionRecovery = false;
            }
        }

        $this->ptoCount[$level] = 0;
        ($this->flushPending)($now);

        return true;
    }

    private static function applyAckDelay(float $sample, float $ackDelay, float $minRtt, bool $rttInitialized): float
    {
        if ($ackDelay <= 0.0 || !$rttInitialized) {
            return $sample;
        }

        if ($sample >= $minRtt + $ackDelay) {
            return $sample - $ackDelay;
        }

        return $sample;
    }

    /**
     * @return list<array{0: int, 1: int}>
     */
    private static function buildAckRanges(AckFrame $ack, int $lowestAcknowledged, int $largestAcknowledged): array
    {
        if ($ack->ackRanges === []) {
            return [];
        }

        $ranges = [[$lowestAcknowledged, $largestAcknowledged]];
        $nextLargest = $lowestAcknowledged - 2;

        foreach ($ack->ackRanges as $range) {
            $rangeLargest = $nextLargest - $range['gap'];
            $rangeSmallest = $rangeLargest - $range['length'];

            if ($rangeSmallest < 0 || $rangeLargest < $rangeSmallest) {
                throw new QuicException('ACK range extends below packet number zero', 0x07);
            }

            $ranges[] = [$rangeSmallest, $rangeLargest];
            $nextLargest = $rangeSmallest - 2;
        }

        return $ranges;
    }

    /**
     * @param list<array{0: int, 1: int}> $ranges
     * @return array{bytes: int, largestSentAt: ?float, latestSentAt: ?float}
     */
    private function removeAcknowledgedPackets(
        int $level,
        int $lowestAcknowledged,
        int $largestAcknowledged,
        bool $hasExtraRanges,
        array $ranges,
    ): array {
        $acknowledgedBytes = 0;
        $largestSentAt = null;
        $latestSentAt = null;

        foreach ($this->sentPackets[$level] as $packetNumber => $packet) {
            $acked = $packetNumber >= $lowestAcknowledged && $packetNumber <= $largestAcknowledged;

            if (!$acked && $hasExtraRanges) {
                foreach ($ranges as $index => [$start, $end]) {
                    if ($index > 0 && $packetNumber >= $start && $packetNumber <= $end) {
                        $acked = true;
                        break;
                    }
                }
            }

            if (!$acked) {
                continue;
            }

            if ($level === self::LEVEL_APPLICATION) {
                $this->congestion->onPacketsAcked($packet['size']);
            }

            $acknowledgedBytes += $packet['size'];

            if ($packetNumber === $largestAcknowledged) {
                $largestSentAt = $packet['sentAt'];
            }

            if ($packet['sentAt'] !== null && ($latestSentAt === null || $packet['sentAt'] > $latestSentAt)) {
                $latestSentAt = $packet['sentAt'];
            }

            unset($this->sentPackets[$level][$packetNumber]);
        }

        return ['bytes' => $acknowledgedBytes, 'largestSentAt' => $largestSentAt, 'latestSentAt' => $latestSentAt];
    }

    private function detectLostPackets(int $level, int $largestAcknowledged, ?float $now): void
    {
        $lossDelay = \max(
            self::TIME_THRESHOLD * \max($this->smoothedRtt, $this->latestRtt),
            self::GRANULARITY,
        );
        $lossNow = $now;
        $lost = [];

        foreach ($this->sentPackets[$level] as $packetNumber => $packet) {
            $packetLost = $packetNumber <= $largestAcknowledged - self::PACKET_THRESHOLD;

            if (!$packetLost && $packet['sentAt'] !== null && $packetNumber <= $largestAcknowledged) {
                if ($lossNow === null) {
                    $lossNow = $this->now();
                }

                $packetLost = $packet['sentAt'] <= $lossNow - $lossDelay;
            }

            if (!$packetLost) {
                continue;
            }

            $this->packetsLost++;

            if ($level === self::LEVEL_APPLICATION) {
                $this->congestion->onPacketsLost($packet['size']);
            }

            if ($packet['frames'] !== []) {
                $retransmitLevel = ($this->retransmissionLevel)($packet['level']);

                if ($retransmitLevel !== null) {
                    $lost[] = [$retransmitLevel, $packet['frames']];
                }
            }

            unset($this->sentPackets[$level][$packetNumber]);
        }

        if ($lost !== []) {
            $this->enterCongestionRecovery($this->now($now));

            foreach ($lost as [$lostLevel, $frames]) {
                $this->retransmissions++;
                ($this->queuePacket)($lostLevel, $frames);
            }
        }
    }

    private function enterCongestionRecovery(float $now): void
    {
        if ($this->inCongestionRecovery) {
            return;
        }

        $this->congestion->onCongestionEvent();
        $this->inCongestionRecovery = true;
        $this->recoveryStartTime = $now;
    }

    public function discardEarlySentPackets(): void
    {
        if (!isset($this->sentPackets[self::LEVEL_APPLICATION])) {
            return;
        }

        $releasedBytes = 0;

        foreach ($this->sentPackets[self::LEVEL_APPLICATION] as $packetNumber => $packet) {
            if ($packet['level'] !== self::LEVEL_EARLY) {
                continue;
            }

            $releasedBytes += $packet['size'];
            unset($this->sentPackets[self::LEVEL_APPLICATION][$packetNumber]);
        }

        if ($releasedBytes > 0) {
            $this->congestion->onPacketsLost($releasedBytes);
        }

        if ($this->sentPackets[self::LEVEL_APPLICATION] === []) {
            $this->ptoCount[self::LEVEL_APPLICATION] = 0;
        }
    }

    public function recordRetransmission(): void
    {
        $this->retransmissions++;
    }

    public function smoothedRtt(): float
    {
        return $this->smoothedRtt;
    }

    public function latestRtt(): float
    {
        return $this->latestRtt;
    }

    public function minRtt(): float
    {
        return $this->minRtt;
    }

    public function packetsLost(): int
    {
        return $this->packetsLost;
    }

    public function retransmissions(): int
    {
        return $this->retransmissions;
    }

    public function probeTimeout(float $maxAckDelay): float
    {
        return $this->ptoTimeout(self::LEVEL_APPLICATION, $maxAckDelay);
    }

    public function ptoTimedOut(): bool
    {
        return $this->ptoTimedOut;
    }

    private function updateRtt(float $sample): void
    {
        $this->latestRtt = $sample;

        if ($this->minRtt === 0.0 || $sample < $this->minRtt) {
            $this->minRtt = $sample;
        }

        if (!$this->rttInitialized) {
            $this->smoothedRtt = $sample;
            $this->rttVariance = $sample / 2.0;
            $this->rttInitialized = true;

            return;
        }

        $previous = $this->smoothedRtt;
        $this->rttVariance = 0.75 * $this->rttVariance + 0.25 * \abs($previous - $sample);
        $this->smoothedRtt = 0.875 * $previous + 0.125 * $sample;
    }

    private static function packetNumberSpace(int $level): int
    {
        return $level === self::LEVEL_EARLY ? self::LEVEL_APPLICATION : $level;
    }

    private function ptoTimeout(int $level, float $maxAckDelay): float
    {
        if ($this->smoothedRtt > 0.0) {
            $base = $this->smoothedRtt
                + \max(4.0 * $this->rttVariance, self::GRANULARITY)
                + ($level === self::LEVEL_APPLICATION ? $maxAckDelay : 0.0);
        } else {
            $base = 0.2;
        }

        $exponent = \min($this->ptoCount[$level], 5);

        return \min($base * (2 ** $exponent), 60.0);
    }
}
