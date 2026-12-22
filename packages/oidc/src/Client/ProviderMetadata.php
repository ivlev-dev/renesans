<?php

declare(strict_types=1);

namespace Renesans\Oidc\Client;

use InvalidArgumentException;
use Renesans\Oidc\Exception\DiscoveryException;
use Renesans\Oidc\Support\Url;

readonly class ProviderMetadata
{
    public string $issuer;

    public string $authorizationEndpoint;

    public string $tokenEndpoint;

    public string $jwksUri;

    /**
     * @var list<string>
     */
    public array $responseTypesSupported;

    /**
     * @var list<string>
     */
    public array $subjectTypesSupported;

    /**
     * @var list<string>
     */
    public array $idTokenSigningAlgValuesSupported;

    public ?string $userinfoEndpoint;

    public ?string $revocationEndpoint;

    public ?string $endSessionEndpoint;

    public ?string $introspectionEndpoint;

    public ?string $pushedAuthorizationEndpoint;

    public ?string $deviceAuthorizationEndpoint;

    /**
     * @var list<string>
     */
    public array $grantTypesSupported;

    /**
     * @var list<string>
     */
    public array $responseModesSupported;

    public bool $requestParameterSupported;

    public bool $requestUriParameterSupported;

    public bool $requirePushedAuthorizationRequests;

    /**
     * @var list<string>
     */
    public array $authorizationSigningAlgValuesSupported;

    /**
     * @var list<string>
     */
    public array $dpopSigningAlgValuesSupported;

    /**
     * @var list<string>|null
     */
    public ?array $scopesSupported;

    /**
     * @var list<string>
     */
    public array $tokenEndpointAuthMethodsSupported;

    /**
     * @var list<string>
     */
    public array $codeChallengeMethodsSupported;

    /**
     * @var list<string>
     */
    public array $claimsSupported;

    /**
     * @var array<string, mixed>
     */
    public array $raw;

    /**
     * @var list<string>
     */
    public array $allowedEndpointHosts;

    public bool $allowInsecureHttp;

    /**
     * @param list<string> $responseTypesSupported
     * @param list<string> $subjectTypesSupported
     * @param list<string> $idTokenSigningAlgValuesSupported
     * @param list<string>|null $scopesSupported
     * @param list<string> $tokenEndpointAuthMethodsSupported
     * @param list<string> $codeChallengeMethodsSupported
     * @param list<string> $claimsSupported
     * @param array<string, mixed> $raw
     * @param list<string> $grantTypesSupported
     * @param list<string> $responseModesSupported
     * @param list<string> $authorizationSigningAlgValuesSupported
     * @param list<string> $dpopSigningAlgValuesSupported
     * @param array<array-key, mixed> $allowedEndpointHosts
     */
    public function __construct(
        string $issuer,
        string $authorizationEndpoint,
        string $tokenEndpoint,
        string $jwksUri,
        array $responseTypesSupported = ['code'],
        array $subjectTypesSupported = ['public'],
        array $idTokenSigningAlgValuesSupported = ['RS256'],
        ?string $userinfoEndpoint = null,
        ?string $revocationEndpoint = null,
        ?string $endSessionEndpoint = null,
        ?string $introspectionEndpoint = null,
        ?array $scopesSupported = null,
        array $tokenEndpointAuthMethodsSupported = ['client_secret_basic', 'client_secret_post', 'none'],
        array $codeChallengeMethodsSupported = ['S256', 'plain'],
        array $claimsSupported = [],
        array $raw = [],
        ?string $pushedAuthorizationEndpoint = null,
        ?string $deviceAuthorizationEndpoint = null,
        array $grantTypesSupported = ['authorization_code', 'refresh_token', 'client_credentials'],
        array $responseModesSupported = ['query', 'fragment', 'form_post', 'query.jwt', 'fragment.jwt', 'form_post.jwt', 'jwt'],
        bool $requestParameterSupported = false,
        bool $requestUriParameterSupported = false,
        bool $requirePushedAuthorizationRequests = false,
        array $authorizationSigningAlgValuesSupported = [],
        array $dpopSigningAlgValuesSupported = [],
        array $allowedEndpointHosts = [],
        bool $allowInsecureHttp = false,
    ) {
        try {
            $normalizedIssuer = Url::normalizeIssuer($issuer, $allowInsecureHttp);
            $allowedHosts = Url::normalizeEndpointHosts($allowedEndpointHosts);
        } catch (InvalidArgumentException $exception) {
            throw new DiscoveryException($exception->getMessage(), 0, $exception);
        }

        $issuerHost = Url::hostOf($normalizedIssuer);

        if ($issuerHost === null) {
            throw new DiscoveryException('Issuer must contain a host');
        }

        self::assertEndpointUrl(
            $authorizationEndpoint,
            'authorization_endpoint',
            $issuerHost,
            $allowedHosts,
            $allowInsecureHttp,
        );
        self::assertEndpointUrl(
            $tokenEndpoint,
            'token_endpoint',
            $issuerHost,
            $allowedHosts,
            $allowInsecureHttp,
        );
        self::assertEndpointUrl(
            $jwksUri,
            'jwks_uri',
            $issuerHost,
            $allowedHosts,
            $allowInsecureHttp,
        );

        foreach ([
            'userinfo_endpoint' => $userinfoEndpoint,
            'revocation_endpoint' => $revocationEndpoint,
            'end_session_endpoint' => $endSessionEndpoint,
            'introspection_endpoint' => $introspectionEndpoint,
            'pushed_authorization_request_endpoint' => $pushedAuthorizationEndpoint,
            'device_authorization_endpoint' => $deviceAuthorizationEndpoint,
        ] as $name => $value) {
            if ($value !== null) {
                self::assertEndpointUrl(
                    $value,
                    $name,
                    $issuerHost,
                    $allowedHosts,
                    $allowInsecureHttp,
                );
            }
        }

        self::assertStringList($responseTypesSupported, 'response_types_supported');

        if (!in_array('code', $responseTypesSupported, true)) {
            throw new DiscoveryException('Provider does not support response_type "code"');
        }

        self::assertStringList($subjectTypesSupported, 'subject_types_supported');
        self::assertStringList($idTokenSigningAlgValuesSupported, 'id_token_signing_alg_values_supported');
        self::assertStringList($tokenEndpointAuthMethodsSupported, 'token_endpoint_auth_methods_supported');
        self::assertStringList($codeChallengeMethodsSupported, 'code_challenge_methods_supported');
        self::assertStringList($grantTypesSupported, 'grant_types_supported');
        self::assertStringList($responseModesSupported, 'response_modes_supported');
        if ($authorizationSigningAlgValuesSupported !== []) {
            self::assertStringList($authorizationSigningAlgValuesSupported, 'authorization_signing_alg_values_supported');
        }

        if ($dpopSigningAlgValuesSupported !== []) {
            self::assertStringList($dpopSigningAlgValuesSupported, 'dpop_signing_alg_values_supported');
        }

        foreach ($claimsSupported as $claim) {
            if (trim($claim) === '') {
                throw new DiscoveryException('Metadata field "claims_supported" must contain only non-empty strings');
            }
        }

        if ($scopesSupported !== null) {
            self::assertStringList($scopesSupported, 'scopes_supported');
        }

        $this->issuer = $normalizedIssuer;
        $this->authorizationEndpoint = $authorizationEndpoint;
        $this->tokenEndpoint = $tokenEndpoint;
        $this->jwksUri = $jwksUri;
        $this->responseTypesSupported = $responseTypesSupported;
        $this->subjectTypesSupported = $subjectTypesSupported;
        $this->idTokenSigningAlgValuesSupported = $idTokenSigningAlgValuesSupported;
        $this->userinfoEndpoint = $userinfoEndpoint;
        $this->revocationEndpoint = $revocationEndpoint;
        $this->endSessionEndpoint = $endSessionEndpoint;
        $this->introspectionEndpoint = $introspectionEndpoint;
        $this->pushedAuthorizationEndpoint = $pushedAuthorizationEndpoint;
        $this->deviceAuthorizationEndpoint = $deviceAuthorizationEndpoint;
        $this->grantTypesSupported = $grantTypesSupported;
        $this->responseModesSupported = $responseModesSupported;
        $this->requestParameterSupported = $requestParameterSupported;
        $this->requestUriParameterSupported = $requestUriParameterSupported;
        $this->requirePushedAuthorizationRequests = $requirePushedAuthorizationRequests;
        $this->authorizationSigningAlgValuesSupported = $authorizationSigningAlgValuesSupported;
        $this->dpopSigningAlgValuesSupported = $dpopSigningAlgValuesSupported;
        $this->scopesSupported = $scopesSupported;
        $this->tokenEndpointAuthMethodsSupported = $tokenEndpointAuthMethodsSupported;
        $this->codeChallengeMethodsSupported = $codeChallengeMethodsSupported;
        $this->claimsSupported = $claimsSupported;
        $this->raw = $raw;
        $this->allowedEndpointHosts = $allowedHosts;
        $this->allowInsecureHttp = $allowInsecureHttp;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<array-key, mixed> $allowedEndpointHosts
     */
    public static function fromArray(
        array $data,
        string $expectedIssuer,
        array $allowedEndpointHosts = [],
        bool $allowInsecureHttp = false,
    ): self {
        $issuer = self::requiredString($data, 'issuer');
        $expected = self::normalizeExpectedIssuer($expectedIssuer, $allowInsecureHttp);
        $actual = self::normalizeActualIssuer($issuer, $allowInsecureHttp);

        if ($actual !== $expected) {
            throw new DiscoveryException('Discovery issuer does not match the expected issuer');
        }

        $authorizationEndpoint = self::requiredUrl($data, 'authorization_endpoint', $allowInsecureHttp);
        $tokenEndpoint = self::requiredUrl($data, 'token_endpoint', $allowInsecureHttp);
        $jwksUri = self::requiredUrl($data, 'jwks_uri', $allowInsecureHttp);
        $userinfoEndpoint = self::optionalUrl($data, 'userinfo_endpoint', $allowInsecureHttp);
        $revocationEndpoint = self::optionalUrl($data, 'revocation_endpoint', $allowInsecureHttp);
        $endSessionEndpoint = self::optionalUrl($data, 'end_session_endpoint', $allowInsecureHttp);
        $introspectionEndpoint = self::optionalUrl($data, 'introspection_endpoint', $allowInsecureHttp);
        $pushedAuthorizationEndpoint = self::optionalUrl($data, 'pushed_authorization_request_endpoint', $allowInsecureHttp);
        $deviceAuthorizationEndpoint = self::optionalUrl($data, 'device_authorization_endpoint', $allowInsecureHttp);

        $responseTypes = self::requiredStringList($data, 'response_types_supported');
        $subjectTypes = self::requiredStringList($data, 'subject_types_supported');
        $signingAlgorithms = self::requiredStringList($data, 'id_token_signing_alg_values_supported');
        $authMethods = self::optionalStringList($data, 'token_endpoint_auth_methods_supported')
            ?? ['client_secret_basic', 'client_secret_post', 'none'];
        $codeChallengeMethods = self::optionalStringList($data, 'code_challenge_methods_supported')
            ?? ['S256', 'plain'];
        $claimsSupported = self::optionalStringList($data, 'claims_supported') ?? [];
        $scopesSupported = self::optionalStringList($data, 'scopes_supported');
        $grantTypes = self::optionalStringList($data, 'grant_types_supported')
            ?? ['authorization_code', 'refresh_token', 'client_credentials'];
        $responseModes = self::optionalStringList($data, 'response_modes_supported')
            ?? ['query', 'fragment', 'form_post', 'query.jwt', 'fragment.jwt', 'form_post.jwt', 'jwt'];
        $requestParameterSupported = self::optionalBool($data, 'request_parameter_supported') ?? false;
        $requestUriParameterSupported = self::optionalBool($data, 'request_uri_parameter_supported') ?? false;
        $requirePar = self::optionalBool($data, 'require_pushed_authorization_requests') ?? false;
        $authorizationSigningAlgs = self::optionalStringList($data, 'authorization_signing_alg_values_supported') ?? [];
        $dpopSigningAlgs = self::optionalStringList($data, 'dpop_signing_alg_values_supported') ?? [];

        return new self(
            issuer: $issuer,
            authorizationEndpoint: $authorizationEndpoint,
            tokenEndpoint: $tokenEndpoint,
            jwksUri: $jwksUri,
            responseTypesSupported: $responseTypes,
            subjectTypesSupported: $subjectTypes,
            idTokenSigningAlgValuesSupported: $signingAlgorithms,
            userinfoEndpoint: $userinfoEndpoint,
            revocationEndpoint: $revocationEndpoint,
            endSessionEndpoint: $endSessionEndpoint,
            introspectionEndpoint: $introspectionEndpoint,
            scopesSupported: $scopesSupported,
            tokenEndpointAuthMethodsSupported: $authMethods,
            codeChallengeMethodsSupported: $codeChallengeMethods,
            claimsSupported: $claimsSupported,
            raw: $data,
            pushedAuthorizationEndpoint: $pushedAuthorizationEndpoint,
            deviceAuthorizationEndpoint: $deviceAuthorizationEndpoint,
            grantTypesSupported: $grantTypes,
            responseModesSupported: $responseModes,
            requestParameterSupported: $requestParameterSupported,
            requestUriParameterSupported: $requestUriParameterSupported,
            requirePushedAuthorizationRequests: $requirePar,
            authorizationSigningAlgValuesSupported: $authorizationSigningAlgs,
            dpopSigningAlgValuesSupported: $dpopSigningAlgs,
            allowedEndpointHosts: $allowedEndpointHosts,
            allowInsecureHttp: $allowInsecureHttp,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $metadata = $this->raw;

        $metadata['issuer'] = $this->issuer;
        $metadata['authorization_endpoint'] = $this->authorizationEndpoint;
        $metadata['token_endpoint'] = $this->tokenEndpoint;
        $metadata['jwks_uri'] = $this->jwksUri;
        $metadata['response_types_supported'] = $this->responseTypesSupported;
        $metadata['subject_types_supported'] = $this->subjectTypesSupported;
        $metadata['id_token_signing_alg_values_supported'] = $this->idTokenSigningAlgValuesSupported;
        $metadata['token_endpoint_auth_methods_supported'] = $this->tokenEndpointAuthMethodsSupported;
        $metadata['code_challenge_methods_supported'] = $this->codeChallengeMethodsSupported;
        $metadata['claims_supported'] = $this->claimsSupported;

        if ($this->userinfoEndpoint !== null) {
            $metadata['userinfo_endpoint'] = $this->userinfoEndpoint;
        }

        if ($this->revocationEndpoint !== null) {
            $metadata['revocation_endpoint'] = $this->revocationEndpoint;
        }

        if ($this->endSessionEndpoint !== null) {
            $metadata['end_session_endpoint'] = $this->endSessionEndpoint;
        }

        if ($this->introspectionEndpoint !== null) {
            $metadata['introspection_endpoint'] = $this->introspectionEndpoint;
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

        if ($this->grantTypesSupported !== ['authorization_code', 'refresh_token', 'client_credentials']) {
            $metadata['grant_types_supported'] = $this->grantTypesSupported;
        }

        if ($this->responseModesSupported !== ['query', 'fragment', 'form_post', 'query.jwt', 'fragment.jwt', 'form_post.jwt', 'jwt']) {
            $metadata['response_modes_supported'] = $this->responseModesSupported;
        }

        if ($this->requestParameterSupported) {
            $metadata['request_parameter_supported'] = true;
        }

        if ($this->requestUriParameterSupported) {
            $metadata['request_uri_parameter_supported'] = true;
        }

        if ($this->requirePushedAuthorizationRequests) {
            $metadata['require_pushed_authorization_requests'] = true;
        }

        if ($this->authorizationSigningAlgValuesSupported !== []) {
            $metadata['authorization_signing_alg_values_supported'] = $this->authorizationSigningAlgValuesSupported;
        }

        if ($this->dpopSigningAlgValuesSupported !== []) {
            $metadata['dpop_signing_alg_values_supported'] = $this->dpopSigningAlgValuesSupported;
        }

        return $metadata;
    }

    public function supportsCodeFlow(): bool
    {
        return in_array('code', $this->responseTypesSupported, true);
    }

    public function supportsSigningAlgorithm(string $algorithm): bool
    {
        return in_array($algorithm, $this->idTokenSigningAlgValuesSupported, true);
    }

    public function supportsResponseMode(string $responseMode): bool
    {
        return in_array($responseMode, $this->responseModesSupported, true);
    }

    public function supportsGrantType(string $grantType): bool
    {
        return in_array($grantType, $this->grantTypesSupported, true);
    }

    private static function normalizeExpectedIssuer(string $issuer, bool $allowInsecureHttp): string
    {
        try {
            return Url::normalizeIssuer($issuer, $allowInsecureHttp);
        } catch (InvalidArgumentException $exception) {
            throw new DiscoveryException($exception->getMessage(), 0, $exception);
        }
    }

    private static function normalizeActualIssuer(string $issuer, bool $allowInsecureHttp): string
    {
        try {
            return Url::normalizeIssuer($issuer, $allowInsecureHttp);
        } catch (InvalidArgumentException $exception) {
            throw new DiscoveryException($exception->getMessage(), 0, $exception);
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function requiredString(array $data, string $name): string
    {
        if (!array_key_exists($name, $data) || !is_string($data[$name]) || trim($data[$name]) === '') {
            throw new DiscoveryException(sprintf('Discovery document is missing required field "%s"', $name));
        }

        return $data[$name];
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function requiredUrl(array $data, string $name, bool $allowInsecureHttp): string
    {
        $value = self::requiredString($data, $name);
        self::assertHttpUrl($value, $name, $allowInsecureHttp);

        return $value;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function optionalUrl(array $data, string $name, bool $allowInsecureHttp): ?string
    {
        if (!array_key_exists($name, $data) || $data[$name] === null) {
            return null;
        }

        if (!is_string($data[$name]) || $data[$name] === '') {
            throw new DiscoveryException(sprintf('Discovery field "%s" must be a non-empty URL string', $name));
        }

        self::assertHttpUrl($data[$name], $name, $allowInsecureHttp);

        return $data[$name];
    }

    /**
     * @param array<string, mixed> $data
     * @return list<string>
     */
    private static function requiredStringList(array $data, string $name): array
    {
        if (!array_key_exists($name, $data) || !is_array($data[$name])) {
            throw new DiscoveryException(sprintf('Discovery document is missing required field "%s"', $name));
        }

        $result = self::normalizeStringList($data[$name], $name);

        if ($result === []) {
            throw new DiscoveryException(sprintf('Discovery field "%s" must not be empty', $name));
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function optionalBool(array $data, string $name): ?bool
    {
        if (!array_key_exists($name, $data) || $data[$name] === null) {
            return null;
        }

        if (!is_bool($data[$name])) {
            throw new DiscoveryException(sprintf('Discovery field "%s" must be a boolean', $name));
        }

        return $data[$name];
    }

    /**
     * @param array<string, mixed> $data
     * @return list<string>|null
     */
    private static function optionalStringList(array $data, string $name): ?array
    {
        if (!array_key_exists($name, $data) || $data[$name] === null) {
            return null;
        }

        if (!is_array($data[$name])) {
            throw new DiscoveryException(sprintf('Discovery field "%s" must be an array of strings', $name));
        }

        return self::normalizeStringList($data[$name], $name);
    }

    /**
     * @param array<array-key, mixed> $values
     * @return list<string>
     */
    private static function normalizeStringList(array $values, string $name): array
    {
        $result = [];

        foreach ($values as $value) {
            if (!is_string($value) || trim($value) === '') {
                throw new DiscoveryException(sprintf('Discovery field "%s" must contain only non-empty strings', $name));
            }

            $result[] = $value;
        }

        return $result;
    }

    /**
     * @param list<string> $values
     */
    private static function assertStringList(array $values, string $name): void
    {
        if ($values === []) {
            throw new DiscoveryException(sprintf('Metadata field "%s" must not be empty', $name));
        }

        foreach ($values as $value) {
            if (trim($value) === '') {
                throw new DiscoveryException(sprintf('Metadata field "%s" must contain only non-empty strings', $name));
            }
        }
    }

    private static function assertHttpUrl(string $value, string $name, bool $allowInsecureHttp): void
    {
        if (!Url::isHttpUrl($value, $allowInsecureHttp)) {
            throw new DiscoveryException(sprintf(
                'Discovery field "%s" must be an absolute HTTPS URL without userinfo/fragment%s',
                $name,
                $allowInsecureHttp ? ' (HTTP is allowed only for loopback hosts)' : '',
            ));
        }
    }

    /**
     * @param list<string> $allowedHosts
     */
    private static function assertEndpointUrl(
        string $value,
        string $name,
        string $issuerHost,
        array $allowedHosts,
        bool $allowInsecureHttp,
    ): void {
        self::assertHttpUrl($value, $name, $allowInsecureHttp);

        $host = Url::hostOf($value);

        if ($host === null) {
            throw new DiscoveryException(sprintf('Discovery field "%s" must contain a valid host', $name));
        }

        if (!Url::hostMatches($host, $issuerHost) && !Url::isHostInPatterns($host, $allowedHosts)) {
            throw new DiscoveryException(sprintf(
                'Discovery field "%s" host "%s" is not the issuer host and is not in allowedEndpointHosts',
                $name,
                $host,
            ));
        }
    }
}
