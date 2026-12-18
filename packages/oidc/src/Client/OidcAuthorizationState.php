<?php

declare(strict_types=1);

namespace Renesans\Oidc\Client;

use InvalidArgumentException;

final readonly class OidcAuthorizationState
{
    /**
     * @param list<string> $scopes
     */
    public function __construct(
        public string $state,
        public ?string $codeVerifier = null,
        public ?string $redirectUri = null,
        public array $scopes = [],
        public ?string $nonce = null,
        public int $createdAt = 0,
        public int $expiresAt = 0,
        public ?int $maxAge = null,
    ) {
        if (trim($state) === '') {
            throw new InvalidArgumentException('State must not be empty');
        }

        foreach ($scopes as $scope) {
            if (trim($scope) === '') {
                throw new InvalidArgumentException('Scopes must be non-empty strings');
            }
        }

        if ($createdAt < 0) {
            throw new InvalidArgumentException('createdAt must not be negative');
        }
    }

    public function isExpired(?int $now = null, int $leeway = 0): bool
    {
        return ($now ?? time()) + $leeway >= $this->expiresAt;
    }
}
