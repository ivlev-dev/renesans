<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Client;

use Renesans\Jwt\Key\KeyInterface;
use Renesans\NetworkPolicy\IpAddressPolicy;
use Renesans\OAuth2\Client\Exception\InvalidConfigurationException;

final readonly class OAuth2ClientOptions
{
    public const AUTH_CLIENT_SECRET_BASIC = 'client_secret_basic';

    public const AUTH_CLIENT_SECRET_POST = 'client_secret_post';

    public const AUTH_NONE = 'none';

    public string $clientId;

    public ?string $clientSecret;

    public ?string $redirectUri;

    public string $authorizationEndpoint;

    public string $tokenEndpoint;

    public ?string $revocationEndpoint;

    public ?string $introspectionEndpoint;

    /**
     * @var list<string>
     */
    public array $scopes;

    public string $tokenEndpointAuthMethod;

    /**
     * @var array<string, string>
     */
    public array $defaultHeaders;

    public int $leeway;

    public ?KeyInterface $dpopKey;

    public ?string $pushedAuthorizationEndpoint;

    public ?string $deviceAuthorizationEndpoint;

    public bool $allowInsecureHttp;

    public bool $allowUnsafeRedirectingClient;

    /**
     * @var (\Closure(): int)|null
     */
    public ?\Closure $clock;

    /**
     * @param list<string> $scopes
     * @param array<string, string> $defaultHeaders
     * @param (\Closure(): int)|null $clock
     */
    public function __construct(
        string $clientId,
        ?string $clientSecret,
        ?string $redirectUri,
        string $authorizationEndpoint,
        string $tokenEndpoint,
        ?string $revocationEndpoint = null,
        ?string $introspectionEndpoint = null,
        array $scopes = [],
        ?string $tokenEndpointAuthMethod = null,
        array $defaultHeaders = [],
        int $leeway = 30,
        ?\Closure $clock = null,
        ?KeyInterface $dpopKey = null,
        ?string $pushedAuthorizationEndpoint = null,
        ?string $deviceAuthorizationEndpoint = null,
        bool $allowInsecureHttp = false,
        bool $allowUnsafeRedirectingClient = false,
    ) {
        if (trim($clientId) === '') {
            throw new InvalidConfigurationException('Client ID must not be empty');
        }

        $this->validateUrl('authorizationEndpoint', $authorizationEndpoint, $allowInsecureHttp);
        $this->validateUrl('tokenEndpoint', $tokenEndpoint, $allowInsecureHttp);

        if ($redirectUri !== null && $redirectUri !== '') {
            $this->validateUrl('redirectUri', $redirectUri, $allowInsecureHttp);
        } else {
            $redirectUri = null;
        }

        if ($revocationEndpoint !== null) {
            $this->validateUrl('revocationEndpoint', $revocationEndpoint, $allowInsecureHttp);
        }

        if ($introspectionEndpoint !== null) {
            $this->validateUrl('introspectionEndpoint', $introspectionEndpoint, $allowInsecureHttp);
        }

        if ($pushedAuthorizationEndpoint !== null) {
            $this->validateUrl('pushedAuthorizationEndpoint', $pushedAuthorizationEndpoint, $allowInsecureHttp);
        }

        if ($deviceAuthorizationEndpoint !== null) {
            $this->validateUrl('deviceAuthorizationEndpoint', $deviceAuthorizationEndpoint, $allowInsecureHttp);
        }

        $this->validateScopes($scopes);
        $this->validateHeaders($defaultHeaders);

        if ($leeway < 0) {
            throw new InvalidConfigurationException('Leeway must not be negative');
        }

        $method = $tokenEndpointAuthMethod
            ?? ($clientSecret !== null && $clientSecret !== '' ? self::AUTH_CLIENT_SECRET_BASIC : self::AUTH_NONE);

        if (!in_array($method, [self::AUTH_CLIENT_SECRET_BASIC, self::AUTH_CLIENT_SECRET_POST, self::AUTH_NONE], true)) {
            throw new InvalidConfigurationException('Unsupported token endpoint auth method: ' . $method);
        }

        if ($method !== self::AUTH_NONE && ($clientSecret === null || $clientSecret === '')) {
            throw new InvalidConfigurationException('Client secret is required for auth method ' . $method);
        }

        $this->clientId = $clientId;
        $this->clientSecret = $clientSecret;
        $this->redirectUri = $redirectUri;
        $this->authorizationEndpoint = $authorizationEndpoint;
        $this->tokenEndpoint = $tokenEndpoint;
        $this->revocationEndpoint = $revocationEndpoint;
        $this->introspectionEndpoint = $introspectionEndpoint;
        $this->scopes = $scopes;
        $this->tokenEndpointAuthMethod = $method;
        $this->defaultHeaders = $defaultHeaders;
        $this->leeway = $leeway;
        $this->dpopKey = $dpopKey;
        $this->pushedAuthorizationEndpoint = $pushedAuthorizationEndpoint;
        $this->deviceAuthorizationEndpoint = $deviceAuthorizationEndpoint;
        $this->allowInsecureHttp = $allowInsecureHttp;
        $this->allowUnsafeRedirectingClient = $allowUnsafeRedirectingClient;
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
     * @param list<string> $scopes
     */
    public function withScopes(array $scopes): self
    {
        return new self(
            $this->clientId,
            $this->clientSecret,
            $this->redirectUri,
            $this->authorizationEndpoint,
            $this->tokenEndpoint,
            $this->revocationEndpoint,
            $this->introspectionEndpoint,
            $scopes,
            $this->tokenEndpointAuthMethod,
            $this->defaultHeaders,
            $this->leeway,
            $this->clock,
            $this->dpopKey,
            $this->pushedAuthorizationEndpoint,
            $this->deviceAuthorizationEndpoint,
            $this->allowInsecureHttp,
            $this->allowUnsafeRedirectingClient,
        );
    }

    public function withRedirectUri(?string $redirectUri): self
    {
        return new self(
            $this->clientId,
            $this->clientSecret,
            $redirectUri,
            $this->authorizationEndpoint,
            $this->tokenEndpoint,
            $this->revocationEndpoint,
            $this->introspectionEndpoint,
            $this->scopes,
            $this->tokenEndpointAuthMethod,
            $this->defaultHeaders,
            $this->leeway,
            $this->clock,
            $this->dpopKey,
            $this->pushedAuthorizationEndpoint,
            $this->deviceAuthorizationEndpoint,
            $this->allowInsecureHttp,
            $this->allowUnsafeRedirectingClient,
        );
    }

    public function withLeeway(int $leeway): self
    {
        return new self(
            $this->clientId,
            $this->clientSecret,
            $this->redirectUri,
            $this->authorizationEndpoint,
            $this->tokenEndpoint,
            $this->revocationEndpoint,
            $this->introspectionEndpoint,
            $this->scopes,
            $this->tokenEndpointAuthMethod,
            $this->defaultHeaders,
            $leeway,
            $this->clock,
            $this->dpopKey,
            $this->pushedAuthorizationEndpoint,
            $this->deviceAuthorizationEndpoint,
            $this->allowInsecureHttp,
            $this->allowUnsafeRedirectingClient,
        );
    }

    public function withTokenEndpointAuthMethod(string $method): self
    {
        return new self(
            $this->clientId,
            $this->clientSecret,
            $this->redirectUri,
            $this->authorizationEndpoint,
            $this->tokenEndpoint,
            $this->revocationEndpoint,
            $this->introspectionEndpoint,
            $this->scopes,
            $method,
            $this->defaultHeaders,
            $this->leeway,
            $this->clock,
            $this->dpopKey,
            $this->pushedAuthorizationEndpoint,
            $this->deviceAuthorizationEndpoint,
            $this->allowInsecureHttp,
            $this->allowUnsafeRedirectingClient,
        );
    }

    private function validateUrl(string $name, string $value, bool $allowInsecureHttp): void
    {
        if ($value === '' || filter_var($value, FILTER_VALIDATE_URL) === false) {
            throw new InvalidConfigurationException($name . ' must be a valid URL');
        }

        $parts = parse_url($value);
        if (!is_array($parts)) {
            throw new InvalidConfigurationException($name . ' must be a valid URL');
        }

        $scheme = isset($parts['scheme']) ? strtolower((string) $parts['scheme']) : '';
        $host = isset($parts['host']) ? strtolower((string) $parts['host']) : '';

        if ($host === '' || $scheme === '' || isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidConfigurationException($name . ' must be an absolute HTTP(S) URL without userinfo');
        }

        if ($scheme === 'https') {
            return;
        }

        if ($scheme !== 'http') {
            throw new InvalidConfigurationException($name . ' must be an absolute HTTPS URL');
        }

        $isLoopback = $host === 'localhost'
            || str_ends_with($host, '.localhost')
            || (filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false && IpAddressPolicy::isLoopback(trim($host, '[]')));

        if (!$allowInsecureHttp || !$isLoopback) {
            throw new InvalidConfigurationException($name . ' must use HTTPS');
        }
    }

    /**
     * @param array<mixed> $scopes
     */
    private function validateScopes(array $scopes): void
    {
        foreach ($scopes as $scope) {
            if (!is_string($scope) || trim($scope) === '') {
                throw new InvalidConfigurationException('Scopes must be non-empty strings');
            }
        }
    }

    /**
     * @param array<mixed, mixed> $headers
     */
    private function validateHeaders(array $headers): void
    {
        foreach ($headers as $name => $value) {
            if (!is_string($name) || trim($name) === '') {
                throw new InvalidConfigurationException('Default header name must be a non-empty string');
            }

            if (!is_string($value) || str_contains($value, "\r") || str_contains($value, "\n")) {
                throw new InvalidConfigurationException('Default header value must be a string without CR/LF');
            }
        }
    }
}
