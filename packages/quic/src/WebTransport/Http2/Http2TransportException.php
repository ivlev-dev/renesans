<?php

declare(strict_types=1);

namespace Renesans\Quic\WebTransport\Http2;

use Renesans\Http2\ErrorCode;
use RuntimeException;

/**
 * Error raised for HTTP/2 wire-level violations or unsupported operations.
 */
final class Http2TransportException extends RuntimeException
{
    public function __construct(
        public readonly ErrorCode $errorCode,
        string $message,
    ) {
        parent::__construct($message);
    }
}
