<?php

declare(strict_types=1);

namespace Renesans\Quic\WebTransport\Http2;

/**
 * Optional StreamTransport hook invoked when a WebTransport session is bound
 * to its transport, allowing connection adapters to route inbound frames.
 */
interface SessionAwareTransport
{
    public function bindSession(Http2WebTransportSession $session): void;
}
