<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Client;

use Renesans\Http\Message\Uri;
use Renesans\OAuth2\Client\Exception\InvalidConfigurationException;

final readonly class AuthorizationRequest
{
    private const REQUIRED_PARAMS = [
        'response_type' => true,
        'client_id' => true,
        'redirect_uri' => true,
        'scope' => true,
        'state' => true,
        'code_challenge' => true,
        'code_challenge_method' => true,
        'nonce' => true,
        'dpop_jkt' => true,
    ];

    public string $url;

    public string $state;

    public ?string $codeVerifier;

    public ?string $codeChallenge;

    public ?string $codeChallengeMethod;

    /**
     * @var list<string>
     */
    public array $scopes;

    public ?string $redirectUri;

    public ?string $nonce;

    public ?string $dpopJkt;

    /**
     * @var array<string, string>
     */
    public array $parameters;

    /**
     * @param list<string> $scopes
     * @param array<string, string> $parameters
     */
    public function __construct(
        string $url,
        string $state,
        ?string $codeVerifier = null,
        ?string $codeChallenge = null,
        array $scopes = [],
        ?string $redirectUri = null,
        ?string $nonce = null,
        ?string $codeChallengeMethod = null,
        ?string $dpopJkt = null,
        array $parameters = [],
    ) {
        $this->url = $url;
        $this->state = $state;
        $this->codeVerifier = $codeVerifier;
        $this->codeChallenge = $codeChallenge;
        $this->codeChallengeMethod = $codeChallengeMethod ?? ($codeVerifier !== null ? 'S256' : null);
        $this->scopes = $scopes;
        $this->redirectUri = $redirectUri;
        $this->nonce = $nonce;
        $this->dpopJkt = $dpopJkt;
        $this->parameters = $parameters;
    }

    public function getUrl(): string
    {
        return $this->url;
    }

    public function getState(): string
    {
        return $this->state;
    }

    /**
     * @param list<string>|null $scopes
     * @param (callable(): string)|string|null $state
     * @param array<string, mixed> $extraParams
     */
    public static function buildAuthorizationUrl(
        OAuth2ClientOptions $options,
        ?array $scopes = null,
        callable|string|null $state = null,
        ?string $nonce = null,
        bool $usePkce = true,
        array $extraParams = [],
        ?string $dpopJkt = null,
    ): self {
        if (!is_string($state) && $state !== null) {
            $state = $state();
        }

        if ($state === null) {
            $state = Pkce::base64UrlEncode(random_bytes(16));
        }

        if (trim($state) === '') {
            throw new InvalidConfigurationException('State must be a non-empty string');
        }

        $resolvedScopes = $scopes ?? $options->scopes;
        foreach ($resolvedScopes as $scope) {
            if (trim($scope) === '') {
                throw new InvalidConfigurationException('Scopes must be non-empty strings');
            }
        }

        $verifier = $usePkce ? Pkce::generateVerifier() : null;
        $challenge = $verifier !== null ? Pkce::challengeS256($verifier) : null;

        $params = [
            'response_type' => 'code',
            'client_id' => $options->clientId,
        ];

        if ($options->redirectUri !== null) {
            $params['redirect_uri'] = $options->redirectUri;
        }

        if ($resolvedScopes !== []) {
            $params['scope'] = implode(' ', $resolvedScopes);
        }

        $params['state'] = $state;

        if ($verifier !== null) {
            $params['code_challenge'] = $challenge;
            $params['code_challenge_method'] = 'S256';
        }

        if ($nonce !== null) {
            $params['nonce'] = $nonce;
        }

        if ($dpopJkt !== null && $dpopJkt !== '') {
            $params['dpop_jkt'] = $dpopJkt;
        }

        foreach ($extraParams as $name => $value) {
            if ($name === '') {
                throw new InvalidConfigurationException('Extra parameter name must be a non-empty string');
            }

            if (isset(self::REQUIRED_PARAMS[$name])) {
                continue;
            }

            if ($value === null) {
                continue;
            }

            if (!is_string($value) && !is_int($value) && !is_float($value) && !is_bool($value)) {
                throw new InvalidConfigurationException('Extra parameter value must be scalar or null');
            }

            $params[$name] = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
        }

        static $endpointCache = null;

        if ($endpointCache === null) {
            $endpointCache = new \WeakMap();
        }

        $cached = $endpointCache[$options] ?? null;

        if ($cached === null) {
            $endpoint = new Uri($options->authorizationEndpoint);
            $cached = [
                'base' => (string) $endpoint->withQuery('')->withFragment(''),
                'query' => $endpoint->getQuery(),
                'fragment' => $endpoint->getFragment(),
            ];
            $endpointCache[$options] = $cached;
        }

        $existing = $cached['query'];
        $query = http_build_query($params, '', '&', PHP_QUERY_RFC3986);
        $fullQuery = $existing !== '' ? $existing . '&' . $query : $query;
        $url = $cached['base']
            . ($fullQuery !== '' ? '?' . $fullQuery : '')
            . ($cached['fragment'] !== '' ? '#' . $cached['fragment'] : '');

        /** @var array<string, string> $params */
        return new self(
            $url,
            $state,
            $verifier,
            $challenge,
            $resolvedScopes,
            $options->redirectUri,
            $nonce,
            null,
            $dpopJkt,
            $params,
        );
    }
}
