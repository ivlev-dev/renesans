<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Client\Exception;

class OAuth2ServerErrorException extends OAuth2ClientException
{
    public function __construct(
        string $message = 'OAuth2 server error',
        public readonly ?int $statusCode = null,
        public readonly ?string $error = null,
        public readonly ?string $errorDescription = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
