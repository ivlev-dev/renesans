<?php

declare(strict_types=1);

namespace Renesans\Quic\WebTransport\Http2;

/**
 * Optional datagram capability for a WebTransport-over-HTTP/2 transport.
 */
interface DatagramTransport
{
    public function sendDatagram(int $sessionId, string $payload): void;
}
