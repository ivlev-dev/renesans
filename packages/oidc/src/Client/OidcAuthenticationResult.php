<?php

declare(strict_types=1);

namespace Renesans\Oidc\Client;

final readonly class OidcAuthenticationResult
{
    /**
     * @param array<string, mixed>|null $userinfo
     */
    public function __construct(
        public OidcToken $token,
        public OidcClaims $claims,
        public ?array $userinfo = null,
    ) {
    }

    public function accessToken(): string
    {
        return $this->token->accessToken;
    }

    public function refreshToken(): ?string
    {
        return $this->token->refreshToken;
    }

    public function idToken(): string
    {
        return $this->token->idToken;
    }

    public function idTokenClaims(): OidcClaims
    {
        return $this->claims;
    }

    public function subject(): ?string
    {
        return $this->claims->getSubject();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function userinfo(): ?array
    {
        return $this->userinfo;
    }
}
