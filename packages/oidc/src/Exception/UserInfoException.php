<?php

declare(strict_types=1);

namespace Renesans\Oidc\Exception;

final class UserInfoException extends OidcException
{
    public function __construct(
        string $message,
        private readonly int $httpStatus = 0,
        private readonly ?string $error = null,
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
}
