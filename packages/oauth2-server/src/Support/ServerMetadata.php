<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Support;

use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;

final readonly class ServerMetadata
{
    /**
     * @param list<string> $responseTypes
     * @param list<string> $grantTypes
     * @param list<string> $tokenEndpointAuthMethods
     * @param list<string> $codeChallengeMethods
     * @param list<string>|null $scopesSupported
     * @param list<string> $responseModes
     * @param list<string> $authorizationSigningAlgValues
     * @param list<string> $dpopSigningAlgValues
     */
    public function __construct(
        public string $issuer,
        public string $authorizationEndpoint,
        public string $tokenEndpoint,
        public ?string $revocationEndpoint = null,
        public ?string $introspectionEndpoint = null,
        public ?string $jwksUri = null,
        public array $responseTypes = ['code'],
        public array $grantTypes = [
            'authorization_code',
            'refresh_token',
            'client_credentials',
            'urn:ietf:params:oauth:grant-type:device_code',
        ],
        public array $tokenEndpointAuthMethods = ['client_secret_basic', 'client_secret_post', 'none'],
        public array $codeChallengeMethods = ['S256'],
        public ?array $scopesSupported = null,
        public ?string $pushedAuthorizationEndpoint = null,
        public ?string $deviceAuthorizationEndpoint = null,
        public ?string $deviceVerificationEndpoint = null,
        public array $responseModes = ['query', 'fragment', 'form_post', 'query.jwt', 'fragment.jwt', 'form_post.jwt', 'jwt'],
        public bool $requestParameterSupported = false,
        public bool $requestUriParameterSupported = false,
        public array $authorizationSigningAlgValues = [],
        public array $dpopSigningAlgValues = ['ES256', 'ES384', 'ES512', 'RS256', 'RS384', 'RS512', 'EdDSA'],
        public bool $requirePushedAuthorizationRequests = false,
    ) {
        if ($issuer === '') {
            throw new InvalidArgumentException('Metadata issuer must not be empty');
        }

        if ($authorizationEndpoint === '' || $tokenEndpoint === '') {
            throw new InvalidArgumentException('Metadata endpoint URLs must not be empty');
        }

        foreach ([
            'pushedAuthorizationEndpoint' => $this->pushedAuthorizationEndpoint,
            'deviceAuthorizationEndpoint' => $this->deviceAuthorizationEndpoint,
            'deviceVerificationEndpoint' => $this->deviceVerificationEndpoint,
        ] as $name => $value) {
            if ($value !== null && $value === '') {
                throw new InvalidArgumentException(sprintf('Metadata field "%s" must not be empty', $name));
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $metadata = [
            'issuer' => $this->issuer,
            'authorization_endpoint' => $this->authorizationEndpoint,
            'token_endpoint' => $this->tokenEndpoint,
            'response_types_supported' => $this->responseTypes,
            'grant_types_supported' => $this->grantTypes,
            'token_endpoint_auth_methods_supported' => $this->tokenEndpointAuthMethods,
            'code_challenge_methods_supported' => $this->codeChallengeMethods,
            'response_modes_supported' => $this->effectiveResponseModes(),
            'request_parameter_supported' => $this->requestParameterSupported,
            'request_uri_parameter_supported' => $this->requestUriParameterSupported,
            'require_pushed_authorization_requests' => $this->requirePushedAuthorizationRequests,
            'dpop_signing_alg_values_supported' => $this->dpopSigningAlgValues,
        ];

        if ($this->revocationEndpoint !== null) {
            $metadata['revocation_endpoint'] = $this->revocationEndpoint;
        }

        if ($this->introspectionEndpoint !== null) {
            $metadata['introspection_endpoint'] = $this->introspectionEndpoint;
        }

        if ($this->jwksUri !== null) {
            $metadata['jwks_uri'] = $this->jwksUri;
        }

        if ($this->scopesSupported !== null) {
            $metadata['scopes_supported'] = $this->scopesSupported;
        }

        if ($this->pushedAuthorizationEndpoint !== null) {
            $metadata['pushed_authorization_request_endpoint'] = $this->pushedAuthorizationEndpoint;
        }

        if ($this->deviceAuthorizationEndpoint !== null) {
            $metadata['device_authorization_endpoint'] = $this->deviceAuthorizationEndpoint;
        }

        if ($this->deviceVerificationEndpoint !== null) {
            $metadata['device_verification_endpoint'] = $this->deviceVerificationEndpoint;
        }

        if ($this->authorizationSigningAlgValues !== []) {
            $metadata['authorization_signing_alg_values_supported'] = $this->authorizationSigningAlgValues;
        }

        return $metadata;
    }

    /**
     * @return list<string>
     */
    private function effectiveResponseModes(): array
    {
        if ($this->authorizationSigningAlgValues !== []) {
            return $this->responseModes;
        }

        return array_values(array_filter(
            $this->responseModes,
            static fn (string $mode): bool => $mode !== 'jwt' && !str_ends_with($mode, '.jwt'),
        ));
    }

    public function toJson(): string
    {
        return json_encode(
            $this->toArray(),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
    }

    public function toResponse(): ResponseInterface
    {
        return ResponseFactory::json($this->toArray(), 200, [
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }
}
