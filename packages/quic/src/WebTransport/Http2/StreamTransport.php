<?php

declare(strict_types=1);

namespace Renesans\Quic\WebTransport\Http2;

/**
 * Transport-independent stream primitive for WebTransport over HTTP/2.
 */
interface StreamTransport
{
    public function openStream(int $sessionId, bool $bidirectional = true): int;

    /**
     * @param list<array{0: string, 1: string}> $headers
     */
    public function sendHeaders(int $streamId, array $headers, bool $endStream = false): void;

    public function sendData(int $sessionId, int $streamId, string $data, bool $fin = false): void;

    public function resetStream(int $sessionId, int $streamId, int $errorCode): void;
}
