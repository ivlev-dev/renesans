<?php

declare(strict_types=1);

namespace Renesans\Oidc\Tests\Provider;

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Renesans\Http\Message\ServerRequest;
use Renesans\Jwt\Algorithm;
use Renesans\Jwt\JwtManager;
use Renesans\Jwt\JwtOptions;
use Renesans\Jwt\Key\EcKey;
use Renesans\Jwt\Key\KeySet;
use Renesans\OAuth2\Client\DpopProofBuilder;
use Renesans\OAuth2\Client\PushedAuthorizationRequest;
use Renesans\OAuth2\Server\Authorization\AuthorizationEndpoint;
use Renesans\OAuth2\Server\Authorization\AuthorizationRequest;
use Renesans\OAuth2\Server\Authorization\AuthorizationRequestResult;
use Renesans\OAuth2\Server\Endpoint\PushedAuthorizationEndpoint;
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
use Renesans\Oidc\Provider\DiscoveryHandler;
use Renesans\Oidc\Provider\InMemoryUserInfoProvider;
use Renesans\Oidc\Provider\JwksHandler;
use Renesans\Oidc\Provider\OidcProvider;
use Renesans\Oidc\Provider\OidcProviderOptions;
use Renesans\Oidc\Provider\UserInfoHandler;
use Renesans\Oidc\Tests\Support\FakeHttpClient;
use Renesans\Oidc\Tests\Support\OidcTestCase;

final class AdvancedFlowsTest extends OidcTestCase
{
    private static ?string $ecPem = null;

    private function dpopEcKey(): EcKey
    {
        $pem = self::$ecPem;
        if ($pem === null) {
            $resource = openssl_pkey_new([
                'private_key_type' => OPENSSL_KEYTYPE_EC,
                'curve_name' => 'prime256v1',
            ]);
            self::assertNotFalse($resource);
            $pem = '';
            self::assertTrue(openssl_pkey_export($resource, $pem));
            self::$ecPem = $pem;
        }

        return new EcKey($pem);
    }

    /**
     * @return array<string, mixed>
     */
    private function createEnvironment(): array
    {
        $key = $this->rsaKey('rsa-1');
        $providerOptions = new OidcProviderOptions(
            issuer: 'https://op.example.com',
            idTokenManager: $this->jwtManager($key),
            userInfoProvider: new InMemoryUserInfoProvider([
                'user-1' => ['name' => 'Alice', 'email' => 'alice@example.com'],
            ]),
            jwksKeys: $key,
            signingAlgorithm: 'RS256',
            clock: $this->clock(),
        );
        $oauth2Options = new ServerOptions(
            issuer: 'https://op.example.com',
            allowedScopes: ['openid', 'profile', 'email'],
            clock: $this->clock(),
            idTokenProvider: (new OidcProvider($providerOptions))->idTokenProvider(),
            authorizationResponseJwtManager: $this->jwtManager($key),
            authorizationResponseSigningAlgorithm: 'RS256',
            authorizationResponseTtl: 600,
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
        $codes = new InMemoryAuthorizationCodeStore($this->clock());
        $accessTokens = new InMemoryAccessTokenStore($this->clock());
        $refreshTokens = new InMemoryRefreshTokenStore($this->clock());
        $server = new OAuth2Server($clients, $codes, $accessTokens, $refreshTokens, $oauth2Options);
        $authorizationEndpoint = $server->authorizationEndpointWithDecision(
            fn (AuthorizationRequest $request): AuthorizationRequestResult => AuthorizationRequestResult::approve('user-1', null, $this->now - 5),
        );

        return [
            'key' => $key,
            'provider' => $provider,
            'server' => $server,
            'authorizationEndpoint' => $authorizationEndpoint,
            'tokenEndpoint' => $server->tokenEndpoint(),
            'pushedEndpoint' => $server->pushedAuthorizationEndpoint(),
            'discoveryHandler' => $provider->discoveryHandler(),
            'jwksHandler' => $provider->jwksHandler(),
            'userInfoHandler' => $provider->userInfoHandler($accessTokens, $oauth2Options),
        ];
    }

    /**
     * @param array<string, mixed> $environment
     */
    private function route(FakeHttpClient $http, array $environment): void
    {
        $discovery = $environment['discoveryHandler'];
        $jwks = $environment['jwksHandler'];
        $token = $environment['tokenEndpoint'];
        $userInfo = $environment['userInfoHandler'];
        $pushed = $environment['pushedEndpoint'];
        self::assertInstanceOf(DiscoveryHandler::class, $discovery);
        self::assertInstanceOf(JwksHandler::class, $jwks);
        self::assertInstanceOf(TokenEndpoint::class, $token);
        self::assertInstanceOf(UserInfoHandler::class, $userInfo);
        self::assertInstanceOf(PushedAuthorizationEndpoint::class, $pushed);

        $http->route(function (RequestInterface $request) use ($discovery, $jwks, $token, $userInfo, $pushed): ResponseInterface {
            $uri = (string) $request->getUri();
            $path = parse_url($uri, PHP_URL_PATH);
            $path = is_string($path) ? $path : '/';
            $method = strtoupper($request->getMethod());
            $headers = $request->getHeaders();

            if ($method === 'GET' && $path === '/.well-known/openid-configuration') {
                return $discovery->handle(new ServerRequest('GET', $uri, $headers));
            }

            if ($method === 'GET' && $path === '/.well-known/jwks.json') {
                return $jwks->handle(new ServerRequest('GET', $uri, $headers));
            }

            if ($method === 'POST' && $path === '/token') {
                return $token->handle(new ServerRequest('POST', $uri, $headers, (string) $request->getBody()));
            }

            if ($method === 'POST' && $path === '/par') {
                return $pushed->handle(new ServerRequest('POST', $uri, $headers, (string) $request->getBody()));
            }

            if ($method === 'GET' && $path === '/userinfo') {
                return $userInfo->handle(new ServerRequest('GET', $uri, $headers));
            }

            return $this->jsonResponse(['error' => 'not_found'], 404);
        });
    }

    #[Test]
    public function discoveryMetadataAdvertisesAdvancedFlowsAndProviderMetadataParsesIt(): void
    {
        $env = $this->createEnvironment();
        $http = new FakeHttpClient();
        $this->route($http, $env);
        $client = new OidcClient(new OidcOptions(
            issuer: 'https://op.example.com',
            clientId: 'web-app',
            clientSecret: 'app-secret',
            redirectUri: 'https://client.example/callback',
            clock: $this->clock(),
        ), $http);

        $metadata = $client->getDiscovery();
        self::assertSame('https://op.example.com/par', $metadata->pushedAuthorizationEndpoint);
        self::assertSame('https://op.example.com/device', $metadata->deviceAuthorizationEndpoint);
        self::assertContains('urn:ietf:params:oauth:grant-type:device_code', $metadata->grantTypesSupported);
        self::assertContains('query.jwt', $metadata->responseModesSupported);
        self::assertContains('form_post.jwt', $metadata->responseModesSupported);
        self::assertContains('jwt', $metadata->responseModesSupported);
        self::assertFalse($metadata->requestParameterSupported);
        self::assertFalse($metadata->requestUriParameterSupported);
        self::assertFalse($metadata->requirePushedAuthorizationRequests);
        self::assertSame(['RS256'], $metadata->authorizationSigningAlgValuesSupported);
        self::assertContains('ES256', $metadata->dpopSigningAlgValuesSupported);
        self::assertContains('EdDSA', $metadata->dpopSigningAlgValuesSupported);
        self::assertTrue($metadata->supportsResponseMode('query.jwt'));
        self::assertTrue($metadata->supportsGrantType('urn:ietf:params:oauth:grant-type:device_code'));
        $array = $metadata->toArray();
        self::assertSame('https://op.example.com/par', $array['pushed_authorization_request_endpoint']);
        self::assertFalse($array['request_parameter_supported']);
        self::assertContains('jwt', $array['response_modes_supported']);
    }

    #[Test]
    public function oidcClientWorksEndToEndWithPkceParDpopAndJarm(): void
    {
        $env = $this->createEnvironment();
        $http = new FakeHttpClient();
        $this->route($http, $env);
        $dpopKey = $this->dpopEcKey();
        $builder = new DpopProofBuilder($dpopKey);
        $client = new OidcClient(new OidcOptions(
            issuer: 'https://op.example.com',
            clientId: 'web-app',
            clientSecret: 'app-secret',
            redirectUri: 'https://client.example/callback',
            scopes: ['openid', 'profile', 'email'],
            clock: $this->clock(),
            dpopKey: $dpopKey,
        ), $http);

        $pushed = $client->createPushedAuthorizationRequest(state: 'par-state', nonce: 'par-nonce');
        self::assertInstanceOf(PushedAuthorizationRequest::class, $pushed);
        self::assertStringStartsWith('urn:ietf:params:oauth:request_uri:', $pushed->requestUri);
        self::assertNotNull($pushed->authorizationUrl);
        $parUrl = (string) $pushed->authorizationUrl;

        $parRequest = null;
        foreach ($http->requests() as $request) {
            if (str_ends_with((string) $request->getUri(), '/par')) {
                $parRequest = $request;
                break;
            }
        }
        self::assertNotNull($parRequest);
        $parForm = FakeHttpClient::formParams($parRequest);
        self::assertSame('code', $parForm['response_type'] ?? null);
        self::assertSame($builder->thumbprint(), $parForm['dpop_jkt'] ?? null);
        self::assertArrayNotHasKey('client_id', $parForm);

        $authorizationEndpoint = $env['authorizationEndpoint'];
        self::assertInstanceOf(AuthorizationEndpoint::class, $authorizationEndpoint);
        $authResponse = $authorizationEndpoint->handle(new ServerRequest('GET', $parUrl));
        self::assertSame(302, $authResponse->getStatusCode());
        $location = $authResponse->getHeaderLine('Location');
        $query = [];
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        self::assertSame('par-state', $query['state'] ?? null);
        self::assertIsString($query['code'] ?? null);

        $result = $client->exchangeAuthorizationCode($query['code'], $query['state']);
        self::assertSame('user-1', $result->subject());
        self::assertSame('DPoP', $result->token->tokenType);
        self::assertSame('par-nonce', $result->claims->getNonce());
        self::assertSame(['jkt' => $builder->thumbprint()], $result->claims->get('cnf'));
        self::assertTrue($result->token->hasRefreshToken());

        $tokenRequests = array_values(array_filter(
            $http->requests(),
            static fn (RequestInterface $request): bool => str_ends_with((string) $request->getUri(), '/token'),
        ));
        self::assertNotEmpty($tokenRequests);
        self::assertNotSame('', $tokenRequests[0]->getHeaderLine('DPoP'));

        $userinfo = $client->fetchUserInfo($result->token);
        self::assertSame('user-1', $userinfo['sub']);
        self::assertSame('Alice', $userinfo['name']);
        $userinfoRequests = array_values(array_filter(
            $http->requests(),
            static fn (RequestInterface $request): bool => str_ends_with((string) $request->getUri(), '/userinfo'),
        ));
        self::assertNotEmpty($userinfoRequests);
        self::assertStringStartsWith('DPoP ', $userinfoRequests[0]->getHeaderLine('Authorization'));
        self::assertNotSame('', $userinfoRequests[0]->getHeaderLine('DPoP'));

        $this->now += 10;
        $refreshed = $client->refreshToken($result->token);
        self::assertSame('DPoP', $refreshed->tokenType);
        self::assertSame('user-1', $refreshed->claims->getSubject());
        self::assertSame(['jkt' => $builder->thumbprint()], $refreshed->claims->get('cnf'));
        self::assertNotSame($result->token->accessToken, $refreshed->accessToken);

        $jarmAuth = $client->createAuthorizationUrl(
            state: 'jarm-state',
            extraParams: ['response_mode' => 'query.jwt'],
        );
        $jarmResponse = $authorizationEndpoint->handle(new ServerRequest('GET', $jarmAuth->url));
        self::assertSame(302, $jarmResponse->getStatusCode());
        $jarmQuery = [];
        parse_str((string) parse_url($jarmResponse->getHeaderLine('Location'), PHP_URL_QUERY), $jarmQuery);
        self::assertIsString($jarmQuery['response'] ?? null);
        $verifiedJarm = $client->verifyJarmResponse($jarmQuery['response']);
        self::assertSame('web-app', $verifiedJarm->claims['aud']);
        self::assertSame('https://op.example.com', $verifiedJarm->claims['iss']);
        self::assertSame('jarm-state', $verifiedJarm->state);
        self::assertIsString($verifiedJarm->code);

        $jarmToken = $client->exchangeAuthorizationCode($verifiedJarm->code ?? '', 'jarm-state');
        self::assertSame('user-1', $jarmToken->subject());
        self::assertSame('DPoP', $jarmToken->token->tokenType);
    }

    #[Test]
    public function userInfoHandlerRejectsBearerForDpopBoundTokensAndBadProofs(): void
    {
        $env = $this->createEnvironment();
        $http = new FakeHttpClient();
        $this->route($http, $env);
        $dpopKey = $this->dpopEcKey();
        $builder = new DpopProofBuilder($dpopKey);
        $client = new OidcClient(new OidcOptions(
            issuer: 'https://op.example.com',
            clientId: 'web-app',
            clientSecret: 'app-secret',
            redirectUri: 'https://client.example/callback',
            scopes: ['openid'],
            clock: $this->clock(),
            dpopKey: $dpopKey,
        ), $http);

        $authRequest = $client->createAuthorizationUrl(state: 'state-1', nonce: 'nonce-1');
        $authorizationEndpoint = $env['authorizationEndpoint'];
        self::assertInstanceOf(AuthorizationEndpoint::class, $authorizationEndpoint);
        $authResponse = $authorizationEndpoint->handle(new ServerRequest('GET', $authRequest->url));
        $query = [];
        parse_str((string) parse_url($authResponse->getHeaderLine('Location'), PHP_URL_QUERY), $query);
        $code = $query['code'] ?? null;
        self::assertIsString($code);
        $state = $query['state'] ?? null;
        self::assertIsString($state);
        $result = $client->exchangeAuthorizationCode($code, $state);

        $userInfoHandler = $env['userInfoHandler'];
        self::assertInstanceOf(UserInfoHandler::class, $userInfoHandler);

        $bearerRequest = new ServerRequest('GET', 'https://op.example.com/userinfo', [
            'Authorization' => 'Bearer ' . $result->token->accessToken,
        ]);
        $bearerResponse = $userInfoHandler->handle($bearerRequest);
        self::assertSame(401, $bearerResponse->getStatusCode());
        self::assertSame('invalid_token', json_decode((string) $bearerResponse->getBody(), true, 512, JSON_THROW_ON_ERROR)['error']);
        self::assertStringStartsWith('DPoP ', $bearerResponse->getHeaderLine('WWW-Authenticate'));

        $validRequest = new ServerRequest('GET', 'https://op.example.com/userinfo', [
            'Authorization' => 'DPoP ' . $result->token->accessToken,
            'DPoP' => $builder->build('GET', 'https://op.example.com/userinfo', accessToken: $result->token->accessToken, now: $this->now),
        ]);
        $validResponse = $userInfoHandler->handle($validRequest);
        self::assertSame(200, $validResponse->getStatusCode());
        $replayResponse = $userInfoHandler->handle($validRequest);
        self::assertSame(401, $replayResponse->getStatusCode());
        self::assertSame('invalid_dpop_proof', json_decode((string) $replayResponse->getBody(), true, 512, JSON_THROW_ON_ERROR)['error']);

        $wrongProof = $userInfoHandler->handle(new ServerRequest('GET', 'https://op.example.com/userinfo', [
            'Authorization' => 'DPoP ' . $result->token->accessToken,
            'DPoP' => $builder->build('GET', 'https://op.example.com/userinfo', accessToken: 'wrong', now: $this->now),
        ]));
        self::assertSame(401, $wrongProof->getStatusCode());
        self::assertSame('invalid_dpop_proof', json_decode((string) $wrongProof->getBody(), true, 512, JSON_THROW_ON_ERROR)['error']);
    }
}
