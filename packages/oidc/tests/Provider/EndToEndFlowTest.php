<?php

declare(strict_types=1);

namespace Renesans\Oidc\Tests\Provider;

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Renesans\Http\Message\ServerRequest;
use Renesans\Jwt\Algorithm;
use Renesans\OAuth2\Server\Authorization\AuthorizationEndpoint;
use Renesans\OAuth2\Server\Authorization\AuthorizationRequest;
use Renesans\OAuth2\Server\Authorization\AuthorizationRequestResult;
use Renesans\OAuth2\Server\Endpoint\TokenEndpoint;
use Renesans\OAuth2\Server\Model\Client;
use Renesans\OAuth2\Server\OAuth2Server;
use Renesans\OAuth2\Server\ServerOptions;
use Renesans\OAuth2\Server\Store\InMemoryAccessTokenStore;
use Renesans\OAuth2\Server\Store\InMemoryAuthorizationCodeStore;
use Renesans\OAuth2\Server\Store\InMemoryClientStore;
use Renesans\OAuth2\Server\Store\InMemoryRefreshTokenStore;
use Renesans\Oidc\Client\OidcClient;
use Renesans\Oidc\Client\OidcOptions;
use Renesans\Oidc\Exception\InvalidStateException;
use Renesans\Oidc\Provider\DiscoveryHandler;
use Renesans\Oidc\Provider\InMemoryUserInfoProvider;
use Renesans\Oidc\Provider\JwksHandler;
use Renesans\Oidc\Provider\OidcProvider;
use Renesans\Oidc\Provider\OidcProviderOptions;
use Renesans\Oidc\Provider\UserInfoHandler;
use Renesans\Oidc\Tests\Support\FakeHttpClient;
use Renesans\Oidc\Tests\Support\OidcTestCase;

final class EndToEndFlowTest extends OidcTestCase
{
    /**
     * @return array<string, mixed>
     */
    private function createEnvironment(): array
    {
        $key = $this->rsaKey('rsa-1');
        $userInfoProvider = new InMemoryUserInfoProvider([
            'user-1' => ['name' => 'Alice', 'email' => 'alice@example.com'],
        ]);
        $providerOptions = new OidcProviderOptions(
            issuer: 'https://op.example.com',
            idTokenManager: $this->jwtManager($key),
            userInfoProvider: $userInfoProvider,
            jwksKeys: $key,
            signingAlgorithm: 'RS256',
            clock: $this->clock(),
        );
        $oauth2Options = new ServerOptions(
            issuer: 'https://op.example.com',
            allowedScopes: ['openid', 'profile', 'email'],
            clock: $this->clock(),
            idTokenProvider: (new OidcProvider($providerOptions))->idTokenProvider(),
        );
        $provider = new OidcProvider($providerOptions, $oauth2Options);
        $clients = new InMemoryClientStore();
        $clients->addClient(Client::confidential(
            'web-app',
            'app-secret',
            ['https://client.example/callback'],
            ['openid', 'profile', 'email'],
            ['authorization_code', 'refresh_token'],
            'Web App',
        ));
        $clients->addClient(Client::public(
            'spa',
            ['https://spa.example/callback'],
            ['openid', 'profile'],
            ['authorization_code', 'refresh_token'],
            'SPA',
        ));
        $codes = new InMemoryAuthorizationCodeStore($this->clock());
        $accessTokens = new InMemoryAccessTokenStore($this->clock());
        $refreshTokens = new InMemoryRefreshTokenStore($this->clock());
        $server = new OAuth2Server($clients, $codes, $accessTokens, $refreshTokens, $oauth2Options);
        $authorizationEndpoint = $server->authorizationEndpointWithDecision(
            fn (AuthorizationRequest $request): AuthorizationRequestResult => AuthorizationRequestResult::approve('user-1', null, $this->now - 15),
        );

        return [
            'key' => $key,
            'providerOptions' => $providerOptions,
            'provider' => $provider,
            'server' => $server,
            'clients' => $clients,
            'codes' => $codes,
            'accessTokens' => $accessTokens,
            'refreshTokens' => $refreshTokens,
            'oauth2Options' => $oauth2Options,
            'authorizationEndpoint' => $authorizationEndpoint,
            'tokenEndpoint' => $server->tokenEndpoint(),
            'discoveryHandler' => $provider->discoveryHandler(),
            'jwksHandler' => $provider->jwksHandler(),
            'userInfoHandler' => $provider->userInfoHandler($accessTokens, $oauth2Options),
        ];
    }

    /**
     * @param array<string, mixed> $environment
     */
    private function routeOidc(FakeHttpClient $http, array $environment): void
    {
        $discoveryHandler = $environment['discoveryHandler'];
        $jwksHandler = $environment['jwksHandler'];
        $tokenEndpoint = $environment['tokenEndpoint'];
        $userInfoHandler = $environment['userInfoHandler'];
        self::assertInstanceOf(DiscoveryHandler::class, $discoveryHandler);
        self::assertInstanceOf(JwksHandler::class, $jwksHandler);
        self::assertInstanceOf(TokenEndpoint::class, $tokenEndpoint);
        self::assertInstanceOf(UserInfoHandler::class, $userInfoHandler);

        $http->route(function (RequestInterface $request) use ($discoveryHandler, $jwksHandler, $tokenEndpoint, $userInfoHandler): ResponseInterface {
            $uri = (string) $request->getUri();
            $path = parse_url($uri, PHP_URL_PATH);
            $path = is_string($path) ? $path : '/';
            $method = strtoupper($request->getMethod());
            $headers = $request->getHeaders();

            if ($method === 'GET' && $path === '/.well-known/openid-configuration') {
                return $discoveryHandler->handle(new ServerRequest('GET', $uri, $headers));
            }

            if ($method === 'GET' && $path === '/.well-known/jwks.json') {
                return $jwksHandler->handle(new ServerRequest('GET', $uri, $headers));
            }

            if ($method === 'POST' && $path === '/token') {
                return $tokenEndpoint->handle(new ServerRequest('POST', $uri, $headers, (string) $request->getBody()));
            }

            if ($method === 'GET' && $path === '/userinfo') {
                return $userInfoHandler->handle(new ServerRequest('GET', $uri, $headers));
            }

            return $this->jsonResponse(['error' => 'not_found'], 404);
        });
    }

    #[Test]
    public function fullConfidentialClientAuthorizationCodeFlowWithRefreshAndUserInfo(): void
    {
        $env = $this->createEnvironment();
        $http = new FakeHttpClient();
        $this->routeOidc($http, $env);
        $client = new OidcClient(new OidcOptions(
            issuer: 'https://op.example.com',
            clientId: 'web-app',
            clientSecret: 'app-secret',
            redirectUri: 'https://client.example/callback',
            scopes: ['openid', 'profile', 'email'],
            postLogoutRedirectUri: 'https://client.example/logout',
            clock: $this->clock(),
        ), $http);

        $authRequest = $client->createAuthorizationUrl(state: 'state-123');
        self::assertStringStartsWith('https://op.example.com/authorize?', $authRequest->url);
        $authParams = FakeHttpClient::queryParams($authRequest->url);
        self::assertSame('code', $authParams['response_type']);
        self::assertSame('web-app', $authParams['client_id']);
        self::assertSame('https://client.example/callback', $authParams['redirect_uri']);
        self::assertSame('openid profile email', $authParams['scope']);
        self::assertSame('state-123', $authParams['state']);
        self::assertSame($authRequest->nonce, $authParams['nonce']);
        self::assertSame('S256', $authParams['code_challenge_method']);
        self::assertSame($authRequest->codeChallenge, $authParams['code_challenge']);

        $authorizationEndpoint = $env['authorizationEndpoint'];
        self::assertInstanceOf(AuthorizationEndpoint::class, $authorizationEndpoint);
        $authResponse = $authorizationEndpoint->handle(new ServerRequest('GET', $authRequest->url));
        self::assertSame(302, $authResponse->getStatusCode());
        $location = $authResponse->getHeaderLine('Location');
        self::assertStringStartsWith('https://client.example/callback?', $location);
        $query = [];
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        self::assertIsString($query['code']);
        self::assertSame('state-123', $query['state']);

        $result = $client->exchangeAuthorizationCode($query['code'], $query['state']);
        $token = $result->token;
        self::assertSame('user-1', $result->subject());
        self::assertSame('https://op.example.com', $token->claims->getIssuer());
        self::assertSame(['web-app'], $token->claims->getAudience());
        self::assertSame($authRequest->nonce, $token->claims->getNonce());
        self::assertSame($this->now - 15, $token->claims->get('auth_time'));
        self::assertSame($this->now, $token->claims->getIssuedAt());
        self::assertSame($this->now + 3600, $token->claims->getExpiration());
        self::assertSame($this->leftHalfHash(Algorithm::RS256, $token->accessToken), $token->claims->get('at_hash'));
        self::assertSame($this->leftHalfHash(Algorithm::RS256, $query['code']), $token->claims->get('c_hash'));
        self::assertSame(['openid', 'profile', 'email'], $token->scopes);
        self::assertTrue($token->hasRefreshToken());
        self::assertNotSame($token->accessToken, $token->refreshToken);

        try {
            $client->exchangeAuthorizationCode('replay-code', 'state-123');
            self::fail('Expected replayed state rejection');
        } catch (InvalidStateException) {
            self::addToAssertionCount(1);
        }

        $userinfo = $client->fetchUserInfo($token);
        self::assertSame('user-1', $userinfo['sub']);
        self::assertSame('Alice', $userinfo['name']);
        self::assertSame('alice@example.com', $userinfo['email']);

        $originalAuthTime = $this->now - 15;
        $this->now += 10;
        $refreshed = $client->refreshToken($token);
        self::assertNotSame($token->accessToken, $refreshed->accessToken);
        self::assertNotSame($token->refreshToken, $refreshed->refreshToken);
        self::assertSame('user-1', $refreshed->claims->getSubject());
        self::assertSame('https://op.example.com', $refreshed->claims->getIssuer());
        self::assertSame(['web-app'], $refreshed->claims->getAudience());
        self::assertSame($this->now, $refreshed->claims->getIssuedAt());
        self::assertNull($refreshed->claims->getNonce());
        self::assertSame($originalAuthTime, $refreshed->claims->get('auth_time'));
        self::assertSame(
            $this->leftHalfHash(Algorithm::RS256, $refreshed->accessToken),
            $refreshed->claims->get('at_hash'),
        );

        $refreshedUserinfo = $client->fetchUserInfo($refreshed);
        self::assertSame('user-1', $refreshedUserinfo['sub']);

        $endSessionUrl = $client->buildEndSessionUrl($result->idToken(), null, 'logout-state');
        self::assertNotNull($endSessionUrl);
        self::assertStringStartsWith('https://op.example.com/logout?', $endSessionUrl);
        $logoutParams = FakeHttpClient::queryParams($endSessionUrl);
        self::assertSame($result->idToken(), $logoutParams['id_token_hint']);
        self::assertSame('https://client.example/logout', $logoutParams['post_logout_redirect_uri']);
        self::assertSame('logout-state', $logoutParams['state']);

        $discoveryRequests = array_filter(
            $http->requests(),
            static fn (RequestInterface $request): bool => str_ends_with((string) $request->getUri(), '/.well-known/openid-configuration'),
        );
        self::assertCount(1, $discoveryRequests);
    }

    #[Test]
    public function fullPublicClientFlowWithPkceAndRefresh(): void
    {
        $env = $this->createEnvironment();
        $http = new FakeHttpClient();
        $this->routeOidc($http, $env);
        $client = new OidcClient(new OidcOptions(
            issuer: 'https://op.example.com',
            clientId: 'spa',
            clientSecret: null,
            redirectUri: 'https://spa.example/callback',
            scopes: ['openid', 'profile'],
            usePkce: true,
            clock: $this->clock(),
        ), $http);

        $authRequest = $client->createAuthorizationUrl(state: 'spa-state', nonce: 'spa-nonce');
        self::assertNotNull($authRequest->codeVerifier);
        self::assertNotNull($authRequest->codeChallenge);
        $authParams = FakeHttpClient::queryParams($authRequest->url);
        self::assertSame('spa', $authParams['client_id']);
        self::assertSame('S256', $authParams['code_challenge_method']);
        self::assertSame($authRequest->codeChallenge, $authParams['code_challenge']);
        self::assertSame('spa-nonce', $authParams['nonce']);

        $authorizationEndpoint = $env['authorizationEndpoint'];
        self::assertInstanceOf(AuthorizationEndpoint::class, $authorizationEndpoint);
        $authResponse = $authorizationEndpoint->handle(new ServerRequest('GET', $authRequest->url));
        self::assertSame(302, $authResponse->getStatusCode());
        $query = [];
        parse_str((string) parse_url($authResponse->getHeaderLine('Location'), PHP_URL_QUERY), $query);
        self::assertIsString($query['code']);
        self::assertSame('spa-state', $query['state']);

        $result = $client->exchangeAuthorizationCode($query['code'], $query['state']);
        self::assertSame('user-1', $result->subject());
        self::assertSame('spa-nonce', $result->claims->getNonce());
        self::assertSame(['spa'], $result->claims->getAudience());
        self::assertSame(['openid', 'profile'], $result->token->scopes);
        self::assertTrue($result->token->hasRefreshToken());

        $userinfo = $client->fetchUserInfo($result->token);
        self::assertSame('user-1', $userinfo['sub']);

        $refreshed = $client->refreshToken($result->token);
        self::assertSame('user-1', $refreshed->claims->getSubject());
        self::assertSame(['spa'], $refreshed->claims->getAudience());
        self::assertNotSame($result->token->accessToken, $refreshed->accessToken);
    }

    #[Test]
    public function providerFacadeBuildsOAuth2OptionsWithIdTokenHook(): void
    {
        $env = $this->createEnvironment();
        $provider = $env['provider'];
        self::assertInstanceOf(OidcProvider::class, $provider);
        $baseOptions = new ServerOptions(issuer: 'https://op.example.com', clock: $this->clock());
        $withHook = $provider->oauth2OptionsWithIdToken($baseOptions);

        self::assertNull($baseOptions->idTokenProvider);
        self::assertNotNull($withHook->idTokenProvider);
        self::assertInstanceOf(\Renesans\Oidc\Provider\OidcIdTokenProvider::class, $withHook->idTokenProvider);
        self::assertSame($env['oauth2Options']->issuer, $withHook->issuer);
    }
}
