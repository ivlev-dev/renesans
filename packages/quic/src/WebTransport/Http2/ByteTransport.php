<?php

declare(strict_types=1);

namespace Renesans\Quic\WebTransport\Http2;

/**
 * Duplex byte channel used by the HTTP/2 wire connection.
 *
 * Implementations are non-blocking: read() returns an empty string when no
 * bytes are currently available, write() returns the number of accepted bytes
 * (possibly zero) so the connection can retain the rest of its output buffer.
 */
interface ByteTransport
{
    public function read(): string;

    public function write(string $data): int;

    public function isEof(): bool;

    public function isClosed(): bool;

    public function close(): void;
}
