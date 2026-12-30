<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server;

use Renesans\OAuth2\Server\Token\IdTokenProviderInterface;

final readonly class ServerOptions extends OAuth2Options
{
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

    public function withDeviceVerificationUri(?string $deviceVerificationUri): self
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
            idTokenProvider: $this->idTokenProvider,
            deviceCodeTtl: $this->deviceCodeTtl,
            devicePollingInterval: $this->devicePollingInterval,
            deviceVerificationUri: $deviceVerificationUri,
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
