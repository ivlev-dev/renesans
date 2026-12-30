<?php

declare(strict_types=1);

namespace Renesans\Quic\Internal;

use Renesans\Quic\Frame\AckFrame;
use Renesans\Quic\Frame\ConnectionCloseFrame;
use Renesans\Quic\Frame\CryptoFrame;
use Renesans\Quic\Frame\DataBlockedFrame;
use Renesans\Quic\Frame\DatagramFrame;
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
use Renesans\Quic\Frame\ResetStreamAtFrame;
use Renesans\Quic\Frame\ResetStreamFrame;
use Renesans\Quic\Frame\RetireConnectionIdFrame;
use Renesans\Quic\Frame\StopSendingFrame;
use Renesans\Quic\Frame\StreamDataBlockedFrame;
use Renesans\Quic\Frame\StreamFrame;
use Renesans\Quic\Frame\StreamsBlockedFrame;

/**
 * Encryption-level frame validation and packet-content classification rules.
 *
 * @internal
 */
final class ConnectionFramePolicy
{
    public const int LEVEL_INITIAL = 0;
    public const int LEVEL_HANDSHAKE = 1;
    public const int LEVEL_APPLICATION = 2;
    public const int LEVEL_EARLY = 3;

    public static function violation(
        int $level,
        Frame $frame,
        bool $isClient,
        bool $earlyDataAuthenticated,
    ): ?string {
        $allowed = match ($level) {
            self::LEVEL_INITIAL, self::LEVEL_HANDSHAKE => $frame instanceof PaddingFrame
                || $frame instanceof PingFrame
                || $frame instanceof AckFrame
                || $frame instanceof CryptoFrame
                || ($frame instanceof ConnectionCloseFrame && !$frame->application),
            self::LEVEL_EARLY => $frame instanceof PaddingFrame
                || $frame instanceof PingFrame
                || $frame instanceof ConnectionCloseFrame
                || $frame instanceof StreamFrame
                || $frame instanceof DatagramFrame
                || $frame instanceof ResetStreamFrame
                || $frame instanceof ResetStreamAtFrame
                || $frame instanceof StopSendingFrame
                || $frame instanceof MaxDataFrame
                || $frame instanceof MaxStreamDataFrame
                || $frame instanceof MaxStreamsFrame
                || $frame instanceof DataBlockedFrame
                || $frame instanceof StreamDataBlockedFrame
                || $frame instanceof StreamsBlockedFrame,
            self::LEVEL_APPLICATION => true,
            default => false,
        };

        if (!$allowed) {
            return 'Frame ' . $frame::class . ' is not allowed at encryption level ' . $level;
        }

        if ($level === self::LEVEL_EARLY && !$earlyDataAuthenticated) {
            return '0-RTT frame received without an authenticated early-data ticket';
        }

        if ($frame instanceof HandshakeDoneFrame && !$isClient) {
            return 'HANDSHAKE_DONE received by server';
        }

        if ($frame instanceof NewTokenFrame && !$isClient) {
            return 'NEW_TOKEN received by server';
        }

        return null;
    }

    public static function requiresApplicationAuthentication(Frame $frame): bool
    {
        return !$frame instanceof AckFrame
            && !$frame instanceof PaddingFrame
            && !$frame instanceof ConnectionCloseFrame;
    }

    public static function isAckEliciting(Frame $frame): bool
    {
        return !$frame instanceof AckFrame
            && !$frame instanceof PaddingFrame
            && !$frame instanceof ConnectionCloseFrame;
    }

    /**
     * @param list<Frame> $frames
     */
    public static function framesAreAckEliciting(array $frames): bool
    {
        foreach ($frames as $frame) {
            if (self::isAckEliciting($frame)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<Frame> $frames
     * @return list<Frame>
     */
    public static function retransmittableFrames(array $frames): array
    {
        $retransmittable = [];

        foreach ($frames as $frame) {
            if ($frame instanceof CryptoFrame
                || $frame instanceof StreamFrame
                || $frame instanceof HandshakeDoneFrame
                || $frame instanceof ResetStreamFrame
                || $frame instanceof ResetStreamAtFrame
                || $frame instanceof StopSendingFrame
                || $frame instanceof MaxDataFrame
                || $frame instanceof MaxStreamDataFrame
                || $frame instanceof MaxStreamsFrame
                || $frame instanceof PathChallengeFrame
                || $frame instanceof PathResponseFrame
                || $frame instanceof NewConnectionIdFrame
                || $frame instanceof RetireConnectionIdFrame
                || $frame instanceof NewTokenFrame) {
                $retransmittable[] = $frame;
            }
        }

        return $retransmittable;
    }
}
