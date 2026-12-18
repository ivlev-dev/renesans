<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Client\Exception;

class TokenRequestException extends OAuth2ClientException
{
    public function __construct(
        string $message = 'Token request failed',
        public readonly ?string $error = null,
        public readonly ?string $errorDescription = null,
        public readonly ?int $statusCode = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
