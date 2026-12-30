<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Model;

use InvalidArgumentException;

final readonly class Client
{
    private ScopeSet $scopeSet;

    /**
     * @param list<string> $redirectUris
     * @param list<string> $allowedGrantTypes
     * @param list<string> $scopes
     * @param array<array-key, mixed> $jwks
     */
    public function __construct(
        public string $clientId,
        public string $name = '',
        public ?string $secretHash = null,
        public array $redirectUris = [],
        public array $allowedGrantTypes = ['authorization_code', 'refresh_token'],
        public array $scopes = [],
        public bool $confidential = false,
        public string $tokenEndpointAuthMethod = 'client_secret_basic',
        public bool $requirePushedAuthorizationRequests = false,
        public array $jwks = [],
    ) {
        if ($clientId === '') {
            throw new InvalidArgumentException('clientId must not be empty');
        }

        if ($this->confidential && ($secretHash === null || $secretHash === '')) {
            throw new InvalidArgumentException('Confidential clients require a secret hash');
        }

        if (!$this->confidential && $secretHash !== null) {
            throw new InvalidArgumentException('Public clients must not have a secret hash');
        }

        if (!in_array($this->tokenEndpointAuthMethod, ['client_secret_basic', 'client_secret_post', 'none'], true)) {
            throw new InvalidArgumentException('Invalid tokenEndpointAuthMethod');
        }

        if ($this->confidential && $this->tokenEndpointAuthMethod === 'none') {
            throw new InvalidArgumentException('Confidential clients must use a secret-based authentication method');
        }

        foreach ($redirectUris as $redirectUri) {
            if ($redirectUri === '') {
                throw new InvalidArgumentException('Redirect URIs must not be empty');
            }
        }

        foreach ($this->jwks as $key) {
            if (!is_array($key)) {
                throw new InvalidArgumentException('Client JWKS entries must be arrays');
            }
        }

        foreach ($allowedGrantTypes as $grantType) {
            if ($grantType === '') {
                throw new InvalidArgumentException('Allowed grant types must not be empty');
            }
        }

        $this->scopeSet = new ScopeSet($scopes);
    }

    /**
     * @param list<string> $redirectUris
     * @param list<string> $scopes
     * @param list<string> $allowedGrantTypes
     * @param array<array-key, mixed> $jwks
     */
    public static function confidential(
        string $clientId,
        #[\SensitiveParameter] string $secret,
        array $redirectUris = [],
        array $scopes = [],
        array $allowedGrantTypes = ['authorization_code', 'refresh_token'],
        string $name = '',
        string $tokenEndpointAuthMethod = 'client_secret_basic',
        bool $requirePushedAuthorizationRequests = false,
        array $jwks = [],
        ?string $secretPepper = null,
    ): self {
        if ($secret === '') {
            throw new InvalidArgumentException('Client secret must not be empty');
        }

        return new self(
            clientId: $clientId,
            name: $name,
            secretHash: self::hashSecret($secret, $secretPepper),
            redirectUris: $redirectUris,
            allowedGrantTypes: $allowedGrantTypes,
            scopes: $scopes,
            confidential: true,
            tokenEndpointAuthMethod: $tokenEndpointAuthMethod,
            requirePushedAuthorizationRequests: $requirePushedAuthorizationRequests,
            jwks: $jwks,
        );
    }

    /**
     * @param list<string> $redirectUris
     * @param list<string> $scopes
     * @param list<string> $allowedGrantTypes
     * @param array<array-key, mixed> $jwks
     */
    public static function public(
        string $clientId,
        array $redirectUris = [],
        array $scopes = [],
        array $allowedGrantTypes = ['authorization_code', 'refresh_token'],
        string $name = '',
        bool $requirePushedAuthorizationRequests = false,
        array $jwks = [],
    ): self {
        return new self(
            clientId: $clientId,
            name: $name,
            secretHash: null,
            redirectUris: $redirectUris,
            allowedGrantTypes: $allowedGrantTypes,
            scopes: $scopes,
            confidential: false,
            tokenEndpointAuthMethod: 'none',
            requirePushedAuthorizationRequests: $requirePushedAuthorizationRequests,
            jwks: $jwks,
        );
    }

    public static function hashSecret(#[\SensitiveParameter] string $secret, ?string $pepper = null): string
    {
        if ($pepper !== null && $pepper !== '') {
            return 'hmac-sha256$' . hash_hmac('sha256', $secret, $pepper);
        }

        return ClientSecretHasher::hash($secret);
    }

    public function isPublic(): bool
    {
        return !$this->confidential;
    }

    public function isConfidential(): bool
    {
        return $this->confidential;
    }

    public function checkSecret(#[\SensitiveParameter] string $secret, ?string $pepper = null): bool
    {
        if ($this->secretHash === null || $this->secretHash === '') {
            return false;
        }

        if (str_starts_with($this->secretHash, 'hmac-sha256$')) {
            if ($pepper === null || $pepper === '') {
                return false;
            }

            return hash_equals($this->secretHash, 'hmac-sha256$' . hash_hmac('sha256', $secret, $pepper));
        }

        return ClientSecretHasher::verify($this->secretHash, $secret);
    }

    public function supportsGrant(string $grantType): bool
    {
        return in_array($grantType, $this->allowedGrantTypes, true);
    }

    public function isAllowedRedirectUri(string $redirectUri): bool
    {
        return in_array($redirectUri, $this->redirectUris, true);
    }

    public function scopeSet(): ScopeSet
    {
        return $this->scopeSet;
    }

    public function requiresPushedAuthorizationRequests(): bool
    {
        return $this->requirePushedAuthorizationRequests;
    }

    public function hasJwks(): bool
    {
        return $this->jwks !== [];
    }
}
