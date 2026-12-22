<?php

declare(strict_types=1);

namespace Renesans\Quic\WebTransport\Http2;

/**
 * In-memory StreamTransport/DatagramTransport used to exercise the
 * WebTransport-over-HTTP/2 layer without a concrete HTTP/2 stack.
 */
final class InMemoryStreamTransport implements StreamTransport, DatagramTransport
{
    private int $nextStreamId;

    /** @var list<array<string, mixed>> */
    private array $sent = [];

    /** @var array<int, int> */
    private array $releasedCredit = [];

    /** @var list<callable(int, list<array{0: string, 1: string}>, bool): void> */
    private array $headerListeners = [];

    /** @var list<callable(int, int, string, bool): void> */
    private array $dataListeners = [];

    /** @var list<callable(int, string): void> */
    private array $datagramListeners = [];

    /** @var list<callable(int, int, int): void> */
    private array $resetListeners = [];

    public function __construct(int $firstStreamId = 1)
    {
        $this->nextStreamId = $firstStreamId;
    }

    /**
     * @param callable(int, list<array{0: string, 1: string}>, bool): void $listener
     */
    public function onHeaders(callable $listener): self
    {
        $this->headerListeners[] = $listener;

        return $this;
    }

    /**
     * @param callable(int, int, string, bool): void $listener
     */
    public function onData(callable $listener): self
    {
        $this->dataListeners[] = $listener;

        return $this;
    }

    /**
     * @param callable(int, string): void $listener
     */
    public function onDatagram(callable $listener): self
    {
        $this->datagramListeners[] = $listener;

        return $this;
    }

    /**
     * @param callable(int, int, int): void $listener
     */
    public function onReset(callable $listener): self
    {
        $this->resetListeners[] = $listener;

        return $this;
    }

    public function openConnectStream(): int
    {
        $streamId = $this->nextStreamId;
        $this->nextStreamId += 2;
        $this->sent[] = [
            'kind' => 'open-connect',
            'streamId' => $streamId,
        ];

        return $streamId;
    }

    public function sendHeaders(int $streamId, array $headers, bool $endStream = false): void
    {
        $this->sent[] = [
            'kind' => 'headers',
            'streamId' => $streamId,
            'headers' => $headers,
            'endStream' => $endStream,
        ];

        foreach ($this->headerListeners as $listener) {
            $listener($streamId, $headers, $endStream);
        }
    }

    public function sendData(int $sessionId, int $streamId, string $data, bool $fin = false): void
    {
        $this->sent[] = [
            'kind' => 'data',
            'sessionId' => $sessionId,
            'streamId' => $streamId,
            'data' => $data,
            'fin' => $fin,
        ];

        foreach ($this->dataListeners as $listener) {
            $listener($sessionId, $streamId, $data, $fin);
        }
    }

    public function resetStream(int $sessionId, int $streamId, int $errorCode): void
    {
        $this->sent[] = [
            'kind' => 'reset',
            'sessionId' => $sessionId,
            'streamId' => $streamId,
            'errorCode' => $errorCode,
        ];

        foreach ($this->resetListeners as $listener) {
            $listener($sessionId, $streamId, $errorCode);
        }
    }

    public function releaseStreamCredit(int $sessionId, int $bytes): void
    {
        if ($bytes <= 0) {
            return;
        }

        $this->releasedCredit[$sessionId] = ($this->releasedCredit[$sessionId] ?? 0) + $bytes;
    }

    public function isConnectStreamClosed(int $sessionId): bool
    {
        return false;
    }

    public function sendDatagram(int $sessionId, string $payload): void
    {
        $this->sent[] = [
            'kind' => 'datagram',
            'sessionId' => $sessionId,
            'payload' => $payload,
        ];

        foreach ($this->datagramListeners as $listener) {
            $listener($sessionId, $payload);
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function sent(): array
    {
        return $this->sent;
    }

    public function clearSent(): void
    {
        $this->sent = [];
    }

    /**
     * @return array<int, int>
     */
    public function releasedCredit(): array
    {
        return $this->releasedCredit;
    }
}
