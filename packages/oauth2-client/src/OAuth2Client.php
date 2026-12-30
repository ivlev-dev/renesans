<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Client;

use JsonException;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Renesans\Http\Message\Request;
use Renesans\Jwt\Key\KeySet;
use Renesans\OAuth2\Client\Exception\AccessDeniedException;
use Renesans\OAuth2\Client\Exception\DeviceAuthorizationPendingException;
use Renesans\OAuth2\Client\Exception\ExpiredTokenException;
use Renesans\OAuth2\Client\Exception\InvalidConfigurationException;
use Renesans\OAuth2\Client\Exception\InvalidStateException;
use Renesans\OAuth2\Client\Exception\MissingRefreshTokenException;
use Renesans\OAuth2\Client\Exception\OAuth2ClientException;
use Renesans\OAuth2\Client\Exception\OAuth2ServerErrorException;
use Renesans\OAuth2\Client\Exception\SlowDownException;
use Renesans\OAuth2\Client\Exception\TokenRequestException;
use Renesans\OAuth2\Client\Internal\HttpTransport;

final class OAuth2Client
{
    private const STATE_TTL = 600;

    private const REFRESH_RESULT_TTL = 60;

    private readonly AuthorizationStateStoreInterface $stateStore;

    private readonly ?TokenStoreInterface $tokenStore;

    /**
     * @var (\Closure(): int)|null
     */
    private readonly ?\Closure $clock;

    /**
     * @var array<string, string>
     */
    private readonly array $baseHeaders;

    private readonly ?DpopProofBuilder $dpopProofBuilder;

    private readonly RefreshLockInterface $refreshLock;

    private ?ClientInterface $transport = null;

    /**
     * @var array<string, array{token: OAuth2Token, expiresAt: int}>
     */
    private array $recentRefreshResults = [];

    /**
     * @param (\Closure(): int)|null $clock
     */
    public function __construct(
        private readonly OAuth2ClientOptions $options,
        private readonly ClientInterface $httpClient,
        ?AuthorizationStateStoreInterface $stateStore = null,
        ?TokenStoreInterface $tokenStore = null,
        ?\Closure $clock = null,
        ?RefreshLockInterface $refreshLock = null,
    ) {
        $this->stateStore = $stateStore ?? new InMemoryAuthorizationStateStore();
        $this->tokenStore = $tokenStore;
        $this->clock = $clock ?? $options->clock;
        $this->dpopProofBuilder = $options->dpopKey !== null ? new DpopProofBuilder($options->dpopKey) : null;
        $this->refreshLock = $refreshLock ?? new InProcessRefreshLock();

        $headers = [];

        foreach ($options->defaultHeaders as $name => $value) {
            $lower = strtolower($name);

            if ($lower === 'accept' || $lower === 'content-type' || $lower === 'authorization') {
                continue;
            }

            $headers[$name] = $value;
        }

        $headers['Accept'] = 'application/json';
        $headers['Content-Type'] = 'application/x-www-form-urlencoded';

        if ($options->tokenEndpointAuthMethod === OAuth2ClientOptions::AUTH_CLIENT_SECRET_BASIC) {
            $credentials = rawurlencode($options->clientId)
                . ':'
                . rawurlencode($options->clientSecret ?? '');
            $headers['Authorization'] = 'Basic ' . base64_encode($credentials);
        }

        $this->baseHeaders = $headers;
    }

    public function getOptions(): OAuth2ClientOptions
    {
        return $this->options;
    }

    public function getTokenStore(): ?TokenStoreInterface
    {
        return $this->tokenStore;
    }

    public function getStateStore(): AuthorizationStateStoreInterface
    {
        return $this->stateStore;
    }

    public function getDpopProofBuilder(): ?DpopProofBuilder
    {
        return $this->dpopProofBuilder;
    }

    /**
     * @param list<string>|null $scopes
     * @param array<string, mixed>|null $extraParams
     */
    public function createAuthorizationUrl(
        ?array $scopes = null,
        ?string $state = null,
        ?string $nonce = null,
        bool $usePkce = true,
        ?array $extraParams = [],
    ): AuthorizationRequest {
        $request = AuthorizationRequest::buildAuthorizationUrl(
            $this->options,
            $scopes,
            $state,
            $nonce,
            $usePkce,
            $extraParams ?? [],
            $this->dpopProofBuilder?->thumbprint(),
        );

        $createdAt = $this->now();

        $this->stateStore->save(new AuthorizationState(
            $request->state,
            $request->codeVerifier,
            $request->redirectUri,
            $request->scopes,
            $request->nonce,
            $createdAt,
            $createdAt + self::STATE_TTL,
        ));

        return $request;
    }

    /**
     * @param array<string, mixed>|null $extraParams
     */
    public function exchangeAuthorizationCode(string $code, string $state, ?array $extraParams = []): OAuth2Token
    {
        if (trim($code) === '') {
            throw new TokenRequestException('Authorization code must not be empty');
        }

        $peekable = $this->stateStore instanceof PeekableAuthorizationStateStoreInterface;
        $authorizationState = $peekable
            ? $this->stateStore->peek($state, $this->now())
            : $this->stateStore->consume($state, $this->now());

        if ($authorizationState === null) {
            throw new InvalidStateException('Authorization state is invalid, expired or already used');
        }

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

        $merged = $this->mergeExtraParams($params, $extraParams ?? []);

        $token = $this->requestToken($merged, $authorizationState->scopes);

        if ($peekable) {
            $consumed = $this->stateStore->consume($state, $this->now());

            if ($consumed === null) {
                throw new InvalidStateException('Authorization state is invalid, expired or already used');
            }
        }

        $this->tokenStore?->save($token);

        return $token;
    }

    /**
     * @param list<string>|null $scopes
     */
    public function refreshToken(OAuth2Token|string $token, ?array $scopes = null): OAuth2Token
    {
        $oldToken = $token instanceof OAuth2Token ? $token : null;
        $refreshToken = $token instanceof OAuth2Token ? $token->refreshToken : $token;

        if ($refreshToken === null || $refreshToken === '') {
            throw new MissingRefreshTokenException($token instanceof OAuth2Token ? 'Token does not contain a refresh token' : 'Refresh token is required');
        }

        $this->validateScopes($scopes);
        $lockKey = hash('sha256', $refreshToken);
        $cacheKey = $lockKey . "\0" . $this->refreshScopeKey($scopes);

        if (!$this->refreshLock->acquire($lockKey, 10)) {
            throw new OAuth2ClientException('Timed out waiting for concurrent token refresh');
        }

        try {
            $cached = $this->cachedRefreshResult($cacheKey);
            $stored = $oldToken !== null ? $this->tokenStore?->get() : null;

            if ($stored !== null && $cached !== null) {
                $comparison = $this->compareRefreshResults($stored, $cached, $refreshToken, $oldToken);

                if ($comparison > 0) {
                    return $this->resolveStoredRefreshResult($stored, $scopes, $cacheKey);
                }

                return $cached;
            }

            if ($stored !== null && $this->storedRefreshTokenIsNewer($stored, $refreshToken)) {
                return $this->resolveStoredRefreshResult($stored, $scopes, $cacheKey);
            }

            if ($cached !== null) {
                return $cached;
            }

            $params = [
                'grant_type' => 'refresh_token',
                'refresh_token' => $refreshToken,
            ];

            if ($scopes !== null && $scopes !== []) {
                $params['scope'] = implode(' ', $scopes);
            }

            $fallbackScopes = $scopes ?? ($oldToken !== null ? $oldToken->scopes : []);
            $newToken = $this->requestToken($params, $fallbackScopes);

            if ($newToken->refreshToken === null || $newToken->refreshToken === '') {
                $newToken = new OAuth2Token(
                    $newToken->accessToken,
                    $newToken->tokenType,
                    $refreshToken,
                    $newToken->expiresAt,
                    $newToken->scopes !== [] ? $newToken->scopes : $fallbackScopes,
                    $newToken->rawResponse,
                );
            }

            if ($oldToken !== null && $this->tokenStore !== null) {
                $latestStored = $this->tokenStore->get();

                if ($latestStored !== null) {
                    $comparison = $this->compareRefreshResults($latestStored, $newToken, $refreshToken, $oldToken);

                    if ($comparison > 0) {
                        return $this->resolveStoredRefreshResult($latestStored, $scopes, $cacheKey);
                    }

                    if ($comparison === 0) {
                        $this->rememberRefreshResult($cacheKey, $newToken);

                        return $newToken;
                    }
                }
            }

            $this->rememberRefreshResult($cacheKey, $newToken);
            $this->tokenStore?->save($newToken);

            return $newToken;
        } finally {
            $this->refreshLock->release($lockKey);
        }
    }

    /**
     * @param list<string>|null $scopes
     */
    public function clientCredentials(?array $scopes = null): OAuth2Token
    {
        $this->validateScopes($scopes);
        $resolvedScopes = $scopes ?? $this->options->scopes;

        $params = [
            'grant_type' => 'client_credentials',
        ];

        if ($resolvedScopes !== []) {
            $params['scope'] = implode(' ', $resolvedScopes);
        }

        $token = $this->requestToken($params, $resolvedScopes);
        $this->tokenStore?->save($token);

        return $token;
    }

    /**
     * @param list<string>|null $scopes
     */
    public function startDeviceAuthorization(?array $scopes = null): DeviceAuthorization
    {
        $endpoint = $this->options->deviceAuthorizationEndpoint;

        if ($endpoint === null) {
            throw new InvalidConfigurationException('Device authorization endpoint is not configured');
        }

        $resolvedScopes = $scopes ?? $this->options->scopes;
        $this->validateScopes($resolvedScopes);
        $params = [];

        if ($resolvedScopes !== []) {
            $params['scope'] = implode(' ', $resolvedScopes);
        }

        $request = $this->buildClientRequest($endpoint, $params);
        $response = $this->send($request);
        $data = $this->parseJsonResponse($response, 'Device authorization request failed');

        return DeviceAuthorization::fromResponse($data, $this->now());
    }

    public function pollDeviceToken(string|DeviceAuthorization $deviceCode): OAuth2Token
    {
        $rawDeviceCode = $deviceCode instanceof DeviceAuthorization ? $deviceCode->deviceCode : $deviceCode;

        if (trim($rawDeviceCode) === '') {
            throw new OAuth2ClientException('Device code must not be empty');
        }

        $params = [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:device_code',
            'device_code' => $rawDeviceCode,
        ];

        try {
            $token = $this->requestToken($params, []);
        } catch (TokenRequestException $exception) {
            $description = $exception->errorDescription;
            $status = $exception->statusCode;

            if ($exception->error === 'authorization_pending') {
                throw new DeviceAuthorizationPendingException($description, $status);
            }

            if ($exception->error === 'slow_down') {
                throw new SlowDownException($description, $status);
            }

            if ($exception->error === 'expired_token') {
                throw new ExpiredTokenException($description, $status);
            }

            if ($exception->error === 'access_denied') {
                throw new AccessDeniedException($description, $status);
            }

            throw $exception;
        }

        $this->tokenStore?->save($token);

        return $token;
    }

    /**
     * @param (callable(int): void)|null $sleeper
     */
    public function waitForDeviceToken(
        DeviceAuthorization $authorization,
        ?callable $sleeper = null,
        ?int $maxAttempts = null,
    ): OAuth2Token {
        $interval = max(1, $authorization->interval);
        $attempt = 0;

        while ($maxAttempts === null || $attempt < $maxAttempts) {
            $attempt++;

            try {
                return $this->pollDeviceToken($authorization);
            } catch (DeviceAuthorizationPendingException) {
                $this->pause($interval, $sleeper);
            } catch (SlowDownException) {
                $interval += 5;
                $this->pause($interval, $sleeper);
            }
        }

        throw new DeviceAuthorizationPendingException('Device authorization polling exceeded maximum attempts');
    }

    /**
     * @param (callable(int): void)|null $sleeper
     */
    private function pause(int $seconds, ?callable $sleeper): void
    {
        if ($sleeper !== null) {
            $sleeper($seconds);

            return;
        }

        if (
            class_exists(\Renesans\Coroutine\Coroutine::class)
            && \Renesans\Coroutine\Coroutine::getCurrent() !== null
            && function_exists('Renesans\\Coroutine\\delay')
        ) {
            \Renesans\Coroutine\delay((float) $seconds);

            return;
        }

        sleep($seconds);
    }

    /**
     * @param array<string, mixed> $authorizationParams
     */
    public function pushAuthorizationRequest(array $authorizationParams): PushedAuthorizationRequest
    {
        $endpoint = $this->options->pushedAuthorizationEndpoint;

        if ($endpoint === null) {
            throw new InvalidConfigurationException('Pushed authorization endpoint is not configured');
        }

        if ($this->options->tokenEndpointAuthMethod === OAuth2ClientOptions::AUTH_CLIENT_SECRET_BASIC) {
            unset($authorizationParams['client_id']);
        }

        $request = $this->buildClientRequest($endpoint, $authorizationParams);
        $response = $this->send($request);
        $data = $this->parseJsonResponse($response, 'Pushed authorization request failed');

        return PushedAuthorizationRequest::fromResponse($data, $this->now());
    }

    /**
     * @param list<string>|null $scopes
     * @param array<string, mixed>|null $extraParams
     */
    public function createPushedAuthorizationRequest(
        ?array $scopes = null,
        ?string $state = null,
        ?string $nonce = null,
        bool $usePkce = true,
        ?array $extraParams = [],
    ): PushedAuthorizationRequest {
        $request = AuthorizationRequest::buildAuthorizationUrl(
            $this->options,
            $scopes,
            $state,
            $nonce,
            $usePkce,
            $extraParams ?? [],
            $this->dpopProofBuilder?->thumbprint(),
        );

        $createdAt = $this->now();

        $this->stateStore->save(new AuthorizationState(
            $request->state,
            $request->codeVerifier,
            $request->redirectUri,
            $request->scopes,
            $request->nonce,
            $createdAt,
            $createdAt + self::STATE_TTL,
        ));

        $pushed = $this->pushAuthorizationRequest($request->parameters);
        $authorizationUrl = self::appendQuery($this->options->authorizationEndpoint, [
            'client_id' => $this->options->clientId,
            'request_uri' => $pushed->requestUri,
        ]);

        return new PushedAuthorizationRequest(
            $pushed->requestUri,
            $pushed->expiresIn,
            $pushed->expiresAt,
            $authorizationUrl,
            $pushed->rawResponse,
        );
    }

    public function parseJarmResponse(string $jwt, KeySet $keys, ?string $issuer = null): JarmResponse
    {
        $resolvedIssuer = $issuer;

        if ($resolvedIssuer === null) {
            throw new InvalidConfigurationException('Issuer is required to verify JARM responses');
        }

        return JarmResponse::verify(
            $jwt,
            $keys,
            $resolvedIssuer,
            $this->options->clientId,
            $this->now(),
            $this->options->leeway,
        );
    }

    public function revokeToken(OAuth2Token|string $token, string $tokenTypeHint = 'access_token'): void
    {
        $endpoint = $this->options->revocationEndpoint;
        if ($endpoint === null) {
            throw new InvalidConfigurationException('Revocation endpoint is not configured');
        }

        $tokenValue = $token instanceof OAuth2Token ? $token->accessToken : $token;
        if (trim($tokenValue) === '') {
            throw new OAuth2ClientException('Token to revoke must not be empty');
        }

        $request = $this->buildClientRequest($endpoint, [
            'token' => $tokenValue,
            'token_type_hint' => $tokenTypeHint,
        ]);

        $response = $this->send($request);
        $status = $response->getStatusCode();

        if ($status >= 200 && $status < 300) {
            return;
        }

        $this->throwForErrorResponse($response, 'Token revocation failed');
    }

    /**
     * @return array<string, mixed>
     */
    public function introspectToken(string $token, string $tokenTypeHint = 'access_token'): array
    {
        $endpoint = $this->options->introspectionEndpoint;
        if ($endpoint === null) {
            throw new InvalidConfigurationException('Introspection endpoint is not configured');
        }

        if (trim($token) === '') {
            throw new OAuth2ClientException('Token to introspect must not be empty');
        }

        $request = $this->buildClientRequest($endpoint, [
            'token' => $token,
            'token_type_hint' => $tokenTypeHint,
        ]);

        $response = $this->send($request);

        return $this->parseJsonResponse($response, 'Token introspection failed');
    }

    public function sendAuthorizedRequest(
        RequestInterface $request,
        ?OAuth2Token $token = null,
        bool $refreshIfExpired = true,
    ): ResponseInterface {
        $current = $token ?? $this->tokenStore?->get();
        if ($current === null) {
            throw new OAuth2ClientException('No OAuth2 token available for authorized request');
        }

        if ($refreshIfExpired && $current->isExpired($this->now(), $this->options->leeway) && $current->hasRefreshToken()) {
            $current = $this->refreshToken($current);
        }

        $response = $this->send($this->withAccessToken($request, $current));

        if (
            $response->getStatusCode() === 401
            && $refreshIfExpired
            && $current->hasRefreshToken()
        ) {
            $refreshed = $this->refreshToken($current);
            $body = $request->getBody();
            if ($body->isSeekable()) {
                $body->rewind();
            }

            $response = $this->send($this->withAccessToken($request, $refreshed));
        }

        return $response;
    }

    private function send(RequestInterface $request): ResponseInterface
    {
        $this->transport ??= HttpTransport::wrap(
            $this->httpClient,
            $this->options->allowInsecureHttp,
            $this->options->allowUnsafeRedirectingClient,
        );
        $response = $this->transport->sendRequest($request);
        $status = $response->getStatusCode();

        if ($status >= 300 && $status < 400) {
            throw new OAuth2ServerErrorException(
                'OAuth2 request redirected with HTTP ' . $status . '; redirects are not allowed',
                $status,
            );
        }

        return $response;
    }

    private function rememberRefreshResult(string $key, OAuth2Token $token): void
    {
        foreach ($this->recentRefreshResults as $cachedKey => $entry) {
            if ($entry['expiresAt'] <= $this->now()) {
                unset($this->recentRefreshResults[$cachedKey]);
            }
        }

        if (count($this->recentRefreshResults) >= 64 && !isset($this->recentRefreshResults[$key])) {
            $this->recentRefreshResults = array_slice($this->recentRefreshResults, 1, null, true);
        }

        $this->recentRefreshResults[$key] = [
            'token' => $token,
            'expiresAt' => $this->now() + self::REFRESH_RESULT_TTL,
        ];
    }

    private function cachedRefreshResult(string $key): ?OAuth2Token
    {
        $entry = $this->recentRefreshResults[$key] ?? null;

        if ($entry === null) {
            return null;
        }

        if ($entry['expiresAt'] <= $this->now()) {
            unset($this->recentRefreshResults[$key]);

            return null;
        }

        return $entry['token'];
    }

    /**
     * @param list<string>|null $scopes
     */
    private function refreshScopeKey(?array $scopes): string
    {
        if ($scopes === null) {
            return 'default';
        }

        $normalized = [];

        foreach ($scopes as $scope) {
            $normalized[$scope] = true;
        }

        $keys = array_keys($normalized);
        sort($keys, SORT_STRING);

        return 'explicit:' . implode("\0", $keys);
    }

    /**
     * @param list<string>|null $scopes
     */
    private function tokenMatchesRequestedScopes(OAuth2Token $token, ?array $scopes): bool
    {
        if ($scopes === null || $scopes === []) {
            return true;
        }

        $requested = [];

        foreach ($scopes as $scope) {
            $requested[$scope] = true;
        }

        $actual = [];

        foreach ($token->scopes as $scope) {
            $actual[$scope] = true;
        }

        $requestedList = array_keys($requested);
        $actualList = array_keys($actual);
        sort($requestedList, SORT_STRING);
        sort($actualList, SORT_STRING);

        return $requestedList === $actualList;
    }

    private function storedRefreshTokenIsNewer(OAuth2Token $stored, string $oldRefreshToken): bool
    {
        $storedRefreshToken = $stored->refreshToken;

        return $storedRefreshToken !== null
            && $storedRefreshToken !== ''
            && !hash_equals($oldRefreshToken, $storedRefreshToken);
    }

    private function compareRefreshResults(
        OAuth2Token $stored,
        OAuth2Token $candidate,
        string $oldRefreshToken,
        ?OAuth2Token $requestedToken,
    ): int {
        $storedRefresh = $stored->refreshToken;
        $candidateRefresh = $candidate->refreshToken;

        if ($this->isRequestedBaseToken($stored, $requestedToken)) {
            return $candidate->accessToken === $stored->accessToken
                && $candidate->refreshToken === $stored->refreshToken
                && $candidate->expiresAt === $stored->expiresAt
                ? 0
                : -1;
        }

        if ($storedRefresh !== null && $storedRefresh !== '' && $candidateRefresh !== null && $candidateRefresh !== '' && hash_equals($storedRefresh, $candidateRefresh)) {
            if ($stored->accessToken === $candidate->accessToken && $stored->expiresAt === $candidate->expiresAt) {
                return 0;
            }

            if ($stored->expiresAt === null && $candidate->expiresAt === null) {
                return 1;
            }

            if ($stored->expiresAt === null) {
                return 1;
            }

            if ($candidate->expiresAt === null) {
                return -1;
            }

            if ($stored->expiresAt > $candidate->expiresAt) {
                return 1;
            }

            if ($stored->expiresAt < $candidate->expiresAt) {
                return -1;
            }

            return 1;
        }

        $storedIsOld = $storedRefresh === null || $storedRefresh === '' || hash_equals($oldRefreshToken, $storedRefresh);
        $candidateIsOld = $candidateRefresh === null || $candidateRefresh === '' || hash_equals($oldRefreshToken, $candidateRefresh);

        if (!$storedIsOld && !$candidateIsOld) {
            return 1;
        }

        if ($storedIsOld && !$candidateIsOld) {
            return -1;
        }

        if (!$storedIsOld) {
            return 1;
        }

        $storedExpiry = $stored->expiresAt ?? PHP_INT_MIN;
        $candidateExpiry = $candidate->expiresAt ?? PHP_INT_MIN;

        if ($storedExpiry > $candidateExpiry) {
            return 1;
        }

        if ($storedExpiry < $candidateExpiry) {
            return -1;
        }

        return $stored->accessToken === $candidate->accessToken ? 0 : 1;
    }

    private function isRequestedBaseToken(OAuth2Token $stored, ?OAuth2Token $requestedToken): bool
    {
        if ($requestedToken === null) {
            return false;
        }

        return $stored->accessToken === $requestedToken->accessToken
            && $stored->refreshToken === $requestedToken->refreshToken;
    }

    /**
     * @param list<string>|null $scopes
     */
    private function resolveStoredRefreshResult(
        OAuth2Token $stored,
        ?array $scopes,
        string $cacheKey,
    ): OAuth2Token {
        if ($this->tokenMatchesRequestedScopes($stored, $scopes)) {
            $this->rememberRefreshResult($cacheKey, $stored);

            return $stored;
        }

        $storedRefresh = $stored->refreshToken;

        if ($storedRefresh === null || $storedRefresh === '') {
            throw new OAuth2ClientException('Stored token does not contain a refresh token for requested scopes');
        }

        return $this->refreshToken($stored, $scopes);
    }

    /**
     * @param array<string, mixed> $formParams
     * @param list<string> $fallbackScopes
     */
    private function requestToken(array $formParams, array $fallbackScopes): OAuth2Token
    {
        $request = $this->buildClientRequest($this->options->tokenEndpoint, $formParams);
        $response = $this->send($request);
        $data = $this->parseJsonResponse($response, 'Token request failed');

        try {
            $token = OAuth2Token::fromResponse($data, $this->now(), $fallbackScopes);
        } catch (OAuth2ClientException $error) {
            throw new TokenRequestException(
                $error->getMessage(),
                null,
                null,
                $response->getStatusCode(),
                $error,
            );
        }

        return $token;
    }

    /**
     * @param array<string, mixed> $formParams
     */
    private function buildClientRequest(string $endpoint, array $formParams): RequestInterface
    {
        $params = $this->normalizeParams($formParams);
        $method = $this->options->tokenEndpointAuthMethod;

        if ($method === OAuth2ClientOptions::AUTH_CLIENT_SECRET_POST) {
            $params['client_id'] = $this->options->clientId;
            $params['client_secret'] = $this->options->clientSecret ?? '';
        } elseif ($method !== OAuth2ClientOptions::AUTH_CLIENT_SECRET_BASIC) {
            $params['client_id'] = $this->options->clientId;
        }

        $body = http_build_query($params, '', '&', PHP_QUERY_RFC3986);

        $request = new Request('POST', $endpoint, $this->baseHeaders, $body);

        if ($this->dpopProofBuilder !== null) {
            $request = $request->withHeader('DPoP', $this->dpopProofBuilder->build('POST', $endpoint, now: $this->now()));
        }

        return $request;
    }

    private function withAccessToken(RequestInterface $request, OAuth2Token $token): RequestInterface
    {
        if (strcasecmp($token->tokenType, 'DPoP') === 0) {
            $builder = $this->dpopProofBuilder;

            if ($builder === null) {
                throw new InvalidConfigurationException('DPoP key is required for a DPoP-bound access token');
            }

            $proof = $builder->build(
                $request->getMethod(),
                (string) $request->getUri(),
                accessToken: $token->accessToken,
                now: $this->now(),
            );

            return $request
                ->withHeader('Authorization', 'DPoP ' . $token->accessToken)
                ->withHeader('DPoP', $proof);
        }

        return $request->withHeader('Authorization', 'Bearer ' . $token->accessToken);
    }

    /**
     * @param array<string, string> $query
     */
    private static function appendQuery(string $uri, array $query): string
    {
        if ($query === []) {
            return $uri;
        }

        $fragment = '';
        $position = strpos($uri, '#');

        if ($position !== false) {
            $fragment = substr($uri, $position);
            $uri = substr($uri, 0, $position);
        }

        $encoded = http_build_query($query, '', '&', PHP_QUERY_RFC3986);

        if (!str_contains($uri, '?')) {
            $separator = '?';
        } elseif (str_ends_with($uri, '?') || str_ends_with($uri, '&')) {
            $separator = '';
        } else {
            $separator = '&';
        }

        return $uri . $separator . $encoded . $fragment;
    }

    /**
     * @return array<string, mixed>
     */
    private function parseJsonResponse(ResponseInterface $response, string $context): array
    {
        $status = $response->getStatusCode();
        $body = (string) $response->getBody();
        $decoded = $this->tryDecodeJsonObject($body);

        if ($status < 200 || $status >= 300) {
            $this->throwForDecodedError($status, $body, $decoded, $context);
        }

        if ($decoded === null) {
            throw new TokenRequestException(
                $context . ': invalid JSON response',
                null,
                null,
                $status,
            );
        }

        $error = $decoded['error'] ?? null;
        if (is_string($error) && $error !== '') {
            $description = $decoded['error_description'] ?? null;
            $description = is_string($description) ? $description : null;

            throw new TokenRequestException(
                $context . ': ' . $error . ($description !== null ? ' (' . $description . ')' : ''),
                $error,
                $description,
                $status,
            );
        }

        return $decoded;
    }

    private function throwForErrorResponse(ResponseInterface $response, string $context): never
    {
        $status = $response->getStatusCode();
        $body = (string) $response->getBody();
        $decoded = $this->tryDecodeJsonObject($body);

        $this->throwForDecodedError($status, $body, $decoded, $context);
    }

    /**
     * @param array<string, mixed>|null $decoded
     */
    private function throwForDecodedError(int $status, string $body, ?array $decoded, string $context): never
    {
        $error = $decoded['error'] ?? null;
        $error = is_string($error) && $error !== '' ? $error : null;
        $description = $decoded['error_description'] ?? null;
        $description = is_string($description) ? $description : null;

        if ($status >= 500) {
            $message = $context . ': server returned HTTP ' . $status;
            if ($error !== null) {
                $message .= ' ' . $error;
                if ($description !== null) {
                    $message .= ' (' . $description . ')';
                }
            } else {
                $snippet = $this->truncateBody($body);
                if ($snippet !== '') {
                    $message .= ' response: ' . $snippet;
                }
            }

            throw new OAuth2ServerErrorException($message, $status, $error, $description);
        }

        if ($error !== null) {
            $message = $context . ': ' . $error . ($description !== null ? ' (' . $description . ')' : '');
            throw new TokenRequestException($message, $error, $description, $status);
        }

        $snippet = $this->truncateBody($body);
        $message = $context . ': unexpected HTTP ' . $status;
        if ($snippet !== '') {
            $message .= ' response: ' . $snippet;
        }

        throw new OAuth2ServerErrorException($message, $status);
    }

    private function truncateBody(string $body): string
    {
        $snippet = trim($body);
        if (strlen($snippet) > 512) {
            return substr($snippet, 0, 512);
        }

        return $snippet;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function tryDecodeJsonObject(string $body): ?array
    {
        try {
            $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (!is_array($decoded)) {
            return null;
        }

        foreach ($decoded as $key => $_) {
            if (!is_string($key)) {
                return null;
            }
        }

        return $decoded;
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function mergeExtraParams(array $params, array $extra): array
    {
        if ($extra === []) {
            return $params;
        }

        foreach ($extra as $name => $value) {
            if ($name === '') {
                throw new InvalidConfigurationException('Extra parameter name must be a non-empty string');
            }

            if (array_key_exists($name, $params)) {
                continue;
            }

            $params[$name] = $value;
        }

        return $params;
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, string>
     */
    private function normalizeParams(array $params): array
    {
        $result = [];
        $changed = false;

        foreach ($params as $name => $value) {
            if ($name === '') {
                throw new InvalidConfigurationException('Parameter name must be a non-empty string');
            }

            if (is_string($value)) {
                $result[$name] = $value;

                continue;
            }

            if ($value === null) {
                $changed = true;

                continue;
            }

            if (is_int($value) || is_float($value)) {
                $result[$name] = (string) $value;
                $changed = true;
            } elseif (is_bool($value)) {
                $result[$name] = $value ? 'true' : 'false';
                $changed = true;
            } else {
                throw new InvalidConfigurationException('Parameter ' . $name . ' must be scalar or null');
            }
        }

        if (!$changed) {
            /** @var array<string, string> $result */
            return $result;
        }

        return $result;
    }

    /**
     * @param array<mixed>|null $scopes
     */
    private function validateScopes(?array $scopes): void
    {
        if ($scopes === null) {
            return;
        }

        foreach ($scopes as $scope) {
            if (!is_string($scope) || trim($scope) === '') {
                throw new InvalidConfigurationException('Scopes must be non-empty strings');
            }
        }
    }

    private function now(): int
    {
        if ($this->clock === null) {
            return time();
        }

        return ($this->clock)();
    }
}
