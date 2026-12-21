<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\Http\Message\ServerRequest;
use Renesans\OAuth2\Server\Authorization\AuthorizationEndpoint;
use Renesans\OAuth2\Server\Authorization\AuthorizationRequest;
use Renesans\OAuth2\Server\Authorization\AuthorizationRequestResult;
use Renesans\OAuth2\Server\Endpoint\PushedAuthorizationEndpoint;
use Renesans\OAuth2\Server\Endpoint\TokenEndpoint;
use Renesans\OAuth2\Server\Model\Client;
use Renesans\OAuth2\Server\Model\PushedAuthorizationRequest;
use Renesans\OAuth2\Server\OAuth2Server;
use Renesans\OAuth2\Server\Security\Pkce;
use Renesans\OAuth2\Server\ServerOptions;
use Renesans\OAuth2\Server\Store\InMemoryAccessTokenStore;
use Renesans\OAuth2\Server\Store\InMemoryAuthorizationCodeStore;
use Renesans\OAuth2\Server\Store\InMemoryClientStore;
use Renesans\OAuth2\Server\Store\InMemoryPushedAuthorizationRequestStore;
use Renesans\OAuth2\Server\Store\InMemoryRefreshTokenStore;
use Renesans\OAuth2\Server\Tests\Support\OAuthTestCase;

final class PushedAuthorizationFlowTest extends OAuthTestCase
{
    /**
     * @param array<string, mixed> $options
     * @return array{0: OAuth2Server, 1: InMemoryPushedAuthorizationRequestStore, 2: AuthorizationEndpoint, 3: TokenEndpoint, 4: ServerOptions}
     */
    private function parServer(array $options = []): array
    {
        $serverOptions = new ServerOptions(...array_merge([
            'issuer' => 'https://auth.example.com',
            'clock' => $this->clock(),
            'allowedScopes' => ['openid', 'profile', 'admin'],
            'pushedAuthorizationRequestTtl' => 90,
        ], $options));
        $clients = new InMemoryClientStore();
        $clients->addClient(Client::confidential(
            'web-app',
            'app-secret',
            ['https://client.example/callback'],
            ['openid', 'profile'],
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
        $clients->addClient(Client::confidential(
            'par-required',
            'par-secret',
            ['https://par.example/callback'],
            ['openid'],
            ['authorization_code'],
            'PAR Client',
            'client_secret_basic',
            true,
        ));
        $codes = new InMemoryAuthorizationCodeStore($this->clock());
        $accessTokens = new InMemoryAccessTokenStore($this->clock());
        $refreshTokens = new InMemoryRefreshTokenStore($this->clock());
        $parStore = new InMemoryPushedAuthorizationRequestStore($this->clock());
        $server = new OAuth2Server($clients, $codes, $accessTokens, $refreshTokens, $serverOptions, $parStore);
        $auth = $server->authorizationEndpointWithDecision(
            fn (AuthorizationRequest $request): AuthorizationRequestResult => AuthorizationRequestResult::approve('user-1'),
        );

        return [$server, $parStore, $auth, $server->tokenEndpoint(), $serverOptions];
    }

    #[Test]
    public function pushedAuthorizationEndpointCreatesSingleUseRequestUri(): void
    {
        [$server, $parStore] = $this->parServer();
        $endpoint = $server->pushedAuthorizationEndpoint();
        self::assertInstanceOf(PushedAuthorizationEndpoint::class, $endpoint);
        $verifier = str_repeat('a', 64);

        $response = $endpoint->handle($this->tokenRequest([
            'response_type' => 'code',
            'redirect_uri' => 'https://client.example/callback',
            'scope' => 'openid profile',
            'state' => 'state-1',
            'nonce' => 'nonce-1',
            'code_challenge' => Pkce::challengeFromVerifier($verifier),
            'code_challenge_method' => 'S256',
        ], 'web-app', 'app-secret'));

        self::assertSame(201, $response->getStatusCode());
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        $body = $this->decodeJson($response);
        self::assertIsString($body['request_uri']);
        self::assertStringStartsWith('urn:ietf:params:oauth:request_uri:', $body['request_uri']);
        self::assertSame(90, $body['expires_in']);
        self::assertSame(1, $parStore->count());
        self::assertNotNull($parStore->find($body['request_uri']));
    }

    #[Test]
    public function pushedAuthorizationEndpointValidatesClientAndParameters(): void
    {
        [$server] = $this->parServer();
        $endpoint = $server->pushedAuthorizationEndpoint();
        $valid = [
            'response_type' => 'code',
            'redirect_uri' => 'https://client.example/callback',
            'scope' => 'openid',
        ];

        $badAuth = $endpoint->handle($this->tokenRequest($valid, 'web-app', 'wrong'));
        self::assertSame(401, $badAuth->getStatusCode());
        self::assertSame('invalid_client', $this->decodeJson($badAuth)['error']);

        $badRedirect = $endpoint->handle($this->tokenRequest(
            ['redirect_uri' => 'https://client.example/callback/evil'] + $valid,
            'web-app',
            'app-secret',
        ));
        self::assertSame(400, $badRedirect->getStatusCode());
        self::assertSame('invalid_request', $this->decodeJson($badRedirect)['error']);

        $badResponseType = $endpoint->handle($this->tokenRequest(
            ['response_type' => 'token'] + $valid,
            'web-app',
            'app-secret',
        ));
        self::assertSame(400, $badResponseType->getStatusCode());
        self::assertSame('unsupported_response_type', $this->decodeJson($badResponseType)['error']);

        $badScope = $endpoint->handle($this->tokenRequest(
            ['scope' => 'admin'] + $valid,
            'web-app',
            'app-secret',
        ));
        self::assertSame(400, $badScope->getStatusCode());
        self::assertSame('invalid_scope', $this->decodeJson($badScope)['error']);

        $nested = $endpoint->handle($this->tokenRequest(
            ['request_uri' => 'urn:ietf:params:oauth:request_uri:abc'] + $valid,
            'web-app',
            'app-secret',
        ));
        self::assertSame(400, $nested->getStatusCode());
        self::assertSame('invalid_request', $this->decodeJson($nested)['error']);

        $wrongClientId = $endpoint->handle($this->tokenRequest(
            ['client_id' => 'other'] + $valid,
            'web-app',
            'app-secret',
        ));
        self::assertSame(400, $wrongClientId->getStatusCode());
        self::assertSame('invalid_request', $this->decodeJson($wrongClientId)['error']);

        $publicWithoutPkce = $endpoint->handle($this->formPost([
            'response_type' => 'code',
            'redirect_uri' => 'https://spa.example/callback',
            'scope' => 'openid',
            'client_id' => 'spa',
        ]));
        self::assertSame(400, $publicWithoutPkce->getStatusCode());
        self::assertSame('invalid_request', $this->decodeJson($publicWithoutPkce)['error']);

        $badMode = $endpoint->handle($this->tokenRequest(
            ['response_mode' => 'query.jwt'] + $valid,
            'web-app',
            'app-secret',
        ));
        self::assertSame(400, $badMode->getStatusCode());
        self::assertSame('invalid_request', $this->decodeJson($badMode)['error']);
    }

    #[Test]
    public function pushedRequestUriIsConsumedOnceBoundToClientAndExpires(): void
    {
        [$server, $parStore, $auth] = $this->parServer();
        $pushed = $this->push($server);
        $requestUri = $pushed['request_uri'];
        self::assertIsString($requestUri);

        $wrongClient = $auth->handle(new ServerRequest(
            'GET',
            'https://auth.example.com/authorize?' . http_build_query([
                'client_id' => 'spa',
                'request_uri' => $requestUri,
            ]),
        ));
        self::assertSame(400, $wrongClient->getStatusCode());
        self::assertSame('invalid_request', $this->decodeJson($wrongClient)['error']);

        $mixed = $auth->handle(new ServerRequest(
            'GET',
            'https://auth.example.com/authorize?' . http_build_query([
                'client_id' => 'web-app',
                'request_uri' => $requestUri,
                'scope' => 'openid',
            ]),
        ));
        self::assertSame(400, $mixed->getStatusCode());

        $success = $auth->handle(new ServerRequest(
            'GET',
            'https://auth.example.com/authorize?' . http_build_query([
                'client_id' => 'web-app',
                'request_uri' => $requestUri,
            ]),
        ));
        self::assertSame(302, $success->getStatusCode());
        $location = $success->getHeaderLine('Location');
        self::assertStringStartsWith('https://client.example/callback?', $location);
        self::assertStringContainsString('state=state-1', $location);

        $replay = $auth->handle(new ServerRequest(
            'GET',
            'https://auth.example.com/authorize?' . http_build_query([
                'client_id' => 'web-app',
                'request_uri' => $requestUri,
            ]),
        ));
        self::assertSame(400, $replay->getStatusCode());
        self::assertSame('invalid_request', $this->decodeJson($replay)['error']);

        $second = $this->push($server);
        $secondUri = $second['request_uri'];
        self::assertIsString($secondUri);
        $this->now += 91;
        $expired = $auth->handle(new ServerRequest(
            'GET',
            'https://auth.example.com/authorize?' . http_build_query([
                'client_id' => 'web-app',
                'request_uri' => $secondUri,
            ]),
        ));
        self::assertSame(400, $expired->getStatusCode());
        self::assertSame('invalid_request', $this->decodeJson($expired)['error']);
    }

    #[Test]
    public function pushedAuthorizationWorksEndToEndWithPkceAndTokens(): void
    {
        [$server, $parStore, $auth, $token] = $this->parServer();
        $verifier = str_repeat('v', 64);
        $pushed = $server->pushedAuthorizationEndpoint()->handle($this->tokenRequest([
            'response_type' => 'code',
            'redirect_uri' => 'https://client.example/callback',
            'scope' => 'openid profile',
            'state' => 'state-par',
            'nonce' => 'nonce-par',
            'code_challenge' => Pkce::challengeFromVerifier($verifier),
            'code_challenge_method' => 'S256',
        ], 'web-app', 'app-secret'));
        $pushedBody = $this->decodeJson($pushed);
        $requestUri = $pushedBody['request_uri'];
        self::assertIsString($requestUri);

        $authResponse = $auth->handle(new ServerRequest(
            'GET',
            'https://auth.example.com/authorize?' . http_build_query([
                'client_id' => 'web-app',
                'request_uri' => $requestUri,
            ]),
        ));
        self::assertSame(302, $authResponse->getStatusCode());
        $query = [];
        parse_str((string) parse_url($authResponse->getHeaderLine('Location'), PHP_URL_QUERY), $query);
        self::assertSame('state-par', $query['state'] ?? null);
        self::assertIsString($query['code'] ?? null);

        $tokenResponse = $token->handle($this->tokenRequest([
            'grant_type' => 'authorization_code',
            'code' => $query['code'],
            'redirect_uri' => 'https://client.example/callback',
            'code_verifier' => $verifier,
        ], 'web-app', 'app-secret'));
        self::assertSame(200, $tokenResponse->getStatusCode());
        $tokens = $this->decodeJson($tokenResponse);
        self::assertSame('Bearer', $tokens['token_type']);
        self::assertIsString($tokens['access_token']);
        self::assertSame(0, $parStore->count());
    }

    #[Test]
    public function pushedAuthorizationEndpointRequiresExplicitPkceMethodAndPlainIsDisabledByDefault(): void
    {
        [$server] = $this->parServer();
        $endpoint = $server->pushedAuthorizationEndpoint();
        $verifier = str_repeat('p', 48);
        $base = [
            'response_type' => 'code',
            'redirect_uri' => 'https://client.example/callback',
            'scope' => 'openid',
        ];

        $missingMethod = $endpoint->handle($this->tokenRequest(
            $base + ['code_challenge' => $verifier],
            'web-app',
            'app-secret',
        ));
        self::assertSame(400, $missingMethod->getStatusCode());
        self::assertSame('invalid_request', $this->decodeJson($missingMethod)['error']);

        $plainDefault = $endpoint->handle($this->tokenRequest(
            $base + ['code_challenge' => $verifier, 'code_challenge_method' => 'plain'],
            'web-app',
            'app-secret',
        ));
        self::assertSame(400, $plainDefault->getStatusCode());
        self::assertSame('invalid_request', $this->decodeJson($plainDefault)['error']);

        $s256 = $endpoint->handle($this->tokenRequest(
            $base + [
                'code_challenge' => Pkce::challengeFromVerifier(str_repeat('v', 64)),
                'code_challenge_method' => 'S256',
            ],
            'web-app',
            'app-secret',
        ));
        self::assertSame(201, $s256->getStatusCode());

        [$permissiveServer] = $this->parServer(['allowPlainPkce' => true]);
        $plainAllowed = $permissiveServer->pushedAuthorizationEndpoint()->handle($this->tokenRequest(
            $base + ['code_challenge' => $verifier, 'code_challenge_method' => 'plain'],
            'web-app',
            'app-secret',
        ));
        self::assertSame(201, $plainAllowed->getStatusCode());
    }

    #[Test]
    public function requirePushedAuthorizationRequestsIsEnforcedForClientAndServer(): void
    {
        [$server, , $auth] = $this->parServer();
        $plain = $auth->handle(new ServerRequest(
            'GET',
            'https://auth.example.com/authorize?' . http_build_query([
                'response_type' => 'code',
                'client_id' => 'par-required',
                'redirect_uri' => 'https://par.example/callback',
                'scope' => 'openid',
                'state' => 's',
            ]),
        ));
        self::assertSame(400, $plain->getStatusCode());
        self::assertSame('invalid_request', $this->decodeJson($plain)['error']);

        $pushed = $server->pushedAuthorizationEndpoint()->handle($this->tokenRequest([
            'response_type' => 'code',
            'redirect_uri' => 'https://par.example/callback',
            'scope' => 'openid',
            'state' => 's',
        ], 'par-required', 'par-secret'));
        $requestUri = $this->decodeJson($pushed)['request_uri'];
        self::assertIsString($requestUri);
        $ok = $auth->handle(new ServerRequest(
            'GET',
            'https://auth.example.com/authorize?' . http_build_query([
                'client_id' => 'par-required',
                'request_uri' => $requestUri,
            ]),
        ));
        self::assertSame(302, $ok->getStatusCode());

        [, , $strictAuth] = $this->parServer(['requirePushedAuthorizationRequests' => true]);
        $rejected = $strictAuth->handle(new ServerRequest(
            'GET',
            'https://auth.example.com/authorize?' . http_build_query([
                'response_type' => 'code',
                'client_id' => 'web-app',
                'redirect_uri' => 'https://client.example/callback',
                'scope' => 'openid',
            ]),
        ));
        self::assertSame(400, $rejected->getStatusCode());
        self::assertSame('invalid_request', $this->decodeJson($rejected)['error']);
    }

    /**
     * @return array<string, mixed>
     */
    /**
     * @return array<string, mixed>
     */
    private function push(OAuth2Server $server): array
    {
        $response = $server->pushedAuthorizationEndpoint()->handle($this->tokenRequest([
            'response_type' => 'code',
            'redirect_uri' => 'https://client.example/callback',
            'scope' => 'openid',
            'state' => 'state-1',
        ], 'web-app', 'app-secret'));
        self::assertSame(201, $response->getStatusCode());

        return $this->decodeJson($response);
    }

    #[Test]
    public function inMemoryStoreRecomputesExpiryAndConsumesOnce(): void
    {
        $store = new InMemoryPushedAuthorizationRequestStore($this->clock());
        $short = new PushedAuthorizationRequest(
            requestUri: 'urn:ietf:params:oauth:request_uri:short',
            clientId: 'web-app',
            parameters: ['response_type' => 'code'],
            expiresAt: $this->now + 10,
            createdAt: $this->now,
        );
        $long = new PushedAuthorizationRequest(
            requestUri: 'urn:ietf:params:oauth:request_uri:long',
            clientId: 'web-app',
            parameters: ['response_type' => 'code'],
            expiresAt: $this->now + 100,
            createdAt: $this->now,
        );
        $store->save($short);
        $store->save($long);
        self::assertSame(2, $store->count());
        self::assertSame($short, $store->find($short->requestUri));

        $this->now += 11;
        self::assertNull($store->find($short->requestUri));
        self::assertSame(1, $store->count());
        self::assertSame($long, $store->consume($long->requestUri));
        self::assertNull($store->consume($long->requestUri));
        self::assertSame(0, $store->count());

        $expired = new PushedAuthorizationRequest(
            requestUri: 'urn:ietf:params:oauth:request_uri:expired',
            clientId: 'web-app',
            parameters: ['response_type' => 'code'],
            expiresAt: $this->now,
            createdAt: $this->now - 10,
        );
        $store->save($expired);
        self::assertNull($store->consume($expired->requestUri));
        self::assertSame(0, $store->count());
    }
}
