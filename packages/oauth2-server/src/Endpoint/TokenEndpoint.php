<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Endpoint;

use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Renesans\OAuth2\Server\Device\DeviceAuthorizationService;
use Renesans\OAuth2\Server\Dpop\DpopException;
use Renesans\OAuth2\Server\Dpop\DpopProofVerifier;
use Renesans\OAuth2\Server\Dpop\DpopReplayStoreInterface;
use Renesans\OAuth2\Server\Dpop\InMemoryDpopReplayStore;
use Renesans\OAuth2\Server\Exception\InvalidClientException;
use Renesans\OAuth2\Server\Exception\InvalidGrantException;
use Renesans\OAuth2\Server\Exception\InvalidRequestException;
use Renesans\OAuth2\Server\Exception\InvalidScopeException;
use Renesans\OAuth2\Server\Exception\OAuth2Exception;
use Renesans\OAuth2\Server\Exception\UnauthorizedClientException;
use Renesans\OAuth2\Server\Exception\UnsupportedGrantTypeException;
use Renesans\OAuth2\Server\Model\Client;
use Renesans\OAuth2\Server\Model\DeviceAuthorization;
use Renesans\OAuth2\Server\Model\ScopeSet;
use Renesans\OAuth2\Server\Security\ClientAuthenticator;
use Renesans\OAuth2\Server\Security\Pkce;
use Renesans\OAuth2\Server\Security\TokenGenerator;
use Renesans\OAuth2\Server\ServerOptions;
use Renesans\OAuth2\Server\Store\AccessTokenStoreInterface;
use Renesans\OAuth2\Server\Store\AuthorizationCodeStoreInterface;
use Renesans\OAuth2\Server\Store\ClientStoreInterface;
use Renesans\OAuth2\Server\Store\DeviceCodeStoreInterface;
use Renesans\OAuth2\Server\Store\FamilyRevokedException;
use Renesans\OAuth2\Server\Store\RefreshTokenStoreInterface;
use Renesans\OAuth2\Server\Support\FormParser;
use Renesans\OAuth2\Server\Support\ResponseFactory;
use Renesans\OAuth2\Server\Token\IssuedAccessToken;
use Renesans\OAuth2\Server\Token\IssuedRefreshToken;
use Renesans\OAuth2\Server\Token\TokenService;

final class TokenEndpoint implements RequestHandlerInterface
{
    private readonly ClientAuthenticator $authenticator;

    private readonly TokenService $tokens;

    private readonly ServerOptions $options;

    private readonly ?ScopeSet $allowedScopes;

    private readonly DpopProofVerifier $dpopVerifier;

    private ?DeviceAuthorizationService $deviceService = null;

    public function __construct(
        ClientStoreInterface $clients,
        private readonly AuthorizationCodeStoreInterface $codes,
        AccessTokenStoreInterface $accessTokens,
        private readonly RefreshTokenStoreInterface $refreshTokens,
        ?ServerOptions $options = null,
        private readonly ?DeviceCodeStoreInterface $deviceCodes = null,
        ?DpopReplayStoreInterface $dpopReplay = null,
    ) {
        $this->options = $options ?? new ServerOptions();
        $this->allowedScopes = $this->options->allowedScopes !== null
            ? ScopeSet::fromArray($this->options->allowedScopes)
            : null;
        $this->authenticator = new ClientAuthenticator($clients, $this->options->clientSecretPepper);
        $this->tokens = new TokenService($accessTokens, $refreshTokens, $this->options);
        $replay = $dpopReplay ?? new InMemoryDpopReplayStore(fn (): int => $this->options->now());
        $this->dpopVerifier = new DpopProofVerifier(
            $replay,
            fn (): int => $this->options->now(),
            $this->options->dpopProofLifetime,
        );
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $params = FormParser::parseBody($request);
            $client = $this->authenticator->authenticate($request, $params);
            $dpopProof = $this->dpopVerifier->verifyRequest($request);
            $dpopJkt = $dpopProof?->jkt;
            $grantType = $params['grant_type'] ?? '';

            if ($grantType === '') {
                throw new InvalidRequestException('Missing grant_type');
            }

            return match ($grantType) {
                'authorization_code' => $this->handleAuthorizationCode($client, $params, $dpopJkt),
                'refresh_token' => $this->handleRefreshToken($client, $params, $dpopJkt),
                'client_credentials' => $this->handleClientCredentials($client, $params, $dpopJkt),
                DeviceAuthorization::GRANT_TYPE => $this->handleDeviceCode($client, $params, $dpopJkt),
                default => throw new UnsupportedGrantTypeException('Unsupported grant_type'),
            };
        } catch (OAuth2Exception $exception) {
            return ResponseFactory::oauthError($exception);
        }
    }

    /**
     * @param array<string, string> $params
     */
    private function handleAuthorizationCode(Client $client, array $params, ?string $dpopJkt): ResponseInterface
    {
        if (!$client->supportsGrant('authorization_code')) {
            throw new UnauthorizedClientException();
        }

        $rawCode = $params['code'] ?? '';

        if ($rawCode === '') {
            throw new InvalidRequestException('Missing code');
        }

        $redirectUri = $params['redirect_uri'] ?? '';

        if ($redirectUri === '') {
            throw new InvalidRequestException('Missing redirect_uri');
        }

        $codeHash = TokenGenerator::hash($rawCode);
        $code = $this->codes->find($codeHash);

        if ($code === null) {
            throw new InvalidGrantException('Invalid authorization code');
        }

        if ($code->isUsed()) {
            $this->tokens->revokeFamily($codeHash);

            throw new InvalidGrantException('Authorization code has already been used');
        }

        if ($code->isExpired($this->options->now())) {
            $this->codes->delete($codeHash);

            throw new InvalidGrantException('Authorization code has expired');
        }

        if ($code->clientId !== $client->clientId) {
            throw new InvalidGrantException('Authorization code was issued to another client');
        }

        if ($code->redirectUri !== $redirectUri) {
            throw new InvalidGrantException('Redirect URI does not match');
        }

        if ($code->dpopJkt !== null) {
            if ($dpopJkt === null || !hash_equals($code->dpopJkt, $dpopJkt)) {
                throw new DpopException('DPoP proof key does not match the authorization request binding');
            }
        }

        if ($code->codeChallenge === null) {
            if ($client->isPublic()) {
                throw new InvalidGrantException('PKCE is required for public clients');
            }
        } else {
            $verifier = $params['code_verifier'] ?? '';

            if ($verifier === '') {
                throw new InvalidGrantException('Missing code_verifier');
            }

            $method = $code->codeChallengeMethod ?? Pkce::METHOD_PLAIN;

            if (!Pkce::verify($verifier, $code->codeChallenge, $method)) {
                throw new InvalidGrantException('Invalid code_verifier');
            }
        }

        $consumed = $this->codes->consume($codeHash);

        if ($consumed === null) {
            $this->tokens->revokeFamily($codeHash);

            throw new InvalidGrantException('Invalid authorization code');
        }

        $issuedRefresh = null;

        if ($client->supportsGrant('refresh_token')) {
            $issuedRefresh = $this->tokens->issueRefreshToken(
                $client->clientId,
                $consumed->userId,
                $consumed->scopes,
                familyId: $codeHash,
                dpopJkt: $dpopJkt,
                authTime: $consumed->authTime,
            );
        }

        $issuedAccess = $this->tokens->issueAccessToken(
            $client->clientId,
            $consumed->userId,
            $consumed->scopes,
            $codeHash,
            $dpopJkt,
        );

        $idToken = $this->tokens->issueIdTokenForAuthorizationCode(
            $consumed,
            $issuedAccess->value,
            ['dpopJkt' => $dpopJkt, 'code' => $rawCode],
        );

        return $this->tokenResponse($issuedAccess, $consumed->scopes, $issuedRefresh, $idToken);
    }

    /**
     * @param array<string, string> $params
     */
    private function handleRefreshToken(Client $client, array $params, ?string $dpopJkt): ResponseInterface
    {
        if (!$client->supportsGrant('refresh_token')) {
            throw new UnauthorizedClientException();
        }

        $rawToken = $params['refresh_token'] ?? '';

        if ($rawToken === '') {
            throw new InvalidRequestException('Missing refresh_token');
        }

        $token = $this->refreshTokens->findByToken($rawToken);

        if ($token === null) {
            throw new InvalidGrantException('Invalid refresh token');
        }

        if ($token->isRevoked()) {
            $this->tokens->revokeFamily($token->familyId);

            throw new InvalidGrantException('Refresh token has been revoked');
        }

        if ($token->isExpired($this->options->now())) {
            throw new InvalidGrantException('Refresh token has expired');
        }

        if ($token->clientId !== $client->clientId) {
            throw new InvalidGrantException('Refresh token was issued to another client');
        }

        if ($token->dpopJkt !== null) {
            if ($dpopJkt === null || !hash_equals($token->dpopJkt, $dpopJkt)) {
                throw new DpopException('DPoP proof key does not match the refresh token binding');
            }
        }

        $scopes = $token->scopes;

        if (array_key_exists('scope', $params)) {
            $scopes = $this->parseScope($params['scope'], $client, $token->scopes);
        }

        if ($this->options->enableRefreshRotation) {
            $consumed = $this->refreshTokens->consumeByHash($token->tokenHash);

            if ($consumed === null) {
                $this->tokens->revokeFamily($token->familyId);

                throw new InvalidGrantException('Refresh token has been revoked');
            }
        }

        $boundJkt = $dpopJkt ?? $token->dpopJkt;

        try {
            $issuedRefresh = $this->tokens->issueRefreshToken(
                $client->clientId,
                $token->userId,
                $scopes,
                $token->familyId,
                $token->tokenHash,
                $boundJkt,
                $token->authTime ?? $token->createdAt,
            );

            $issuedAccess = $this->tokens->issueAccessToken(
                $client->clientId,
                $token->userId,
                $scopes,
                $token->familyId,
                $boundJkt,
            );
        } catch (FamilyRevokedException) {
            $this->tokens->revokeFamily($token->familyId);

            throw new InvalidGrantException('Refresh token family has been revoked');
        }

        $idToken = $this->tokens->issueIdTokenForRefresh($token, $issuedAccess->value, ['dpopJkt' => $boundJkt]);

        return $this->tokenResponse($issuedAccess, $scopes, $issuedRefresh, $idToken);
    }

    /**
     * @param array<string, string> $params
     */
    private function handleClientCredentials(Client $client, array $params, ?string $dpopJkt): ResponseInterface
    {
        if ($client->isPublic()) {
            throw new InvalidClientException('Client authentication is required for client_credentials');
        }

        if (!$client->supportsGrant('client_credentials')) {
            throw new UnauthorizedClientException();
        }

        $allowed = $this->clientScopes($client);
        $scopes = array_key_exists('scope', $params)
            ? $this->parseScope($params['scope'], $client, $allowed)
            : $this->defaultScopes($allowed);

        $issuedAccess = $this->tokens->issueAccessToken($client->clientId, null, $scopes, null, $dpopJkt);

        return $this->tokenResponse($issuedAccess, $scopes);
    }

    /**
     * @param array<string, string> $params
     */
    private function handleDeviceCode(Client $client, array $params, ?string $dpopJkt): ResponseInterface
    {
        if ($this->deviceCodes === null) {
            throw new UnsupportedGrantTypeException('Device authorization grant is not configured');
        }

        if (!$client->supportsGrant(DeviceAuthorization::GRANT_TYPE)) {
            throw new UnauthorizedClientException();
        }

        $rawDeviceCode = $params['device_code'] ?? '';

        if ($rawDeviceCode === '') {
            throw new InvalidRequestException('Missing device_code');
        }

        $service = $this->deviceService ??= new DeviceAuthorizationService($this->deviceCodes, $this->options);
        $authorization = $service->poll($client, $rawDeviceCode);
        $consumed = $service->consumeApproved($authorization);
        $userId = $consumed->userId();

        if ($userId === null || $userId === '') {
            throw new InvalidGrantException('Device authorization has no approved user');
        }

        $scopes = $consumed->approvedScopes();
        $issuedRefresh = null;

        if ($client->supportsGrant('refresh_token')) {
            $issuedRefresh = $this->tokens->issueRefreshToken(
                $client->clientId,
                $userId,
                $scopes,
                dpopJkt: $dpopJkt,
                authTime: $this->options->now(),
            );
        }

        $issuedAccess = $this->tokens->issueAccessToken(
            $client->clientId,
            $userId,
            $scopes,
            $issuedRefresh?->token->familyId,
            $dpopJkt,
        );

        return $this->tokenResponse($issuedAccess, $scopes, $issuedRefresh);
    }

    private function parseScope(string $rawScope, Client $client, ?ScopeSet $maximum = null): ScopeSet
    {
        try {
            $requested = ScopeSet::fromString($rawScope);
        } catch (InvalidArgumentException) {
            throw new InvalidScopeException('Invalid scope value');
        }

        $allowed = $this->clientScopes($client);

        if (!$requested->isSubsetOf($allowed)) {
            throw new InvalidScopeException('Requested scope exceeds client allowed scope');
        }

        if ($maximum !== null && !$requested->isSubsetOf($maximum)) {
            throw new InvalidScopeException('Requested scope exceeds originally granted scope');
        }

        return $requested;
    }

    private function defaultScopes(ScopeSet $allowed): ScopeSet
    {
        if ($this->options->defaultScopes === []) {
            return new ScopeSet();
        }

        return ScopeSet::fromArray($this->options->defaultScopes)->intersect($allowed);
    }

    private function clientScopes(Client $client): ScopeSet
    {
        $allowed = $client->scopeSet();

        if ($this->allowedScopes !== null) {
            $allowed = $allowed->intersect($this->allowedScopes);
        }

        return $allowed;
    }

    private function tokenResponse(
        IssuedAccessToken $access,
        ScopeSet $scopes,
        ?IssuedRefreshToken $refresh = null,
        ?string $idToken = null,
    ): ResponseInterface {
        $data = [
            'access_token' => $access->value,
            'token_type' => $access->tokenType,
            'expires_in' => $access->expiresIn,
        ];

        if ($refresh !== null) {
            $data['refresh_token'] = $refresh->value;
        }

        if ($idToken !== null) {
            $data['id_token'] = $idToken;
        }

        $data['scope'] = $scopes->toString();

        return ResponseFactory::json($data);
    }
}
