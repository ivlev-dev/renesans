<?php

declare(strict_types=1);

namespace Renesans\Oidc\Client;

use Closure;
use JsonException;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Renesans\Http\Message\Request;
use Renesans\Jwt\Exception\KeyNotFoundException;
use Renesans\OAuth2\Client\DpopProofBuilder;
use Renesans\OAuth2\Client\Exception\OAuth2ClientException;
use Renesans\OAuth2\Client\InProcessRefreshLock;
use Renesans\OAuth2\Client\JarmResponse;
use Renesans\OAuth2\Client\OAuth2Client;
use Renesans\OAuth2\Client\Pkce;
use Renesans\OAuth2\Client\PushedAuthorizationRequest;
use Renesans\OAuth2\Client\RefreshLockInterface;
use Renesans\Oidc\Client\Internal\OidcHttpTransport;
use Renesans\Oidc\Exception\InvalidConfigurationException;
use Renesans\Oidc\Exception\InvalidIdTokenException;
use Renesans\Oidc\Exception\InvalidStateException;
use Renesans\Oidc\Exception\OidcException;
use Renesans\Oidc\Exception\OidcProviderException;
use Renesans\Oidc\Exception\UserInfoException;
use Renesans\Oidc\Support\Url;

class OidcClient
{
    private const STATE_TTL = 600;

    private const RESERVED_PARAMS = [
        'response_type' => true,
        'client_id' => true,
        'redirect_uri' => true,
        'scope' => true,
        'state' => true,
        'nonce' => true,
        'code_challenge' => true,
        'code_challenge_method' => true,
        'dpop_jkt' => true,
    ];

    private readonly OidcAuthorizationStateStoreInterface $stateStore;

    private readonly DiscoveryClient $discovery;

    private readonly JwksProviderInterface $jwksFetcher;

    private readonly IdTokenValidator $validator;

    private readonly TokenClient $tokenClient;

    private readonly ?Closure $clock;

    private readonly ?DpopProofBuilder $dpopProofBuilder;

    private readonly ClientInterface $httpClient;

    private readonly RefreshLockInterface $refreshLock;

    /**
     * @var array<string, OidcToken>
     */
    private array $recentRefreshResults = [];

    /**
     * @param (Closure(): int)|null $clock
     */
    public function __construct(
        private readonly OidcOptions $options,
        ClientInterface $httpClient,
        private readonly ?OAuth2Client $oauth2Client = null,
        ?DiscoveryClient $discovery = null,
        ?OidcAuthorizationStateStoreInterface $stateStore = null,
        ?JwksProviderInterface $jwksFetcher = null,
        ?Closure $clock = null,
        bool $allowUnsafeRedirectingClient = false,
        ?RefreshLockInterface $refreshLock = null,
    ) {
        $this->clock = $clock ?? $options->clock();
        $this->httpClient = OidcHttpTransport::wrap(
            $httpClient,
            $this->options->allowInsecureHttp,
            $allowUnsafeRedirectingClient,
        );
        $this->discovery = $discovery ?? new DiscoveryClient(
            $this->httpClient,
            new InMemoryDiscoveryCache($this->clock),
            $this->clock,
            allowedEndpointHosts: $this->options->allowedEndpointHosts,
            allowInsecureHttp: $this->options->allowInsecureHttp,
            allowUnsafeRedirectingClient: $allowUnsafeRedirectingClient,
        );
        $this->stateStore = $stateStore ?? new InMemoryOidcAuthorizationStateStore();
        $this->jwksFetcher = $jwksFetcher ?? new JwksFetcher(
            $this->httpClient,
            $this->clock,
            allowInsecureHttp: $this->options->allowInsecureHttp,
            allowUnsafeRedirectingClient: $allowUnsafeRedirectingClient,
        );
        $this->dpopProofBuilder = $options->dpopKey !== null ? new DpopProofBuilder($options->dpopKey) : null;
        $this->tokenClient = new TokenClient(
            $options,
            $this->httpClient,
            $this->dpopProofBuilder,
            $allowUnsafeRedirectingClient,
        );
        $this->validator = new IdTokenValidator($options, $this->jwksFetcher, $this->clock);
        $this->refreshLock = $refreshLock ?? new InProcessRefreshLock();
    }

    public function getOptions(): OidcOptions
    {
        return $this->options;
    }

    public function oauth2Client(): ?OAuth2Client
    {
        return $this->oauth2Client;
    }

    public function getStateStore(): OidcAuthorizationStateStoreInterface
    {
        return $this->stateStore;
    }

    public function getDiscovery(): ProviderMetadata
    {
        return $this->discovery->discover(
            $this->options->issuer,
            $this->options->discoveryTtlSeconds,
        );
    }

    public function refreshDiscovery(): ProviderMetadata
    {
        return $this->discovery->discover(
            $this->options->issuer,
            $this->options->discoveryTtlSeconds,
            true,
        );
    }

    public function clearJwksCache(): void
    {
        $this->jwksFetcher->clearCache();
    }

    /**
     * @param list<string>|null $scopes
     * @param array<string, mixed> $extraParams
     */
    public function createAuthorizationUrl(
        ?array $scopes = null,
        ?string $state = null,
        ?bool $usePkce = null,
        ?string $nonce = null,
        ?array $extraParams = [],
    ): OidcAuthorizationRequest {
        return $this->buildAuthorizationRequest($scopes, $state, $usePkce, $nonce, $extraParams, true);
    }

    /**
     * @param list<string>|null $scopes
     * @param array<string, mixed> $extraParams
     */
    private function buildAuthorizationRequest(
        ?array $scopes,
        ?string $state,
        ?bool $usePkce,
        ?string $nonce,
        ?array $extraParams,
        bool $autoPushedAuthorizationRequest,
    ): OidcAuthorizationRequest {
        $metadata = $this->getDiscovery();
        $resolvedScopes = $this->resolveScopes($scopes);
        $usePkce ??= $this->options->usePkce;
        $resolvedState = $state ?? $this->randomToken();
        $resolvedNonce = $nonce ?? $this->randomToken();

        if (trim($resolvedState) === '') {
            throw new InvalidConfigurationException('State must be a non-empty string');
        }

        if (trim($resolvedNonce) === '') {
            throw new InvalidConfigurationException('Nonce must be a non-empty string');
        }

        $verifier = $usePkce ? Pkce::generateVerifier() : null;
        $challenge = $verifier !== null ? Pkce::challengeS256($verifier) : null;

        $params = [
            'response_type' => 'code',
            'client_id' => $this->options->clientId,
            'redirect_uri' => $this->options->redirectUri,
            'scope' => implode(' ', $resolvedScopes),
            'state' => $resolvedState,
            'nonce' => $resolvedNonce,
        ];

        if ($challenge !== null) {
            $params['code_challenge'] = $challenge;
            $params['code_challenge_method'] = 'S256';
        }

        if ($this->options->maxAge !== null) {
            $params['max_age'] = (string) $this->options->maxAge;
        }

        if ($this->dpopProofBuilder !== null) {
            $params['dpop_jkt'] = $this->dpopProofBuilder->thumbprint();
        }

        foreach ($extraParams ?? [] as $name => $value) {
            if ($name === '') {
                throw new InvalidConfigurationException('Extra parameter name must be a non-empty string');
            }

            if (isset(self::RESERVED_PARAMS[$name]) || array_key_exists($name, $params)) {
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

        $maxAge = $this->options->maxAge;

        if (isset($params['max_age']) && is_numeric($params['max_age']) && (int) $params['max_age'] >= 0) {
            $maxAge = (int) $params['max_age'];
        }

        $url = Url::appendQuery($metadata->authorizationEndpoint, $params);

        if ($autoPushedAuthorizationRequest && $metadata->requirePushedAuthorizationRequests) {
            $endpoint = $metadata->pushedAuthorizationEndpoint;

            if ($endpoint === null) {
                throw new OidcProviderException('Provider requires pushed authorization requests but does not declare pushed_authorization_request_endpoint');
            }

            $pushParams = $params;

            if ($this->options->tokenEndpointAuthMethod === OidcOptions::AUTH_CLIENT_SECRET_BASIC) {
                unset($pushParams['client_id']);
            }

            $pushedData = $this->tokenClient->requestEndpoint($endpoint, $pushParams);
            $requestUri = $pushedData['request_uri'] ?? null;

            if (!is_string($requestUri) || trim($requestUri) === '') {
                throw new OidcProviderException('Pushed authorization response is missing request_uri');
            }

            $url = Url::appendQuery($metadata->authorizationEndpoint, [
                'client_id' => $this->options->clientId,
                'request_uri' => $requestUri,
            ]);
        }

        $now = $this->now();

        $this->stateStore->save(new OidcAuthorizationState(
            state: $resolvedState,
            codeVerifier: $verifier,
            redirectUri: $this->options->redirectUri,
            scopes: $resolvedScopes,
            nonce: $resolvedNonce,
            createdAt: $now,
            expiresAt: $now + self::STATE_TTL,
            maxAge: $maxAge,
        ));

        return new OidcAuthorizationRequest(
            url: $url,
            state: $resolvedState,
            nonce: $resolvedNonce,
            codeVerifier: $verifier,
            codeChallenge: $challenge,
            codeChallengeMethod: $challenge !== null ? 'S256' : null,
            scopes: $resolvedScopes,
            redirectUri: $this->options->redirectUri,
            parameters: $params,
        );
    }

    /**
     * @param array<string, mixed> $extraParams
     */
    public function exchangeAuthorizationCode(
        string $code,
        string $state,
        array $extraParams = [],
    ): OidcAuthenticationResult {
        if (trim($code) === '') {
            throw new OidcException('Authorization code must not be empty');
        }

        $peekable = $this->stateStore instanceof PeekableOidcAuthorizationStateStoreInterface;
        $authorizationState = $peekable
            ? $this->stateStore->peek($state, $this->now())
            : $this->stateStore->consume($state, $this->now());

        if ($authorizationState === null) {
            throw new InvalidStateException('Authorization state is invalid, expired or already used');
        }

        $metadata = $this->getDiscovery();
        $params = [
            'grant_type' => 'authorization_code',
            'code' => $code,
        ];

        if ($authorizationState->redirectUri !== null) {
            $params['redirect_uri'] = $authorizationState->redirectUri;
        }

        if ($authorizationState->codeVerifier !== null) {
            $params['code_verifier'] = $authorizationState->codeVerifier;
        }

        foreach ($extraParams as $name => $value) {
            if ($name === '' || array_key_exists($name, $params)) {
                continue;
            }

            if (is_string($value)) {
                $params[$name] = $value;
            } elseif (is_int($value) || is_float($value)) {
                $params[$name] = (string) $value;
            } elseif (is_bool($value)) {
                $params[$name] = $value ? 'true' : 'false';
            }
        }

        $data = $this->tokenClient->request($metadata->tokenEndpoint, $params);
        $accessToken = $this->requireAccessToken($data);
        $tokenType = $this->tokenType($data);
        $refreshToken = $this->optionalString($data, 'refresh_token');
        $expiresAt = $this->expiresAt($data);
        $scopes = $this->responseScopes($data, $authorizationState->scopes);
        $idToken = $data['id_token'] ?? null;

        if (!is_string($idToken) || trim($idToken) === '') {
            throw new InvalidIdTokenException('Token response is missing id_token');
        }

        $claims = $this->validator->validate(
            idToken: $idToken,
            metadata: $metadata,
            expectedNonce: $authorizationState->nonce,
            accessToken: $accessToken,
            code: $code,
            maxAge: $authorizationState->maxAge,
        );

        if ($peekable) {
            $consumed = $this->stateStore->consume($state, $this->now());

            if ($consumed === null) {
                throw new InvalidStateException('Authorization state is invalid, expired or already used');
            }
        }

        $token = new OidcToken(
            accessToken: $accessToken,
            idToken: $idToken,
            claims: $claims,
            tokenType: $tokenType,
            refreshToken: $refreshToken,
            expiresAt: $expiresAt,
            scopes: $scopes,
            userinfo: null,
            rawResponse: $data,
        );

        return new OidcAuthenticationResult($token, $claims, null);
    }

    public function refreshToken(OidcToken $token): OidcToken
    {
        if ($token->refreshToken === null || $token->refreshToken === '') {
            throw new OidcException('Token does not contain a refresh token');
        }

        $refreshTokenValue = $token->refreshToken;
        $lockKey = hash('sha256', $refreshTokenValue);

        if (!$this->refreshLock->acquire($lockKey, 10)) {
            throw new OidcException('Timed out waiting for concurrent token refresh');
        }

        try {
            $cached = $this->recentRefreshResults[$lockKey] ?? null;

            if ($cached !== null) {
                return $cached;
            }

            $metadata = $this->getDiscovery();
            $data = $this->tokenClient->request($metadata->tokenEndpoint, [
                'grant_type' => 'refresh_token',
                'refresh_token' => $refreshTokenValue,
            ]);

            $accessToken = $this->requireAccessToken($data);
            $tokenType = $this->tokenType($data);
            $refreshToken = $this->optionalString($data, 'refresh_token') ?? $refreshTokenValue;
            $expiresAt = $this->expiresAt($data);
            $scopes = $this->responseScopes($data, $token->scopes);
            $idToken = $token->idToken;
            $claims = $token->claims;

            if (array_key_exists('id_token', $data)) {
                $newIdToken = $data['id_token'];

                if (!is_string($newIdToken) || trim($newIdToken) === '') {
                    throw new InvalidIdTokenException('Refresh response contains an invalid id_token');
                }

                $newClaims = $this->validator->validate(
                    idToken: $newIdToken,
                    metadata: $metadata,
                    expectedNonce: null,
                    accessToken: $accessToken,
                );

                $oldSubject = $token->claims->getSubject();
                $newSubject = $newClaims->getSubject();

                if ($oldSubject !== null && ($newSubject === null || !hash_equals($oldSubject, $newSubject))) {
                    throw new InvalidIdTokenException('Refreshed ID token subject does not match the original subject');
                }

                $idToken = $newIdToken;
                $claims = $newClaims;
            }

            $newToken = new OidcToken(
                accessToken: $accessToken,
                idToken: $idToken,
                claims: $claims,
                tokenType: $tokenType,
                refreshToken: $refreshToken,
                expiresAt: $expiresAt,
                scopes: $scopes,
                userinfo: $token->userinfo,
                rawResponse: $data,
            );

            if (count($this->recentRefreshResults) >= 64 && !isset($this->recentRefreshResults[$lockKey])) {
                $this->recentRefreshResults = array_slice($this->recentRefreshResults, 1, null, true);
            }

            $this->recentRefreshResults[$lockKey] = $newToken;

            return $newToken;
        } finally {
            $this->refreshLock->release($lockKey);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function fetchUserInfo(OidcToken|string $accessToken, ?string $expectedSubject = null): array
    {
        if ($accessToken instanceof OidcToken) {
            $expectedSubject ??= $accessToken->claims->getSubject();
            $rawToken = $accessToken->accessToken;
        } else {
            $rawToken = $accessToken;
        }

        if (trim($rawToken) === '') {
            throw new OidcException('Access token must not be empty');
        }

        $metadata = $this->getDiscovery();
        $endpoint = $metadata->userinfoEndpoint;

        if ($endpoint === null) {
            throw new OidcProviderException('Provider metadata does not declare userinfo_endpoint');
        }

        $headers = [
            'Accept' => 'application/json',
        ];
        $isDpop = $accessToken instanceof OidcToken && strcasecmp($accessToken->tokenType, 'DPoP') === 0;

        if ($isDpop) {
            if ($this->dpopProofBuilder === null) {
                throw new OidcException('DPoP key is required for a DPoP-bound access token');
            }

            $headers['Authorization'] = 'DPoP ' . $rawToken;
            $headers['DPoP'] = $this->dpopProofBuilder->build(
                'GET',
                $endpoint,
                accessToken: $rawToken,
                now: $this->now(),
            );
        } else {
            $headers['Authorization'] = 'Bearer ' . $rawToken;
        }

        $request = new Request('GET', $endpoint, $headers);

        try {
            $response = $this->httpClient->sendRequest($request);
        } catch (ClientExceptionInterface $exception) {
            throw new UserInfoException('UserInfo request failed: ' . $exception->getMessage());
        }

        $status = $response->getStatusCode();
        $body = (string) $response->getBody();

        if ($status >= 300 && $status < 400) {
            throw new UserInfoException(
                'UserInfo endpoint redirected with HTTP ' . $status . '; redirects are not allowed',
                $status,
            );
        }

        $decoded = $this->decodeObject($body);
        $error = $decoded !== null && isset($decoded['error']) && is_string($decoded['error']) && $decoded['error'] !== ''
            ? $decoded['error']
            : null;
        $description = $decoded !== null && isset($decoded['error_description']) && is_string($decoded['error_description'])
            ? $decoded['error_description']
            : null;

        if ($status < 200 || $status >= 300) {
            $message = 'UserInfo request failed with HTTP ' . $status;

            if ($error !== null) {
                $message .= ': ' . $error;
            }

            if ($description !== null && $description !== '') {
                $message .= ' (' . $description . ')';
            }

            throw new UserInfoException($message, $status, $error);
        }

        if ($decoded === null) {
            throw new UserInfoException('UserInfo response is not a valid JSON object', $status);
        }

        if ($error !== null) {
            throw new UserInfoException('UserInfo request failed: ' . $error, $status, $error);
        }

        if ($expectedSubject !== null && !array_key_exists('sub', $decoded)) {
            throw new UserInfoException('UserInfo response is missing the required "sub" claim', $status);
        }

        if (array_key_exists('sub', $decoded)) {
            $subject = $decoded['sub'];

            if (!is_string($subject) || trim($subject) === '') {
                throw new UserInfoException('UserInfo "sub" claim must be a non-empty string', $status);
            }

            if ($expectedSubject !== null && !hash_equals($expectedSubject, $subject)) {
                throw new UserInfoException('UserInfo subject does not match the expected subject', $status);
            }
        }

        return $decoded;
    }

    public function buildEndSessionUrl(
        ?string $idToken = null,
        ?string $postLogoutRedirectUri = null,
        ?string $state = null,
    ): ?string {
        $metadata = $this->getDiscovery();
        $endpoint = $metadata->endSessionEndpoint;

        if ($endpoint === null) {
            return null;
        }

        $query = [];
        $idTokenHint = $idToken ?? '';

        if ($idTokenHint !== '') {
            $query['id_token_hint'] = $idTokenHint;
        }

        $postLogout = $postLogoutRedirectUri ?? $this->options->postLogoutRedirectUri;

        if ($postLogout !== null && $postLogout !== '') {
            $query['post_logout_redirect_uri'] = $postLogout;
        }

        if ($state !== null && $state !== '') {
            $query['state'] = $state;
        }

        return Url::appendQuery($endpoint, $query);
    }

    /**
     * @param array<string, string> $authorizationParams
     */
    public function pushAuthorizationRequest(array $authorizationParams): PushedAuthorizationRequest
    {
        $metadata = $this->getDiscovery();
        $endpoint = $metadata->pushedAuthorizationEndpoint;

        if ($endpoint === null) {
            throw new OidcProviderException('Provider metadata does not declare pushed_authorization_request_endpoint');
        }

        if ($this->options->tokenEndpointAuthMethod === OidcOptions::AUTH_CLIENT_SECRET_BASIC) {
            unset($authorizationParams['client_id']);
        }

        $data = $this->tokenClient->requestEndpoint($endpoint, $authorizationParams);
        $authorizationUrl = Url::appendQuery($metadata->authorizationEndpoint, [
            'client_id' => $this->options->clientId,
            'request_uri' => is_string($data['request_uri'] ?? null) ? $data['request_uri'] : '',
        ]);

        return PushedAuthorizationRequest::fromResponse($data, $this->now(), $authorizationUrl);
    }

    /**
     * @param list<string>|null $scopes
     * @param array<string, mixed>|null $extraParams
     */
    public function createPushedAuthorizationRequest(
        ?array $scopes = null,
        ?string $state = null,
        ?bool $usePkce = null,
        ?string $nonce = null,
        ?array $extraParams = [],
    ): PushedAuthorizationRequest {
        $request = $this->buildAuthorizationRequest($scopes, $state, $usePkce, $nonce, $extraParams, false);

        return $this->pushAuthorizationRequest($request->parameters);
    }

    public function verifyJarmResponse(string $jwt): JarmResponse
    {
        $metadata = $this->getDiscovery();
        $keys = $this->jwksFetcher->getKeys($metadata->jwksUri);

        try {
            return JarmResponse::verify(
                $jwt,
                $keys,
                $this->options->issuer,
                $this->options->clientId,
                $this->now(),
                $this->options->leewaySeconds,
            );
        } catch (OAuth2ClientException $exception) {
            if (!$exception->getPrevious() instanceof KeyNotFoundException) {
                throw $exception;
            }
        }

        $refreshedKeys = $this->jwksFetcher->getKeys($metadata->jwksUri, true);

        return JarmResponse::verify(
            $jwt,
            $refreshedKeys,
            $this->options->issuer,
            $this->options->clientId,
            $this->now(),
            $this->options->leewaySeconds,
        );
    }

    /**
     * @param list<string>|null $scopes
     * @return list<string>
     */
    private function resolveScopes(?array $scopes): array
    {
        $resolved = $scopes ?? $this->options->scopes;
        $result = [];
        $seen = [];

        foreach ($resolved as $scope) {
            if (trim($scope) === '' || strpbrk($scope, " \t\n\r\f\v") !== false) {
                throw new InvalidConfigurationException('Scopes must be non-empty tokens without whitespace');
            }

            if (!isset($seen[$scope])) {
                $seen[$scope] = true;
                $result[] = $scope;
            }
        }

        if (!isset($seen['openid'])) {
            array_unshift($result, 'openid');
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function requireAccessToken(array $data): string
    {
        $accessToken = $data['access_token'] ?? null;

        if (!is_string($accessToken) || trim($accessToken) === '') {
            throw new OidcProviderException('Token response is missing access_token');
        }

        return $accessToken;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function tokenType(array $data): string
    {
        $tokenType = $data['token_type'] ?? null;

        return is_string($tokenType) && $tokenType !== '' ? $tokenType : 'Bearer';
    }

    /**
     * @param array<string, mixed> $data
     */
    private function optionalString(array $data, string $name): ?string
    {
        if (!array_key_exists($name, $data) || $data[$name] === null) {
            return null;
        }

        if (!is_string($data[$name]) || $data[$name] === '') {
            throw new OidcProviderException(sprintf('Token response field "%s" must be a non-empty string', $name));
        }

        return $data[$name];
    }

    /**
     * @param array<string, mixed> $data
     */
    private function expiresAt(array $data): ?int
    {
        $expiresIn = $data['expires_in'] ?? null;

        if ((is_int($expiresIn) || is_float($expiresIn) || is_string($expiresIn)) && is_numeric($expiresIn)) {
            return $this->now() + max(0, (int) $expiresIn);
        }

        return null;
    }

    /**
     * @param array<string, mixed> $data
     * @param list<string> $fallback
     * @return list<string>
     */
    private function responseScopes(array $data, array $fallback): array
    {
        $scope = $data['scope'] ?? null;

        if (is_string($scope)) {
            $trimmed = trim($scope);

            if ($trimmed !== '') {
                if (strpbrk($trimmed, " \t\n\r\f\v") === false) {
                    return [$trimmed];
                }

                $parts = preg_split('/\s+/', $trimmed);

                if ($parts !== false) {
                    $scopes = [];

                    foreach ($parts as $part) {
                        if ($part !== '') {
                            $scopes[] = $part;
                        }
                    }

                    if ($scopes !== []) {
                        return $scopes;
                    }
                }
            }
        }

        return $fallback;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decodeObject(string $body): ?array
    {
        try {
            $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (!is_array($decoded) || (array_is_list($decoded) && $decoded !== [])) {
            return null;
        }

        foreach ($decoded as $key => $_) {
            if (!is_string($key)) {
                return null;
            }
        }

        return $decoded;
    }

    private function randomToken(): string
    {
        return Pkce::base64UrlEncode(random_bytes(24));
    }

    private function now(): int
    {
        if ($this->clock === null) {
            return time();
        }

        return ($this->clock)();
    }
}
