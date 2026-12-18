<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server;

use Renesans\OAuth2\Server\Model\AccessToken;
use Renesans\OAuth2\Server\Model\ScopeSet;

final readonly class AccessTokenContext
{
    public function __construct(
        public AccessToken $token,
        public ScopeSet $scopes,
        public ?string $userId,
        public string $clientId,
    ) {
    }

    public function subject(): string
    {
        return $this->userId ?? $this->clientId;
    }

    public function hasScope(string $scope): bool
    {
        return $this->scopes->contains($scope);
    }

    public function isClientCredentials(): bool
    {
        return $this->userId === null;
    }
}
