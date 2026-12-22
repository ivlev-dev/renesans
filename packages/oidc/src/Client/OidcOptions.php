<?php

declare(strict_types=1);

namespace Renesans\Oidc\Client;

use Closure;
use Renesans\Jwt\Key\KeyInterface;
use Renesans\Oidc\Exception\InvalidConfigurationException;
use Renesans\Oidc\Support\Url;

readonly class OidcOptions
{
    public const AUTH_CLIENT_SECRET_BASIC = 'client_secret_basic';

    public const AUTH_CLIENT_SECRET_POST = 'client_secret_post';

    public const AUTH_NONE = 'none';

    public string $issuer;

    public string $clientId;

    public ?string $clientSecret;

    public string $redirectUri;

    /**
     * @var list<string>
     */
    public array $scopes;

    public string $responseType;

    public bool $usePkce;

    public int $leewaySeconds;

    public int $discoveryTtlSeconds;

    public ?int $maxAge;

    public ?string $postLogoutRedirectUri;

    public string $tokenEndpointAuthMethod;

    public ?KeyInterface $dpopKey;

    public bool $allowInsecureHttp;

    /**
     * @var list<string>
     */
    public array $allowedEndpointHosts;

    /**
     * @var (Closure(): int)|null
     */
    private ?Closure $clock;

    /**
     * @param list<string> $scopes
     * @param array<array-key, mixed> $allowedEndpointHosts
     * @param (Closure(): int)|null $clock
     */
    public function __construct(
        string $issuer,
        string $clientId,
        ?string $clientSecret,
        string $redirectUri,
        array $scopes = ['openid', 'profile', 'email'],
        string $responseType = 'code',
        bool $usePkce = true,
        int $leewaySeconds = 30,
        int $discoveryTtlSeconds = 3600,
        ?Closure $clock = null,
        ?int $maxAge = null,
        ?string $postLogoutRedirectUri = null,
        ?string $tokenEndpointAuthMethod = null,
        ?KeyInterface $dpopKey = null,
        bool $allowInsecureHttp = false,
        array $allowedEndpointHosts = [],
    ) {
        try {
            $normalizedIssuer = Url::normalizeIssuer($issuer, $allowInsecureHttp);
            $normalizedEndpointHosts = Url::normalizeEndpointHosts($allowedEndpointHosts);
        } catch (\InvalidArgumentException $exception) {
            throw new InvalidConfigurationException($exception->getMessage(), 0, $exception);
        }

        if (trim($clientId) === '') {
            throw new InvalidConfigurationException('Client ID must not be empty');
        }

        if (!Url::isRedirectUri($redirectUri)) {
            throw new InvalidConfigurationException('redirectUri must be a valid absolute URI');
        }

        $this->validateScopes($scopes);

        if ($responseType !== 'code') {
            throw new InvalidConfigurationException('Only responseType "code" is supported');
        }

        if ($leewaySeconds < 0) {
            throw new InvalidConfigurationException('Leeway must not be negative');
        }

        if ($discoveryTtlSeconds < 1) {
            throw new InvalidConfigurationException('Discovery TTL must be positive');
        }

        if ($maxAge !== null && $maxAge < 0) {
            throw new InvalidConfigurationException('maxAge must not be negative');
        }

        if ($postLogoutRedirectUri !== null) {
            if ($postLogoutRedirectUri === '') {
                $postLogoutRedirectUri = null;
            } elseif (!Url::isRedirectUri($postLogoutRedirectUri)) {
                throw new InvalidConfigurationException('postLogoutRedirectUri must be a valid absolute URI');
            }
        }

        $secret = $clientSecret === '' ? null : $clientSecret;
        $method = $tokenEndpointAuthMethod
            ?? ($secret !== null ? self::AUTH_CLIENT_SECRET_BASIC : self::AUTH_NONE);

        if (!in_array($method, [self::AUTH_CLIENT_SECRET_BASIC, self::AUTH_CLIENT_SECRET_POST, self::AUTH_NONE], true)) {
            throw new InvalidConfigurationException('Unsupported token endpoint auth method: ' . $method);
        }

        if ($method !== self::AUTH_NONE && $secret === null) {
            throw new InvalidConfigurationException('Client secret is required for auth method ' . $method);
        }

        if ($method === self::AUTH_NONE && $secret !== null) {
            throw new InvalidConfigurationException('Auth method none must not be combined with a client secret');
        }

        $this->issuer = $normalizedIssuer;
        $this->clientId = $clientId;
        $this->clientSecret = $secret;
        $this->redirectUri = $redirectUri;
        $this->scopes = $scopes;
        $this->responseType = $responseType;
        $this->usePkce = $usePkce;
        $this->leewaySeconds = $leewaySeconds;
        $this->discoveryTtlSeconds = $discoveryTtlSeconds;
        $this->maxAge = $maxAge;
        $this->postLogoutRedirectUri = $postLogoutRedirectUri;
        $this->tokenEndpointAuthMethod = $method;
        $this->dpopKey = $dpopKey;
        $this->allowInsecureHttp = $allowInsecureHttp;
        $this->allowedEndpointHosts = $normalizedEndpointHosts;
        $this->clock = $clock;
    }

    public function now(): int
    {
        if ($this->clock === null) {
            return time();
        }

        return ($this->clock)();
    }

    /**
     * @return (Closure(): int)|null
     */
    public function clock(): ?Closure
    {
        return $this->clock;
    }

    /**
     * @param list<string> $scopes
     */
    private function validateScopes(array $scopes): void
    {
        foreach ($scopes as $scope) {
            if (trim($scope) === '' || strpbrk($scope, " \t\n\r\f\v") !== false) {
                throw new InvalidConfigurationException('Scopes must be non-empty tokens without whitespace');
            }
        }
    }
}
