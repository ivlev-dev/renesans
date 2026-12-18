<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Authorization;

use Renesans\OAuth2\Server\Model\Client;
use Renesans\OAuth2\Server\Model\ScopeSet;

final readonly class AuthorizationRequest
{
    public function __construct(
        public Client $client,
        public string $redirectUri,
        public string $responseType,
        public ScopeSet $scopes,
        public ?string $state = null,
        public ?string $codeChallenge = null,
        public ?string $codeChallengeMethod = null,
        public ?string $nonce = null,
        public ?string $prompt = null,
        public ?string $responseMode = null,
        public ?string $dpopJkt = null,
    ) {
    }

    public function usesPkce(): bool
    {
        return $this->codeChallenge !== null;
    }

    public function requiresPkce(): bool
    {
        return $this->client->isPublic();
    }

    public function resolvedResponseMode(): string
    {
        return $this->responseMode === null || $this->responseMode === '' ? 'query' : $this->responseMode;
    }
}
