<?php

declare(strict_types=1);

namespace Renesans\Oidc\Client;

use InvalidArgumentException;

final readonly class OidcToken
{
    public OidcClaims $idTokenClaims;

    /**
     * @param list<string> $scopes
     * @param array<string, mixed>|null $userinfo
     * @param array<string, mixed>|null $rawResponse
     */
    public function __construct(
        public string $accessToken,
        public string $idToken,
        public OidcClaims $claims,
        public string $tokenType = 'Bearer',
        public ?string $refreshToken = null,
        public ?int $expiresAt = null,
        public array $scopes = [],
        public ?array $userinfo = null,
        public ?array $rawResponse = null,
    ) {
        if (trim($accessToken) === '') {
            throw new InvalidArgumentException('Access token must not be empty');
        }

        if (trim($idToken) === '') {
            throw new InvalidArgumentException('ID token must not be empty');
        }

        foreach ($scopes as $scope) {
            if (trim($scope) === '') {
                throw new InvalidArgumentException('Scopes must be non-empty strings');
            }
        }

        $this->idTokenClaims = $claims;
    }

    public function hasRefreshToken(): bool
    {
        return $this->refreshToken !== null && $this->refreshToken !== '';
    }

    public function isExpired(?int $now = null, int $leeway = 0): bool
    {
        if ($this->expiresAt === null) {
            return false;
        }

        $current = $now ?? time();

        return $current + $leeway >= $this->expiresAt;
    }

    public function getExpiresIn(?int $now = null): ?int
    {
        if ($this->expiresAt === null) {
            return null;
        }

        return max(0, $this->expiresAt - ($now ?? time()));
    }

    public function getClaims(): OidcClaims
    {
        return $this->claims;
    }

    public function getSubject(): ?string
    {
        return $this->claims->getSubject();
    }
}
