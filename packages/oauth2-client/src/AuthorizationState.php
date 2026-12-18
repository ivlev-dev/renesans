<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Client;

use InvalidArgumentException;

final readonly class AuthorizationState
{
    public string $state;

    public ?string $codeVerifier;

    public ?string $redirectUri;

    /**
     * @var list<string>
     */
    public array $scopes;

    public ?string $nonce;

    public int $createdAt;

    public int $expiresAt;

    /**
     * @param list<string> $scopes
     */
    public function __construct(
        string $state,
        ?string $codeVerifier = null,
        ?string $redirectUri = null,
        array $scopes = [],
        ?string $nonce = null,
        int $createdAt = 0,
        int $expiresAt = 0,
    ) {
        if (trim($state) === '') {
            throw new InvalidArgumentException('State must not be empty');
        }

        foreach ($scopes as $scope) {
            if (trim($scope) === '') {
                throw new InvalidArgumentException('Scopes must be non-empty strings');
            }
        }

        $resolvedCreatedAt = $createdAt === 0 ? time() : $createdAt;

        $this->state = $state;
        $this->codeVerifier = $codeVerifier;
        $this->redirectUri = $redirectUri;
        $this->scopes = $scopes;
        $this->nonce = $nonce;
        $this->createdAt = $resolvedCreatedAt;
        $this->expiresAt = $expiresAt === 0 ? $resolvedCreatedAt + 600 : $expiresAt;
    }

    public function isExpired(?int $now = null, int $leeway = 0): bool
    {
        return ($now ?? time()) + $leeway >= $this->expiresAt;
    }
}
