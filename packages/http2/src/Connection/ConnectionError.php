<?php

declare(strict_types=1);

namespace Renesans\Http2\Connection;

use Renesans\Http2\ErrorCode;
use Renesans\Http2\Exception\Http2Exception;
use Throwable;

/**
 * Shared HTTP/2 connection or stream error carrying the wire error code.
 */
final class ConnectionError extends Http2Exception
{
    public function __construct(
        public readonly ErrorCode $errorCode,
        string $message = '',
        public readonly ?int $streamId = null,
        public readonly bool $streamError = false,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message !== '' ? $message : $errorCode->name, 0, $previous);
    }

    public static function connection(ErrorCode $errorCode, string $message, ?Throwable $previous = null): self
    {
        return new self($errorCode, $message, null, false, $previous);
    }

    public static function stream(
        int $streamId,
        ErrorCode $errorCode,
        string $message,
        ?Throwable $previous = null,
    ): self {
        return new self($errorCode, $message, $streamId, true, $previous);
    }

    public function isConnectionError(): bool
    {
        return !$this->streamError && $this->streamId === null;
    }
}
