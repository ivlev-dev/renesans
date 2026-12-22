<?php

declare(strict_types=1);

namespace Renesans\Quic\Internal;

use Renesans\Quic\Frame\DatagramFrame;
use Renesans\Quic\Frame\Frame;
use Renesans\Quic\Frame\StreamFrame;

/**
 * Bounded buffer for application frames received before handshake authentication.
 *
 * @internal
 */
final class ConnectionPendingApplicationFrames
{
    private const int MAX_FRAMES = 256;
    private const int MAX_BYTES = 1_048_576;

    /** @var list<Frame> */
    private array $frames = [];

    private int $bytes = 0;

    public function isEmpty(): bool
    {
        return $this->frames === [];
    }

    /**
     * Returns false when the configured buffer bound is exceeded.
     */
    public function buffer(Frame $frame): bool
    {
        $bytes = match (true) {
            $frame instanceof StreamFrame => \strlen($frame->data),
            $frame instanceof DatagramFrame => \strlen($frame->data),
            default => 0,
        };

        if (\count($this->frames) >= self::MAX_FRAMES || $this->bytes + $bytes > self::MAX_BYTES) {
            return false;
        }

        $this->frames[] = $frame;
        $this->bytes += $bytes;

        return true;
    }

    /**
     * @return list<Frame>
     */
    public function drain(): array
    {
        $frames = $this->frames;
        $this->frames = [];
        $this->bytes = 0;

        return $frames;
    }
}
