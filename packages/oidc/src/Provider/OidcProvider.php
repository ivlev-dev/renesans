<?php

declare(strict_types=1);

namespace Renesans\Oidc\Provider;

use Renesans\OAuth2\Server\ServerOptions;
use Renesans\OAuth2\Server\Store\AccessTokenStoreInterface;

class OidcProvider
{
    private readonly ServerOptions $oauth2Options;

    public function __construct(
        private readonly OidcProviderOptions $options,
        ?ServerOptions $oauth2Options = null,
    ) {
        if ($oauth2Options === null) {
            $this->oauth2Options = new ServerOptions(
                issuer: $options->issuer,
                allowedScopes: $options->allowedScopes,
                clock: $options->clock(),
                allowPlainPkce: $options->allowPlainPkce,
                deviceVerificationUri: $options->deviceVerificationEndpoint,
                requirePushedAuthorizationRequests: $options->requirePushedAuthorizationRequests,
                authorizationResponseJwtManager: $options->authorizationResponseJwtManager,
                authorizationResponseSigningAlgorithm: $options->authorizationResponseJwtManager !== null ? $options->signingAlgorithm : null,
            );
        } elseif ($oauth2Options->deviceVerificationUri === null) {
            $this->oauth2Options = $oauth2Options->withDeviceVerificationUri($options->deviceVerificationEndpoint);
        } else {
            $this->oauth2Options = $oauth2Options;
        }
    }

    public function options(): OidcProviderOptions
    {
        return $this->options;
    }

    public function oauth2Options(): ServerOptions
    {
        return $this->oauth2Options;
    }

    public function idTokenIssuer(): IdTokenIssuer
    {
        return new IdTokenIssuer($this->options);
    }

    public function idTokenProvider(): OidcIdTokenProvider
    {
        return new OidcIdTokenProvider($this->idTokenIssuer());
    }

    public function discoveryHandler(): DiscoveryHandler
    {
        return new DiscoveryHandler($this->options, $this->oauth2Options);
    }

    public function jwksHandler(): JwksHandler
    {
        return new JwksHandler($this->options);
    }

    public function userInfoHandler(
        AccessTokenStoreInterface $accessTokens,
        ?ServerOptions $oauth2Options = null,
    ): UserInfoHandler {
        return new UserInfoHandler(
            $accessTokens,
            $oauth2Options ?? $this->oauth2Options,
            $this->options->userInfoProvider,
        );
    }

    public function oauth2OptionsWithIdToken(ServerOptions $options): ServerOptions
    {
        return $options->withIdTokenProvider($this->idTokenProvider());
    }

    public function serverOptions(): ServerOptions
    {
        return $this->oauth2Options->withIdTokenProvider($this->idTokenProvider());
    }

    /**
     * @return array<string, mixed>
     */
    public function metadata(): array
    {
        return $this->discoveryHandler()->metadata();
    }
}
