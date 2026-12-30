<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server;

use Renesans\OAuth2\Server\Authorization\AuthorizationDecisionInterface;
use Renesans\OAuth2\Server\Authorization\AuthorizationEndpoint;
use Renesans\OAuth2\Server\Authorization\AuthorizationRequestHandlerInterface;
use Renesans\OAuth2\Server\Authorization\AuthorizationService;
use Renesans\OAuth2\Server\Device\DeviceAuthorizationService;
use Renesans\OAuth2\Server\Device\DeviceUserCodeRateLimiterInterface;
use Renesans\OAuth2\Server\Dpop\DpopReplayStoreInterface;
use Renesans\OAuth2\Server\Dpop\InMemoryDpopReplayStore;
use Renesans\OAuth2\Server\Endpoint\DeviceAuthorizationEndpoint;
use Renesans\OAuth2\Server\Endpoint\DeviceVerificationEndpoint;
use Renesans\OAuth2\Server\Endpoint\IntrospectionEndpoint;
use Renesans\OAuth2\Server\Endpoint\PushedAuthorizationEndpoint;
use Renesans\OAuth2\Server\Endpoint\RevocationEndpoint;
use Renesans\OAuth2\Server\Endpoint\TokenEndpoint;
use Renesans\OAuth2\Server\Middleware\BearerTokenMiddleware;
use Renesans\OAuth2\Server\Middleware\DpopTokenMiddleware;
use Renesans\OAuth2\Server\Model\ScopeSet;
use Renesans\OAuth2\Server\Store\AccessTokenStoreInterface;
use Renesans\OAuth2\Server\Store\AuthorizationCodeStoreInterface;
use Renesans\OAuth2\Server\Store\ClientStoreInterface;
use Renesans\OAuth2\Server\Store\DeviceCodeStoreInterface;
use Renesans\OAuth2\Server\Store\InMemoryDeviceCodeStore;
use Renesans\OAuth2\Server\Store\InMemoryPushedAuthorizationRequestStore;
use Renesans\OAuth2\Server\Store\PushedAuthorizationRequestStoreInterface;
use Renesans\OAuth2\Server\Store\RefreshTokenStoreInterface;
use Renesans\OAuth2\Server\Security\RateLimiterInterface;
use Renesans\OAuth2\Server\Support\ServerMetadata;
use Renesans\OAuth2\Server\Token\TokenService;

final class OAuth2Server
{
    private readonly ServerOptions $options;

    private readonly PushedAuthorizationRequestStoreInterface $pushedAuthorizationRequests;

    private readonly DeviceCodeStoreInterface $deviceCodes;

    private readonly DpopReplayStoreInterface $dpopReplayStore;

    public function __construct(
        private readonly ClientStoreInterface $clients,
        private readonly AuthorizationCodeStoreInterface $codes,
        private readonly AccessTokenStoreInterface $accessTokens,
        private readonly RefreshTokenStoreInterface $refreshTokens,
        ?ServerOptions $options = null,
        ?PushedAuthorizationRequestStoreInterface $pushedAuthorizationRequests = null,
        ?DeviceCodeStoreInterface $deviceCodes = null,
        ?DpopReplayStoreInterface $dpopReplayStore = null,
    ) {
        $this->options = $options ?? new ServerOptions();
        $clock = fn (): int => $this->options->now();
        $this->pushedAuthorizationRequests = $pushedAuthorizationRequests ?? new InMemoryPushedAuthorizationRequestStore($clock);
        $this->deviceCodes = $deviceCodes ?? new InMemoryDeviceCodeStore($clock);
        $this->dpopReplayStore = $dpopReplayStore ?? new InMemoryDpopReplayStore($clock);
    }

    public function options(): ServerOptions
    {
        return $this->options;
    }

    public function clients(): ClientStoreInterface
    {
        return $this->clients;
    }

    public function authorizationCodes(): AuthorizationCodeStoreInterface
    {
        return $this->codes;
    }

    public function accessTokens(): AccessTokenStoreInterface
    {
        return $this->accessTokens;
    }

    public function refreshTokens(): RefreshTokenStoreInterface
    {
        return $this->refreshTokens;
    }

    public function pushedAuthorizationRequests(): PushedAuthorizationRequestStoreInterface
    {
        return $this->pushedAuthorizationRequests;
    }

    public function deviceCodes(): DeviceCodeStoreInterface
    {
        return $this->deviceCodes;
    }

    public function dpopReplayStore(): DpopReplayStoreInterface
    {
        return $this->dpopReplayStore;
    }

    public function tokenService(): TokenService
    {
        return new TokenService($this->accessTokens, $this->refreshTokens, $this->options);
    }

    public function tokenEndpoint(): TokenEndpoint
    {
        return new TokenEndpoint(
            $this->clients,
            $this->codes,
            $this->accessTokens,
            $this->refreshTokens,
            $this->options,
            $this->deviceCodes,
            $this->dpopReplayStore,
        );
    }

    public function authorizationService(): AuthorizationService
    {
        return new AuthorizationService($this->codes, $this->options);
    }

    /**
     * @param AuthorizationRequestHandlerInterface|callable $handler
     */
    public function authorizationEndpoint(
        AuthorizationRequestHandlerInterface|callable $handler,
        ?PushedAuthorizationRequestStoreInterface $parStore = null,
    ): AuthorizationEndpoint {
        return new AuthorizationEndpoint(
            $this->clients,
            $this->options,
            $handler,
            $parStore ?? $this->pushedAuthorizationRequests,
            $this->dpopReplayStore,
        );
    }

    /**
     * @param AuthorizationDecisionInterface|callable $decision
     */
    public function authorizationEndpointWithDecision(
        AuthorizationDecisionInterface|callable $decision,
        ?PushedAuthorizationRequestStoreInterface $parStore = null,
    ): AuthorizationEndpoint {
        return AuthorizationEndpoint::withDecision(
            $this->clients,
            $this->codes,
            $this->options,
            $decision,
            $parStore ?? $this->pushedAuthorizationRequests,
            $this->dpopReplayStore,
        );
    }

    public function pushedAuthorizationEndpoint(?RateLimiterInterface $rateLimiter = null): PushedAuthorizationEndpoint
    {
        return new PushedAuthorizationEndpoint(
            $this->clients,
            $this->pushedAuthorizationRequests,
            $this->options,
            $rateLimiter,
        );
    }

    public function deviceAuthorizationService(): DeviceAuthorizationService
    {
        return new DeviceAuthorizationService($this->deviceCodes, $this->options);
    }

    public function deviceAuthorizationEndpoint(?RateLimiterInterface $rateLimiter = null): DeviceAuthorizationEndpoint
    {
        return new DeviceAuthorizationEndpoint(
            $this->clients,
            $this->deviceCodes,
            $this->options,
            null,
            $rateLimiter,
        );
    }

    public function deviceVerificationEndpoint(
        ?DeviceUserCodeRateLimiterInterface $rateLimiter = null,
        ?\Closure $csrfValidator = null,
        ?string $csrfSecret = null,
        bool $allowOriginlessBrowserRequests = false,
    ): DeviceVerificationEndpoint {
        return new DeviceVerificationEndpoint(
            $this->deviceCodes,
            $this->options,
            $rateLimiter,
            $csrfValidator,
            $csrfSecret,
            $allowOriginlessBrowserRequests,
        );
    }

    public function revocationEndpoint(): RevocationEndpoint
    {
        return new RevocationEndpoint(
            $this->clients,
            $this->accessTokens,
            $this->refreshTokens,
            $this->options,
        );
    }

    public function introspectionEndpoint(): IntrospectionEndpoint
    {
        return new IntrospectionEndpoint(
            $this->clients,
            $this->accessTokens,
            $this->refreshTokens,
            $this->options,
        );
    }

    /**
     * @param ScopeSet|list<string> $requiredScopes
     */
    public function bearerMiddleware(ScopeSet|array $requiredScopes = []): BearerTokenMiddleware
    {
        return new BearerTokenMiddleware($this->accessTokens, $this->options, $requiredScopes);
    }

    /**
     * @param ScopeSet|list<string> $requiredScopes
     */
    public function dpopMiddleware(ScopeSet|array $requiredScopes = []): DpopTokenMiddleware
    {
        return new DpopTokenMiddleware(
            $this->accessTokens,
            $this->options,
            $requiredScopes,
            $this->dpopReplayStore,
        );
    }

    /**
     * @param list<string>|null $scopesSupported
     * @param list<string>|null $grantTypes
     * @param list<string>|null $responseModes
     * @param list<string>|null $authorizationSigningAlgValues
     * @param list<string>|null $codeChallengeMethods
     */
    public function metadata(
        string $issuer,
        string $authorizationEndpoint,
        string $tokenEndpoint,
        ?string $revocationEndpoint = null,
        ?string $introspectionEndpoint = null,
        ?string $jwksUri = null,
        ?array $scopesSupported = null,
        ?string $pushedAuthorizationEndpoint = null,
        ?string $deviceAuthorizationEndpoint = null,
        ?string $deviceVerificationEndpoint = null,
        ?array $grantTypes = null,
        ?array $responseModes = null,
        bool $requirePushedAuthorizationRequests = false,
        ?array $authorizationSigningAlgValues = null,
        ?array $codeChallengeMethods = null,
        ?bool $requestParameterSupported = null,
        ?bool $requestUriParameterSupported = null,
    ): ServerMetadata {
        $jarmConfigured = $this->options->authorizationResponseJwtManager !== null;
        $signingAlgorithms = $authorizationSigningAlgValues;

        if ($signingAlgorithms === null) {
            $signingAlgorithms = $jarmConfigured
                ? [$this->options->authorizationResponseSigningAlgorithm ?? 'RS256']
                : [];
        }

        $resolvedResponseModes = $responseModes;

        if ($resolvedResponseModes === null) {
            $resolvedResponseModes = $signingAlgorithms === []
                ? ['query', 'fragment', 'form_post']
                : ['query', 'fragment', 'form_post', 'query.jwt', 'fragment.jwt', 'form_post.jwt', 'jwt'];
        }

        return new ServerMetadata(
            issuer: $issuer,
            authorizationEndpoint: $authorizationEndpoint,
            tokenEndpoint: $tokenEndpoint,
            revocationEndpoint: $revocationEndpoint,
            introspectionEndpoint: $introspectionEndpoint,
            jwksUri: $jwksUri,
            scopesSupported: $scopesSupported,
            pushedAuthorizationEndpoint: $pushedAuthorizationEndpoint,
            deviceAuthorizationEndpoint: $deviceAuthorizationEndpoint,
            deviceVerificationEndpoint: $deviceVerificationEndpoint,
            grantTypes: $grantTypes ?? [
                'authorization_code',
                'refresh_token',
                'client_credentials',
                'urn:ietf:params:oauth:grant-type:device_code',
            ],
            codeChallengeMethods: $codeChallengeMethods ?? ($this->options->allowPlainPkce ? ['S256', 'plain'] : ['S256']),
            responseModes: $resolvedResponseModes,
            requestParameterSupported: $requestParameterSupported ?? false,
            requestUriParameterSupported: $requestUriParameterSupported ?? ($pushedAuthorizationEndpoint !== null),
            authorizationSigningAlgValues: $signingAlgorithms,
            requirePushedAuthorizationRequests: $requirePushedAuthorizationRequests || $this->options->requirePushedAuthorizationRequests,
        );
    }
}
