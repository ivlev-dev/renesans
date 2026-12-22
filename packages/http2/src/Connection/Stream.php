<?php

declare(strict_types=1);

namespace Renesans\Http2\Connection;

use InvalidArgumentException;
use Renesans\Http2\Frame;

/**
 * Shared per-stream state, flow-control windows and lifecycle transitions.
 * Transport-specific connection classes may extend it with their own buffers
 * and waiters.
 */
class Stream
{
    public const int DEFAULT_WINDOW = 65535;
    public const int MAX_WINDOW = 0x7FFFFFFF;

    public bool $headersSent = false;

    public bool $headersReceived = false;

    public bool $endStreamSent = false;

    public bool $endStreamReceived = false;

    public bool $reset = false;

    public int $pendingReceiveCredit = 0;

    public function __construct(
        public readonly int $id,
        public readonly bool $localInitiated,
        public int $sendWindow,
        public int $receiveWindow = self::DEFAULT_WINDOW,
    ) {
        if ($id < 1 || $id > Frame::MAX_STREAM_ID) {
            throw new InvalidArgumentException('Stream ID must be in range 1..2147483647');
        }
    }

    public function state(): StreamState
    {
        if ($this->reset) {
            return StreamState::Closed;
        }

        if ($this->endStreamSent && $this->endStreamReceived) {
            return StreamState::Closed;
        }

        if ($this->endStreamSent) {
            return StreamState::HalfClosedLocal;
        }

        if ($this->endStreamReceived) {
            return StreamState::HalfClosedRemote;
        }

        return StreamState::Open;
    }

    public function isClosed(): bool
    {
        return $this->state() === StreamState::Closed;
    }

    public function canSend(): bool
    {
        return $this->state()->canSend();
    }

    public function canReceive(): bool
    {
        return $this->state()->canReceive();
    }

    public function markHeadersSent(): void
    {
        $this->headersSent = true;
    }

    public function markHeadersReceived(): void
    {
        $this->headersReceived = true;
    }

    public function markLocalEnd(): void
    {
        $this->endStreamSent = true;
    }

    public function markRemoteEnd(): void
    {
        $this->endStreamReceived = true;
    }

    public function markReset(): void
    {
        $this->reset = true;
        $this->endStreamSent = true;
        $this->endStreamReceived = true;
        $this->pendingReceiveCredit = 0;
    }

    public function pendingReceiveCredit(): int
    {
        return $this->pendingReceiveCredit;
    }
}
