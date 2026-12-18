<?php

declare(strict_types=1);

namespace Renesans\Oidc\Client;

final readonly class OidcAuthorizationRequest
{
    /**
     * @param list<string> $scopes
     * @param array<string, string> $parameters
     */
    public function __construct(
        public string $url,
        public string $state,
        public string $nonce,
        public ?string $codeVerifier = null,
        public ?string $codeChallenge = null,
        public ?string $codeChallengeMethod = null,
        public array $scopes = [],
        public ?string $redirectUri = null,
        public array $parameters = [],
    ) {
    }

    public function getUrl(): string
    {
        return $this->url;
    }

    public function getState(): string
    {
        return $this->state;
    }

    public function getNonce(): string
    {
        return $this->nonce;
    }
}
