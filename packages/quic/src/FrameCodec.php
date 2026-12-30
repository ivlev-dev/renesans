<?php

declare(strict_types=1);

namespace Renesans\Quic;

use InvalidArgumentException;
use Renesans\Quic\Frame\AckEcnCounts;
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
 * QUIC v1 frame codec (RFC 9000 Section 19).
 */
final class FrameCodec
{
    public static function encode(Frame $frame): string
    {
        return match (true) {
            $frame instanceof CryptoFrame => "\x06"
                . VarInt::encode($frame->offset)
                . VarInt::encode(\strlen($frame->data))
                . $frame->data,
            $frame instanceof StreamFrame => self::encodeStream($frame),
            $frame instanceof AckFrame => self::encodeAck($frame),
            $frame instanceof PaddingFrame => \str_repeat("\0", $frame->length),
            $frame instanceof DatagramFrame => self::encodeDatagram($frame),
            $frame instanceof PingFrame => "\x01",
            $frame instanceof MaxDataFrame => "\x10" . VarInt::encode($frame->maxData),
            $frame instanceof MaxStreamDataFrame => "\x11"
                . VarInt::encode($frame->streamId)
                . VarInt::encode($frame->maxStreamData),
            $frame instanceof MaxStreamsFrame => ($frame->bidirectional ? "\x12" : "\x13")
                . VarInt::encode($frame->maxStreams),
            $frame instanceof HandshakeDoneFrame => "\x1e",
            $frame instanceof ResetStreamFrame => "\x04"
                . VarInt::encode($frame->streamId)
                . VarInt::encode($frame->errorCode)
                . VarInt::encode($frame->finalSize),
            $frame instanceof ResetStreamAtFrame => "\x24"
                . VarInt::encode($frame->streamId)
                . VarInt::encode($frame->errorCode)
                . VarInt::encode($frame->finalSize)
                . VarInt::encode($frame->reliableSize),
            $frame instanceof StopSendingFrame => "\x05"
                . VarInt::encode($frame->streamId)
                . VarInt::encode($frame->errorCode),
            $frame instanceof NewTokenFrame => "\x07"
                . VarInt::encode(\strlen($frame->token))
                . $frame->token,
            $frame instanceof DataBlockedFrame => "\x14" . VarInt::encode($frame->limit),
            $frame instanceof StreamDataBlockedFrame => "\x15"
                . VarInt::encode($frame->streamId)
                . VarInt::encode($frame->limit),
            $frame instanceof StreamsBlockedFrame => ($frame->bidirectional ? "\x16" : "\x17")
                . VarInt::encode($frame->limit),
            $frame instanceof NewConnectionIdFrame => "\x18"
                . VarInt::encode($frame->sequenceNumber)
                . VarInt::encode($frame->retirePriorTo)
                . \pack('C', $frame->connectionId->length())
                . $frame->connectionId->bytes
                . $frame->statelessResetToken,
            $frame instanceof RetireConnectionIdFrame => "\x19" . VarInt::encode($frame->sequenceNumber),
            $frame instanceof PathChallengeFrame => "\x1a" . $frame->data,
            $frame instanceof PathResponseFrame => "\x1b" . $frame->data,
            $frame instanceof ConnectionCloseFrame => self::encodeConnectionClose($frame),
            default => throw new InvalidArgumentException('Unsupported QUIC frame type'),
        };
    }

    public static function encodedSize(Frame $frame): int
    {
        return match (true) {
            $frame instanceof CryptoFrame => 1
                + VarInt::encodedLength($frame->offset)
                + VarInt::encodedLength(\strlen($frame->data))
                + \strlen($frame->data),
            $frame instanceof StreamFrame => 1
                + VarInt::encodedLength($frame->streamId)
                + ($frame->offset > 0 ? VarInt::encodedLength($frame->offset) : 0)
                + ($frame->lengthPresent ? VarInt::encodedLength(\strlen($frame->data)) : 0)
                + \strlen($frame->data),
            $frame instanceof AckFrame => self::ackEncodedSize($frame),
            $frame instanceof PaddingFrame => $frame->length,
            $frame instanceof DatagramFrame => 1
                + ($frame->lengthPresent ? VarInt::encodedLength(\strlen($frame->data)) : 0)
                + \strlen($frame->data),
            $frame instanceof PingFrame => 1,
            $frame instanceof MaxDataFrame => 1 + VarInt::encodedLength($frame->maxData),
            $frame instanceof MaxStreamDataFrame => 1
                + VarInt::encodedLength($frame->streamId)
                + VarInt::encodedLength($frame->maxStreamData),
            $frame instanceof MaxStreamsFrame => 1 + VarInt::encodedLength($frame->maxStreams),
            $frame instanceof HandshakeDoneFrame => 1,
            $frame instanceof ResetStreamFrame => 1
                + VarInt::encodedLength($frame->streamId)
                + VarInt::encodedLength($frame->errorCode)
                + VarInt::encodedLength($frame->finalSize),
            $frame instanceof ResetStreamAtFrame => 1
                + VarInt::encodedLength($frame->streamId)
                + VarInt::encodedLength($frame->errorCode)
                + VarInt::encodedLength($frame->finalSize)
                + VarInt::encodedLength($frame->reliableSize),
            $frame instanceof StopSendingFrame => 1
                + VarInt::encodedLength($frame->streamId)
                + VarInt::encodedLength($frame->errorCode),
            $frame instanceof NewTokenFrame => 1
                + VarInt::encodedLength(\strlen($frame->token))
                + \strlen($frame->token),
            $frame instanceof DataBlockedFrame => 1 + VarInt::encodedLength($frame->limit),
            $frame instanceof StreamDataBlockedFrame => 1
                + VarInt::encodedLength($frame->streamId)
                + VarInt::encodedLength($frame->limit),
            $frame instanceof StreamsBlockedFrame => 1 + VarInt::encodedLength($frame->limit),
            $frame instanceof NewConnectionIdFrame => 1
                + VarInt::encodedLength($frame->sequenceNumber)
                + VarInt::encodedLength($frame->retirePriorTo)
                + 1
                + $frame->connectionId->length()
                + \strlen($frame->statelessResetToken),
            $frame instanceof RetireConnectionIdFrame => 1 + VarInt::encodedLength($frame->sequenceNumber),
            $frame instanceof PathChallengeFrame => 9,
            $frame instanceof PathResponseFrame => 9,
            $frame instanceof ConnectionCloseFrame => 1
                + VarInt::encodedLength($frame->errorCode)
                + ($frame->application ? 0 : VarInt::encodedLength($frame->frameType))
                + VarInt::encodedLength(\strlen($frame->reason))
                + \strlen($frame->reason),
            default => throw new InvalidArgumentException('Unsupported QUIC frame type'),
        };
    }

    private static function ackEncodedSize(AckFrame $frame): int
    {
        $size = 1
            + VarInt::encodedLength($frame->largestAcknowledged)
            + VarInt::encodedLength($frame->ackDelay)
            + VarInt::encodedLength(\count($frame->ackRanges))
            + VarInt::encodedLength($frame->firstAckRange);

        foreach ($frame->ackRanges as $range) {
            $size += VarInt::encodedLength($range['gap']) + VarInt::encodedLength($range['length']);
        }

        if ($frame->ecn !== null) {
            $size += VarInt::encodedLength($frame->ecn->ect0)
                + VarInt::encodedLength($frame->ecn->ect1)
                + VarInt::encodedLength($frame->ecn->ce);
        }

        return $size;
    }

    public static function encodePrefixed(Frame $frame, string $prefix): string
    {
        if ($frame instanceof StreamFrame) {
            $bytes = $prefix . \pack('C', $frame->frameType()) . VarInt::encode($frame->streamId);

            if ($frame->offset > 0) {
                $bytes .= VarInt::encode($frame->offset);
            }

            if ($frame->lengthPresent) {
                $bytes .= VarInt::encode(\strlen($frame->data));
            }

            return $bytes . $frame->data;
        }

        if ($frame instanceof DatagramFrame) {
            if (!$frame->lengthPresent) {
                return $prefix . "\x30" . $frame->data;
            }

            return $prefix . "\x31" . VarInt::encode(\strlen($frame->data)) . $frame->data;
        }

        return $prefix . self::encode($frame);
    }

    public static function decode(string $payload, int &$offset = 0): Frame
    {
        try {
            return self::decodeFrame($payload, $offset);
        } catch (InvalidArgumentException $exception) {
            throw new QuicException($exception->getMessage(), 0x07);
        }
    }

    private static function decodeFrame(string $payload, int &$offset): Frame
    {
        $length = \strlen($payload);

        if ($offset < 0 || $offset >= $length) {
            throw new QuicException('Truncated QUIC frame');
        }

        $first = \ord($payload[$offset]);

        if ($first < 0x40) {
            $type = $first;
            $offset++;
        } else {
            $type = VarInt::decode($payload, $offset);
        }

        if ($type >= 0x08 && $type <= 0x0F) {
            $streamId = VarInt::decode($payload, $offset);
            $streamOffset = ($type & 0x04) !== 0 ? VarInt::decode($payload, $offset) : 0;
            $lengthPresent = ($type & 0x02) !== 0;
            $fin = ($type & 0x01) !== 0;

            if ($lengthPresent) {
                $length = VarInt::decode($payload, $offset);
                $data = self::take($payload, $offset, $length);
            } else {
                $data = \substr($payload, $offset);
                $offset = $length;
            }

            return new StreamFrame($streamId, $streamOffset, $data, $fin, $lengthPresent);
        }

        return match ($type) {
            0x00 => self::decodePadding($payload, $offset),
            0x01 => new PingFrame(),
            0x02, 0x03 => self::decodeAck($payload, $offset, $type === 0x03),
            0x04 => new ResetStreamFrame(
                VarInt::decode($payload, $offset),
                VarInt::decode($payload, $offset),
                VarInt::decode($payload, $offset),
            ),
            0x05 => new StopSendingFrame(
                VarInt::decode($payload, $offset),
                VarInt::decode($payload, $offset),
            ),
            0x06 => self::decodeCrypto($payload, $offset),
            0x07 => self::decodeNewToken($payload, $offset),
            0x10 => new MaxDataFrame(VarInt::decode($payload, $offset)),
            0x11 => new MaxStreamDataFrame(
                VarInt::decode($payload, $offset),
                VarInt::decode($payload, $offset),
            ),
            0x12 => new MaxStreamsFrame(VarInt::decode($payload, $offset), true),
            0x13 => new MaxStreamsFrame(VarInt::decode($payload, $offset), false),
            0x14 => new DataBlockedFrame(VarInt::decode($payload, $offset)),
            0x15 => new StreamDataBlockedFrame(
                VarInt::decode($payload, $offset),
                VarInt::decode($payload, $offset),
            ),
            0x16 => new StreamsBlockedFrame(VarInt::decode($payload, $offset), true),
            0x17 => new StreamsBlockedFrame(VarInt::decode($payload, $offset), false),
            0x18 => self::decodeNewConnectionId($payload, $offset),
            0x19 => new RetireConnectionIdFrame(VarInt::decode($payload, $offset)),
            0x1A => new PathChallengeFrame(self::take($payload, $offset, 8)),
            0x1B => new PathResponseFrame(self::take($payload, $offset, 8)),
            0x1C, 0x1D => self::decodeConnectionClose($payload, $offset, $type === 0x1D),
            0x1E => new HandshakeDoneFrame(),
            0x24 => new ResetStreamAtFrame(
                VarInt::decode($payload, $offset),
                VarInt::decode($payload, $offset),
                VarInt::decode($payload, $offset),
                VarInt::decode($payload, $offset),
            ),
            0x30 => new DatagramFrame(self::take($payload, $offset, \strlen($payload) - $offset), false),
            0x31 => self::decodeDatagram($payload, $offset),
            default => throw new QuicException('Unknown QUIC frame type: ' . $type),
        };
    }

    /**
     * @return list<Frame>
     */
    public static function decodeAll(string $payload): array
    {
        $frames = [];
        $offset = 0;
        $length = \strlen($payload);

        try {
            while ($offset < $length) {
                $frames[] = self::decodeFrame($payload, $offset);
            }
        } catch (InvalidArgumentException $exception) {
            throw new QuicException($exception->getMessage(), 0x07);
        }

        return $frames;
    }

    private static function encodeAck(AckFrame $frame): string
    {
        $bytes = ($frame->ecn === null ? "\x02" : "\x03")
            . VarInt::encode($frame->largestAcknowledged)
            . VarInt::encode($frame->ackDelay)
            . VarInt::encode(\count($frame->ackRanges))
            . VarInt::encode($frame->firstAckRange);

        foreach ($frame->ackRanges as $range) {
            $bytes .= VarInt::encode($range['gap']) . VarInt::encode($range['length']);
        }

        if ($frame->ecn !== null) {
            $bytes .= VarInt::encode($frame->ecn->ect0)
                . VarInt::encode($frame->ecn->ect1)
                . VarInt::encode($frame->ecn->ce);
        }

        return $bytes;
    }

    private static function encodeStream(StreamFrame $frame): string
    {
        $bytes = \pack('C', $frame->frameType()) . VarInt::encode($frame->streamId);

        if ($frame->offset > 0) {
            $bytes .= VarInt::encode($frame->offset);
        }

        if ($frame->lengthPresent) {
            $bytes .= VarInt::encode(\strlen($frame->data));
        }

        return $bytes . $frame->data;
    }

    private static function encodeDatagram(DatagramFrame $frame): string
    {
        if (!$frame->lengthPresent) {
            return "\x30" . $frame->data;
        }

        return "\x31" . VarInt::encode(\strlen($frame->data)) . $frame->data;
    }

    private static function decodeDatagram(string $payload, int &$offset): DatagramFrame
    {
        $length = VarInt::decode($payload, $offset);

        return new DatagramFrame(self::take($payload, $offset, $length), true);
    }

    private static function encodeConnectionClose(ConnectionCloseFrame $frame): string
    {
        $bytes = ($frame->application ? "\x1d" : "\x1c") . VarInt::encode($frame->errorCode);

        if (!$frame->application) {
            $bytes .= VarInt::encode($frame->frameType);
        }

        return $bytes . VarInt::encode(\strlen($frame->reason)) . $frame->reason;
    }

    private static function decodePadding(string $payload, int &$offset): PaddingFrame
    {
        $length = \strlen($payload);

        if ($offset >= $length || $payload[$offset] !== "\0") {
            return new PaddingFrame(1);
        }

        $skip = \strspn($payload, "\0", $offset);
        $offset += $skip;

        return new PaddingFrame(1 + $skip);
    }

    private static function decodeAck(string $payload, int &$offset, bool $ecn): AckFrame
    {
        $largest = VarInt::decode($payload, $offset);
        $delay = VarInt::decode($payload, $offset);
        $rangeCount = VarInt::decode($payload, $offset);
        $firstRange = VarInt::decode($payload, $offset);

        if ($rangeCount > 1_000_000) {
            throw new QuicException('ACK range count is unreasonably large', 0x07);
        }

        if ($firstRange > $largest) {
            throw new QuicException('ACK first range exceeds largest acknowledged', 0x07);
        }

        $ranges = [];

        for ($index = 0; $index < $rangeCount; $index++) {
            $ranges[] = [
                'gap' => VarInt::decode($payload, $offset),
                'length' => VarInt::decode($payload, $offset),
            ];
        }

        $ecnCounts = null;

        if ($ecn) {
            $ecnCounts = new AckEcnCounts(
                VarInt::decode($payload, $offset),
                VarInt::decode($payload, $offset),
                VarInt::decode($payload, $offset),
            );
        }

        return new AckFrame($largest, $delay, $firstRange, $ranges, $ecnCounts);
    }

    private static function decodeCrypto(string $payload, int &$offset): CryptoFrame
    {
        $cryptoOffset = VarInt::decode($payload, $offset);
        $length = VarInt::decode($payload, $offset);

        return new CryptoFrame($cryptoOffset, self::take($payload, $offset, $length));
    }

    private static function decodeNewToken(string $payload, int &$offset): NewTokenFrame
    {
        $length = VarInt::decode($payload, $offset);

        return new NewTokenFrame(self::take($payload, $offset, $length));
    }

    private static function decodeNewConnectionId(string $payload, int &$offset): NewConnectionIdFrame
    {
        $sequenceNumber = VarInt::decode($payload, $offset);
        $retirePriorTo = VarInt::decode($payload, $offset);
        $length = \ord(self::take($payload, $offset, 1));

        if ($length < 1 || $length > ConnectionId::MAX_LENGTH) {
            throw new QuicException('NEW_CONNECTION_ID length must be between 1 and 20');
        }

        $connectionId = new ConnectionId(self::take($payload, $offset, $length));
        $token = self::take($payload, $offset, 16);

        return new NewConnectionIdFrame($sequenceNumber, $retirePriorTo, $connectionId, $token);
    }

    private static function decodeConnectionClose(string $payload, int &$offset, bool $application): ConnectionCloseFrame
    {
        $errorCode = VarInt::decode($payload, $offset);
        $frameType = $application ? 0 : VarInt::decode($payload, $offset);
        $reasonLength = VarInt::decode($payload, $offset);
        $reason = self::take($payload, $offset, $reasonLength);

        return new ConnectionCloseFrame($errorCode, $frameType, $reason, $application);
    }

    private static function take(string $payload, int &$offset, int $length): string
    {
        if ($length < 0 || $offset + $length > \strlen($payload)) {
            throw new QuicException('Truncated QUIC frame');
        }

        $bytes = $length === 0 ? '' : \substr($payload, $offset, $length);
        $offset += $length;

        return $bytes;
    }
}
