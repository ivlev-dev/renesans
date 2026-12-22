<?php

declare(strict_types=1);

namespace Renesans\Quic\WebTransport\Http2\Internal;

use Renesans\Quic\WebTransport\Http2\Http2WebTransportSession;

/**
 * State machine and lifecycle callbacks of a WebTransport HTTP/2 session.
 *
 * @internal
 */
final class SessionLifecycle
{
    private bool $established = false;

    private bool $closed = false;

    private bool $rejected = false;

    private bool $draining = false;

    private bool $closedByPeer = false;

    private ?int $closeErrorCode = null;

    private string $closeReason = '';

    private ?int $drainErrorCode = null;

    private string $drainReason = '';

    private ?int $protocolErrorCode = null;

    /** @var list<callable(Http2WebTransportSession): void> */
    private array $establishedCallbacks = [];

    /** @var list<callable(Http2WebTransportSession): void> */
    private array $closedCallbacks = [];

    /** @var list<callable(Http2WebTransportSession): void> */
    private array $drainCallbacks = [];

    public function isEstablished(): bool
    {
        return $this->established;
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    public function isRejected(): bool
    {
        return $this->rejected;
    }

    public function isDraining(): bool
    {
        return $this->draining;
    }

    public function isClosedByPeer(): bool
    {
        return $this->closedByPeer;
    }

    public function closeErrorCode(): ?int
    {
        return $this->closeErrorCode;
    }

    public function closeReason(): string
    {
        return $this->closeReason;
    }

    public function drainErrorCode(): ?int
    {
        return $this->drainErrorCode;
    }

    public function drainReason(): string
    {
        return $this->drainReason;
    }

    public function protocolErrorCode(): ?int
    {
        return $this->protocolErrorCode;
    }

    /**
     * @param callable(Http2WebTransportSession): void $callback
     */
    public function onEstablished(Http2WebTransportSession $session, callable $callback): void
    {
        if ($this->established && !$this->closed) {
            $callback($session);

            return;
        }

        $this->establishedCallbacks[] = $callback;
    }

    /**
     * @param callable(Http2WebTransportSession): void $callback
     */
    public function onClosed(Http2WebTransportSession $session, callable $callback): void
    {
        if ($this->closed) {
            $callback($session);

            return;
        }

        $this->closedCallbacks[] = $callback;
    }

    /**
     * @param callable(Http2WebTransportSession): void $callback
     */
    public function onDraining(Http2WebTransportSession $session, callable $callback): void
    {
        if ($this->draining) {
            $callback($session);

            return;
        }

        $this->drainCallbacks[] = $callback;
    }

    public function markEstablished(Http2WebTransportSession $session): bool
    {
        if ($this->established || $this->closed) {
            return false;
        }

        $this->established = true;

        foreach ($this->establishedCallbacks as $callback) {
            $callback($session);
        }

        $this->establishedCallbacks = [];

        return true;
    }

    public function markRejected(): bool
    {
        if ($this->closed) {
            return false;
        }

        $this->rejected = true;

        return true;
    }

    public function markDraining(Http2WebTransportSession $session, ?int $errorCode, string $reason): void
    {
        if ($this->closed) {
            return;
        }

        $wasDraining = $this->draining;
        $this->draining = true;
        $this->drainErrorCode = $errorCode;
        $this->drainReason = $reason;

        if ($wasDraining) {
            return;
        }

        foreach ($this->drainCallbacks as $callback) {
            $callback($session);
        }

        $this->drainCallbacks = [];
    }

    public function finishClose(?int $errorCode, string $reason, bool $byPeer): bool
    {
        if ($this->closed) {
            return false;
        }

        $this->closed = true;
        $this->closedByPeer = $byPeer;
        $this->closeErrorCode = $errorCode;
        $this->closeReason = $reason;

        return true;
    }

    /**
     * @return list<callable(Http2WebTransportSession): void>
     */
    public function takeClosedCallbacks(): array
    {
        $callbacks = $this->closedCallbacks;
        $this->closedCallbacks = [];

        return $callbacks;
    }

    public function recordProtocolError(int $errorCode): void
    {
        $this->protocolErrorCode = $errorCode;
    }
}
