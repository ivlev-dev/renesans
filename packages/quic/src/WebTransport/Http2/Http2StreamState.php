<?php

declare(strict_types=1);

namespace Renesans\Quic\WebTransport\Http2;

/**
 * Per-stream state of the HTTP/2 wire connection.
 *
 * @internal
 */
final class Http2StreamState
{
    public string $sendBuffer = '';

    public bool $finQueued = false;

    public bool $endStreamSent = false;

    public bool $endStreamReceived = false;

    public bool $headersSent = false;

    public bool $headersReceived = false;

    public bool $reset = false;

    public int $pendingReceiveCredit = 0;

    public function __construct(
        public readonly int $id,
        public int $sendWindow,
        public int $receiveWindow,
        public readonly bool $localInitiated,
    ) {
    }
}
