<?php

declare(strict_types=1);

namespace Renesans\Quic\WebTransport\Http2\Internal;

/**
 * Bounded pending-datagram queue and datagram callback fan-out.
 *
 * @internal
 */
final class DatagramQueue
{
    public const int MAX_PENDING_DATAGRAMS = 1024;

    public const int MAX_PENDING_DATAGRAM_BYTES = 1_048_576;

    /** @var list<callable(string): void> */
    private array $callbacks = [];

    /** @var list<string> */
    private array $pending = [];

    private int $pendingBytes = 0;

    /**
     * @param callable(string): void $callback
     */
    public function onDatagram(callable $callback): void
    {
        $this->callbacks[] = $callback;

        if ($this->pending !== []) {
            $datagrams = $this->pending;
            $this->pending = [];
            $this->pendingBytes = 0;

            foreach ($datagrams as $datagram) {
                $callback($datagram);
            }
        }
    }

    public function deliver(string $payload, bool $established): void
    {
        if (!$established || $this->callbacks === []) {
            $length = \strlen($payload);

            if (
                \count($this->pending) >= self::MAX_PENDING_DATAGRAMS
                || $this->pendingBytes + $length > self::MAX_PENDING_DATAGRAM_BYTES
            ) {
                return;
            }

            $this->pending[] = $payload;
            $this->pendingBytes += $length;

            return;
        }

        foreach ($this->callbacks as $callback) {
            $callback($payload);
        }
    }

    public function flushPending(): void
    {
        if ($this->callbacks === [] || $this->pending === []) {
            return;
        }

        $datagrams = $this->pending;
        $this->pending = [];
        $this->pendingBytes = 0;

        foreach ($datagrams as $datagram) {
            foreach ($this->callbacks as $callback) {
                $callback($datagram);
            }
        }
    }

    public function clear(): void
    {
        $this->pending = [];
        $this->pendingBytes = 0;
    }

    public function pendingCount(): int
    {
        return \count($this->pending);
    }

    public function pendingBytes(): int
    {
        return $this->pendingBytes;
    }
}
