<?php

declare(strict_types=1);

namespace Renesans\Http2\Connection;

/**
 * RFC 9113 stream lifecycle states.
 */
enum StreamState: string
{
    case Idle = 'idle';
    case Open = 'open';
    case HalfClosedLocal = 'half-closed-local';
    case HalfClosedRemote = 'half-closed-remote';
    case Closed = 'closed';

    public function isClosed(): bool
    {
        return $this === self::Closed;
    }

    public function canSend(): bool
    {
        return $this === self::Open || $this === self::HalfClosedRemote;
    }

    public function canReceive(): bool
    {
        return $this === self::Open || $this === self::HalfClosedLocal;
    }

    public function afterLocalEnd(): self
    {
        return match ($this) {
            self::Open => self::HalfClosedLocal,
            self::HalfClosedRemote => self::Closed,
            self::Idle => self::Idle,
            default => self::Closed,
        };
    }

    public function afterRemoteEnd(): self
    {
        return match ($this) {
            self::Open => self::HalfClosedRemote,
            self::HalfClosedLocal => self::Closed,
            self::Idle => self::Idle,
            default => self::Closed,
        };
    }
}
