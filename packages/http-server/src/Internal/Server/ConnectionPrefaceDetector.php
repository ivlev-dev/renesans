<?php

declare(strict_types=1);

namespace Renesans\Http\Internal\Server;

use Renesans\Http\HttpServerOptions;
use Renesans\Http\Internal\ConnectionReader;
use Renesans\Http2\ConnectionPreface;
use Renesans\Http2\ErrorCode;
use Renesans\Http2\FrameCodec;
use Renesans\Http2\GoAway;
use Renesans\Server\Connection;
use Throwable;

/**
 * Detects, consumes and rejects the HTTP/2 connection preface with the
 * timeout derived from the server options.
 *
 * @internal
 */
final class ConnectionPrefaceDetector
{
    public function __construct(
        private readonly HttpServerOptions $options,
    ) {
    }

    public function timeout(): float
    {
        $keepAlive = $this->options->keepAliveTimeout;
        $header = $this->options->requestHeaderTimeout;

        if ($keepAlive > 0.0 && $header > 0.0) {
            return \min($keepAlive, $header);
        }

        return $keepAlive > 0.0 ? $keepAlive : $header;
    }

    public function peek(ConnectionReader $reader): bool
    {
        return $reader->peekPrefix(ConnectionPreface::BYTES, $this->timeout());
    }

    public function consume(ConnectionReader $reader): void
    {
        $reader->readExact(\strlen(ConnectionPreface::BYTES));
    }

    public function sendProtocolError(Connection $connection): void
    {
        try {
            $frame = GoAway::encode(0, ErrorCode::PROTOCOL_ERROR, 'Invalid HTTP/2 connection preface');
            $connection->write(FrameCodec::encode($frame));
        } catch (Throwable) {
            // Best-effort protocol error notification; the connection is closed anyway.
        }
    }
}
