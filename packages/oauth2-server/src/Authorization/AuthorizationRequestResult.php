<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Authorization;

use Renesans\OAuth2\Server\Model\ScopeSet;

final readonly class AuthorizationRequestResult
{
    public function __construct(
        public bool $approved,
        public ?string $userId = null,
        public ?ScopeSet $scopes = null,
        public ?int $authTime = null,
        public string $error = 'access_denied',
        public string $errorDescription = '',
    ) {
    }

    public static function approve(string $userId, ?ScopeSet $scopes = null, ?int $authTime = null): self
    {
        return new self(
            approved: true,
            userId: $userId,
            scopes: $scopes,
            authTime: $authTime,
        );
    }

    public static function deny(string $error = 'access_denied', string $errorDescription = ''): self
    {
        return new self(
            approved: false,
            error: $error,
            errorDescription: $errorDescription,
        );
    }
}
