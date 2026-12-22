<?php

declare(strict_types=1);

namespace Renesans\Quic\WebTransport\Http2;

use Renesans\Http2\Connection\Stream;

/**
 * Per-stream state of the HTTP/2 wire connection.
 *
 * @internal
 */
final class Http2StreamState extends Stream
{
    public string $sendBuffer = '';

    public bool $finQueued = false;

    public function __construct(
        int $id,
        int $sendWindow,
        int $receiveWindow,
        bool $localInitiated,
    ) {
        parent::__construct($id, $localInitiated, $sendWindow, $receiveWindow);
    }
}
