<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server;

use Closure;
use InvalidArgumentException;
use Renesans\Jwt\JwtManager;
use Renesans\OAuth2\Server\Model\Scope;
use Renesans\OAuth2\Server\Token\IdTokenProviderInterface;

readonly class OAuth2Options
{
    protected ?Closure $clock;

    /**
     * @param list<string>|null $allowedScopes
     * @param list<string> $requiredScopes
     * @param list<string>|null $introspectionClients
     * @param list<string> $defaultScopes
     */
    public function __construct(
        public ?string $issuer = null,
        public int $accessTokenTtl = 3600,
        public int $refreshTokenTtl = 2592000,
        public int $authorizationCodeTtl = 600,
        public bool $enableRefreshRotation = true,
        public ?array $allowedScopes = null,
        ?Closure $clock = null,
        public bool $allowPlainPkce = false,
        public ?JwtManager $jwtManager = null,
        public ?string $jwtAlgorithm = null,
        public ?array $introspectionClients = null,
        public array $requiredScopes = [],
        public ?IdTokenProviderInterface $idTokenProvider = null,
        public int $deviceCodeTtl = 600,
        public int $devicePollingInterval = 5,
        public ?string $deviceVerificationUri = null,
        public int $pushedAuthorizationRequestTtl = 90,
        public bool $requirePushedAuthorizationRequests = false,
        public int $dpopProofLifetime = 300,
        public ?JwtManager $authorizationResponseJwtManager = null,
        public ?string $authorizationResponseSigningAlgorithm = null,
        public int $authorizationResponseTtl = 600,
        public int $requestObjectLifetime = 300,
        public int $requestObjectLeeway = 0,
        public ?string $clientSecretPepper = null,
        public bool $introspectionAllowCrossClient = false,
        public array $defaultScopes = [],
        public ?string $deviceVerificationCsrfSecret = null,
    ) {
        if ($this->accessTokenTtl < 1) {
            throw new InvalidArgumentException('accessTokenTtl must be positive');
        }

        if ($this->refreshTokenTtl < 1) {
            throw new InvalidArgumentException('refreshTokenTtl must be positive');
        }

        if ($this->authorizationCodeTtl < 1) {
            throw new InvalidArgumentException('authorizationCodeTtl must be positive');
        }

        if ($this->issuer !== null && $this->issuer === '') {
            throw new InvalidArgumentException('issuer must not be an empty string');
        }

        if ($this->allowedScopes !== null) {
            foreach ($this->allowedScopes as $scope) {
                new Scope($scope);
            }
        }

        foreach ($this->requiredScopes as $scope) {
            new Scope($scope);
        }

        if ($this->deviceCodeTtl < 1) {
            throw new InvalidArgumentException('deviceCodeTtl must be positive');
        }

        if ($this->devicePollingInterval < 0) {
            throw new InvalidArgumentException('devicePollingInterval must not be negative');
        }

        if ($this->deviceVerificationUri !== null && $this->deviceVerificationUri === '') {
            throw new InvalidArgumentException('deviceVerificationUri must not be an empty string');
        }

        if ($this->pushedAuthorizationRequestTtl < 1) {
            throw new InvalidArgumentException('pushedAuthorizationRequestTtl must be positive');
        }

        if ($this->dpopProofLifetime < 1) {
            throw new InvalidArgumentException('dpopProofLifetime must be positive');
        }

        if ($this->authorizationResponseTtl < 1) {
            throw new InvalidArgumentException('authorizationResponseTtl must be positive');
        }

        if ($this->requestObjectLifetime < 1) {
            throw new InvalidArgumentException('requestObjectLifetime must be positive');
        }

        if ($this->requestObjectLeeway < 0) {
            throw new InvalidArgumentException('requestObjectLeeway must not be negative');
        }

        if ($this->clientSecretPepper !== null && $this->clientSecretPepper === '') {
            throw new InvalidArgumentException('clientSecretPepper must not be an empty string');
        }

        if ($this->deviceVerificationCsrfSecret !== null && $this->deviceVerificationCsrfSecret === '') {
            throw new InvalidArgumentException('deviceVerificationCsrfSecret must not be an empty string');
        }

        foreach ($this->defaultScopes as $scope) {
            new Scope($scope);
        }

        $this->clock = $clock;
    }

    public function now(): int
    {
        if ($this->clock === null) {
            return time();
        }

        return ($this->clock)();
    }

    public function usesJwtAccessTokens(): bool
    {
        return $this->jwtManager !== null;
    }

    public function withIdTokenProvider(?IdTokenProviderInterface $provider): self
    {
        return new self(
            issuer: $this->issuer,
            accessTokenTtl: $this->accessTokenTtl,
            refreshTokenTtl: $this->refreshTokenTtl,
            authorizationCodeTtl: $this->authorizationCodeTtl,
            enableRefreshRotation: $this->enableRefreshRotation,
            allowedScopes: $this->allowedScopes,
            clock: $this->clock,
            allowPlainPkce: $this->allowPlainPkce,
            jwtManager: $this->jwtManager,
            jwtAlgorithm: $this->jwtAlgorithm,
            introspectionClients: $this->introspectionClients,
            requiredScopes: $this->requiredScopes,
            idTokenProvider: $provider,
            deviceCodeTtl: $this->deviceCodeTtl,
            devicePollingInterval: $this->devicePollingInterval,
            deviceVerificationUri: $this->deviceVerificationUri,
            pushedAuthorizationRequestTtl: $this->pushedAuthorizationRequestTtl,
            requirePushedAuthorizationRequests: $this->requirePushedAuthorizationRequests,
            dpopProofLifetime: $this->dpopProofLifetime,
            authorizationResponseJwtManager: $this->authorizationResponseJwtManager,
            authorizationResponseSigningAlgorithm: $this->authorizationResponseSigningAlgorithm,
            authorizationResponseTtl: $this->authorizationResponseTtl,
            requestObjectLifetime: $this->requestObjectLifetime,
            requestObjectLeeway: $this->requestObjectLeeway,
            clientSecretPepper: $this->clientSecretPepper,
            introspectionAllowCrossClient: $this->introspectionAllowCrossClient,
            defaultScopes: $this->defaultScopes,
            deviceVerificationCsrfSecret: $this->deviceVerificationCsrfSecret,
        );
    }
}
