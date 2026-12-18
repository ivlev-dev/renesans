<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Exception;

use RuntimeException;
use Throwable;

class OAuth2Exception extends RuntimeException
{
    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        private readonly string $error,
        private readonly string $errorDescription = '',
        private readonly int $httpStatus = 400,
        private readonly array $headers = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($errorDescription !== '' ? $errorDescription : $error, 0, $previous);
    }

    public function getError(): string
    {
        return $this->error;
    }

    public function getErrorDescription(): string
    {
        return $this->errorDescription;
    }

    public function getHttpStatus(): int
    {
        return $this->httpStatus;
    }

    /**
     * @return array<string, string>
     */
    public function getHeaders(): array
    {
        return $this->headers;
    }
}
