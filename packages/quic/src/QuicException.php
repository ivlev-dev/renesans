<?php

declare(strict_types=1);

namespace Renesans\Quic;

use RuntimeException;

final class QuicException extends RuntimeException
{
    public function __construct(
        string $message = '',
        private readonly ?int $transportErrorCode = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public function transportErrorCode(): ?int
    {
        return $this->transportErrorCode;
    }
}
