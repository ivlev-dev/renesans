<?php

declare(strict_types=1);

namespace Renesans\Quic\WebTransport\Http2;

use RuntimeException;

/**
 * Internal session error carrying the HTTP/2 error code used to terminate
 * the WebTransport session/CONNECT stream.
 *
 * @internal
 */
final class WebTransportHttp2ProtocolException extends RuntimeException
{
    public function __construct(
        public readonly int $http2ErrorCode,
        string $message,
    ) {
        parent::__construct($message);
    }
}
