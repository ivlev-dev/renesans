<?php

declare(strict_types=1);

namespace Renesans\Quic\WebTransport\Http2;

/**
 * Transport-independent HTTP/2 stream primitive for WebTransport sessions.
 * A session owns exactly one HTTP/2 CONNECT stream; all WebTransport streams
 * are multiplexed as capsules carried in DATA frames on that stream.
 */
interface StreamTransport
{
    public function openConnectStream(): int;

    /**
     * @param list<array{0: string, 1: string}> $headers
     */
    public function sendHeaders(int $streamId, array $headers, bool $endStream = false): void;

    public function sendData(int $sessionId, int $streamId, string $data, bool $fin = false): void;

    public function resetStream(int $sessionId, int $streamId, int $errorCode): void;

    public function releaseStreamCredit(int $sessionId, int $bytes): void;

    public function isConnectStreamClosed(int $sessionId): bool;
}
