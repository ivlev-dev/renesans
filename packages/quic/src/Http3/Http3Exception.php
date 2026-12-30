<?php

declare(strict_types=1);

namespace Renesans\Quic\Http3;

use RuntimeException;
use Throwable;

final class Http3Exception extends RuntimeException
{
    public function __construct(
        string $message = '',
        int $code = 0,
        ?Throwable $previous = null,
        private readonly ?int $h3ErrorCode = null,
        private readonly ?int $streamId = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    public function errorCode(): ?int
    {
        return $this->h3ErrorCode;
    }

    public function streamId(): ?int
    {
        return $this->streamId;
    }
}
