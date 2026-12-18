<?php

declare(strict_types=1);

namespace Renesans\Oidc\Exception;

final class OidcProviderException extends OidcException
{
    public function __construct(
        string $message,
        private readonly int $httpStatus = 0,
        private readonly ?string $error = null,
        private readonly ?string $errorDescription = null,
    ) {
        parent::__construct($message);
    }

    public function getHttpStatus(): int
    {
        return $this->httpStatus;
    }

    public function getError(): ?string
    {
        return $this->error;
    }

    public function getErrorDescription(): ?string
    {
        return $this->errorDescription;
    }
}
