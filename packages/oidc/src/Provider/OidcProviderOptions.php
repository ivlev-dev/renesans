<?php

declare(strict_types=1);

namespace Renesans\Oidc\Provider;

use Closure;
use Renesans\Jwt\Algorithm;
use Renesans\Jwt\JwtManager;
use Renesans\Jwt\JwtOptions;
use Renesans\Jwt\Key\KeyInterface;
use Renesans\Jwt\Key\KeySet;
use Renesans\Oidc\Exception\InvalidConfigurationException;
use Renesans\Oidc\Support\Url;

readonly class OidcProviderOptions
{
    public const DEFAULT_CLAIMS = [
        'sub',
        'iss',
        'aud',
        'exp',
        'iat',
        'auth_time',
        'nonce',
        'at_hash',
        'c_hash',
        'name',
        'email',
    ];

    public string $issuer;

    public JwtManager $idTokenManager;

    public UserInfoProviderInterface $userInfoProvider;

    public KeyInterface|KeySet $jwksKeys;

    public string $signingAlgorithm;

    public int $idTokenTtl;

    /**
     * @var list<string>
     */
    public array $allowedScopes;

    /**
     * @var list<string>
     */
    public array $claimsSupported;

    public string $subjectType;

    public string $authorizationEndpoint;

    public string $tokenEndpoint;

    public string $userInfoEndpoint;

    public string $jwksUri;

    public string $revocationEndpoint;

    public string $introspectionEndpoint;

    public string $endSessionEndpoint;

    public string $pushedAuthorizationEndpoint;

    public string $deviceAuthorizationEndpoint;

    public string $deviceVerificationEndpoint;

    public bool $requirePushedAuthorizationRequests;

    public bool $allowPlainPkce;

    public ?JwtManager $authorizationResponseJwtManager;

    public bool $requestParameterSupported;

    public bool $requestUriParameterSupported;

    public string $discoveryCacheControl;

    /**
     * @var (Closure(): int)|null
     */
    private ?Closure $clock;

    /**
     * @param list<string> $allowedScopes
     * @param list<string> $claimsSupported
     * @param (Closure(): int)|null $clock
     */
    public function __construct(
        string $issuer,
        JwtManager $idTokenManager,
        UserInfoProviderInterface $userInfoProvider,
        KeyInterface|KeySet $jwksKeys,
        string $signingAlgorithm = 'RS256',
        int $idTokenTtl = 3600,
        array $allowedScopes = ['openid', 'profile', 'email'],
        array $claimsSupported = self::DEFAULT_CLAIMS,
        string $subjectType = 'public',
        ?string $authorizationEndpoint = null,
        ?string $tokenEndpoint = null,
        ?string $userInfoEndpoint = null,
        ?string $jwksUri = null,
        ?string $revocationEndpoint = null,
        ?string $introspectionEndpoint = null,
        ?string $endSessionEndpoint = null,
        string $discoveryCacheControl = 'public, max-age=3600',
        ?Closure $clock = null,
        ?string $pushedAuthorizationEndpoint = null,
        ?string $deviceAuthorizationEndpoint = null,
        ?string $deviceVerificationEndpoint = null,
        bool $requirePushedAuthorizationRequests = false,
        bool $allowInsecureHttp = false,
        bool $allowPlainPkce = false,
        ?JwtManager $authorizationResponseJwtManager = null,
        bool $requestParameterSupported = false,
        bool $requestUriParameterSupported = false,
    ) {
        try {
            $normalizedIssuer = Url::normalizeIssuer($issuer, $allowInsecureHttp);
        } catch (\InvalidArgumentException $exception) {
            throw new InvalidConfigurationException($exception->getMessage(), 0, $exception);
        }

        $algorithm = Algorithm::tryFrom($signingAlgorithm);

        if ($algorithm === null) {
            throw new InvalidConfigurationException('Unsupported signing algorithm: ' . $signingAlgorithm);
        }

        if (!$algorithm->isAsymmetric()) {
            throw new InvalidConfigurationException('Signing algorithm must be an asymmetric algorithm');
        }

        if ($idTokenTtl < 1) {
            throw new InvalidConfigurationException('ID token TTL must be positive');
        }

        $this->validateScopes($allowedScopes);

        if (!in_array('openid', $allowedScopes, true)) {
            throw new InvalidConfigurationException('Allowed scopes must include "openid"');
        }

        if ($claimsSupported === []) {
            throw new InvalidConfigurationException('Claims supported must not be empty');
        }

        foreach ($claimsSupported as $claim) {
            if (trim($claim) === '') {
                throw new InvalidConfigurationException('Claims supported must contain only non-empty strings');
            }
        }

        if (trim($subjectType) === '') {
            throw new InvalidConfigurationException('Subject type must not be empty');
        }

        if (trim($discoveryCacheControl) === '') {
            throw new InvalidConfigurationException('Discovery Cache-Control must not be empty');
        }

        $this->issuer = $normalizedIssuer;
        $this->idTokenManager = $idTokenManager;
        $this->userInfoProvider = $userInfoProvider;
        $this->jwksKeys = $jwksKeys;
        $this->signingAlgorithm = $signingAlgorithm;
        $this->idTokenTtl = $idTokenTtl;
        $this->allowedScopes = $allowedScopes;
        $this->claimsSupported = $claimsSupported;
        $this->subjectType = $subjectType;
        $this->authorizationEndpoint = self::resolveEndpoint($authorizationEndpoint, $normalizedIssuer . '/authorize', 'authorizationEndpoint', $allowInsecureHttp);
        $this->tokenEndpoint = self::resolveEndpoint($tokenEndpoint, $normalizedIssuer . '/token', 'tokenEndpoint', $allowInsecureHttp);
        $this->userInfoEndpoint = self::resolveEndpoint($userInfoEndpoint, $normalizedIssuer . '/userinfo', 'userInfoEndpoint', $allowInsecureHttp);
        $this->jwksUri = self::resolveEndpoint($jwksUri, $normalizedIssuer . '/.well-known/jwks.json', 'jwksUri', $allowInsecureHttp);
        $this->revocationEndpoint = self::resolveEndpoint($revocationEndpoint, $normalizedIssuer . '/revoke', 'revocationEndpoint', $allowInsecureHttp);
        $this->introspectionEndpoint = self::resolveEndpoint($introspectionEndpoint, $normalizedIssuer . '/introspect', 'introspectionEndpoint', $allowInsecureHttp);
        $this->endSessionEndpoint = self::resolveEndpoint($endSessionEndpoint, $normalizedIssuer . '/logout', 'endSessionEndpoint', $allowInsecureHttp);
        $this->pushedAuthorizationEndpoint = self::resolveEndpoint($pushedAuthorizationEndpoint, $normalizedIssuer . '/par', 'pushedAuthorizationEndpoint', $allowInsecureHttp);
        $this->deviceAuthorizationEndpoint = self::resolveEndpoint($deviceAuthorizationEndpoint, $normalizedIssuer . '/device', 'deviceAuthorizationEndpoint', $allowInsecureHttp);
        $this->deviceVerificationEndpoint = self::resolveEndpoint($deviceVerificationEndpoint, $normalizedIssuer . '/device/verify', 'deviceVerificationEndpoint', $allowInsecureHttp);
        $this->requirePushedAuthorizationRequests = $requirePushedAuthorizationRequests;
        $this->allowPlainPkce = $allowPlainPkce;
        $this->authorizationResponseJwtManager = $authorizationResponseJwtManager;
        $this->requestParameterSupported = $requestParameterSupported;
        $this->requestUriParameterSupported = $requestUriParameterSupported;
        $this->discoveryCacheControl = $discoveryCacheControl;
        $this->clock = $clock;
    }

    /**
     * @param list<string> $allowedScopes
     * @param list<string> $claimsSupported
     * @param (Closure(): int)|null $clock
     */
    public static function fromKey(
        string $issuer,
        KeyInterface $key,
        UserInfoProviderInterface $userInfoProvider,
        string $signingAlgorithm = 'RS256',
        ?Closure $clock = null,
        int $idTokenTtl = 3600,
        array $allowedScopes = ['openid', 'profile', 'email'],
        array $claimsSupported = self::DEFAULT_CLAIMS,
        bool $allowInsecureHttp = false,
    ): self {
        $algorithm = Algorithm::tryFrom($signingAlgorithm);

        if ($algorithm === null || !$algorithm->isAsymmetric()) {
            throw new InvalidConfigurationException('Signing algorithm must be a supported asymmetric algorithm');
        }

        $keySet = new KeySet([$key]);
        $manager = new JwtManager($keySet, new JwtOptions(algorithm: $algorithm, clock: $clock));

        return new self(
            issuer: $issuer,
            idTokenManager: $manager,
            userInfoProvider: $userInfoProvider,
            jwksKeys: $keySet,
            signingAlgorithm: $signingAlgorithm,
            idTokenTtl: $idTokenTtl,
            allowedScopes: $allowedScopes,
            claimsSupported: $claimsSupported,
            clock: $clock,
            allowInsecureHttp: $allowInsecureHttp,
        );
    }

    public function jwksKeySet(): KeySet
    {
        return $this->jwksKeys instanceof KeySet ? $this->jwksKeys : new KeySet([$this->jwksKeys]);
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

    private static function resolveEndpoint(
        ?string $configured,
        string $default,
        string $name,
        bool $allowInsecureHttp,
    ): string {
        if ($configured === null || $configured === '') {
            if (!Url::isHttpUrl($default, $allowInsecureHttp)) {
                throw new InvalidConfigurationException(sprintf('Unable to derive %s from issuer', $name));
            }

            return $default;
        }

        if (!Url::isHttpUrl($configured, $allowInsecureHttp)) {
            throw new InvalidConfigurationException(sprintf(
                '%s must be an absolute HTTPS URL without userinfo/fragment%s',
                $name,
                $allowInsecureHttp ? ' (HTTP is allowed only for loopback hosts)' : '',
            ));
        }

        return $configured;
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
