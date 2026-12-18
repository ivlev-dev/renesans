<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Client\Tests;

use Renesans\OAuth2\Client\AuthorizationRequest;
use Renesans\OAuth2\Client\Exception\InvalidConfigurationException;
use Renesans\OAuth2\Client\OAuth2Client;
use Renesans\OAuth2\Client\Pkce;
use Renesans\OAuth2\Client\Tests\Support\FakeHttpClient;
use Renesans\OAuth2\Client\Tests\Support\OAuth2ClientTestCase;

final class OAuth2ClientAuthorizationTest extends OAuth2ClientTestCase
{
    public function testCreateAuthorizationUrlBuildsQueryAndStoresState(): void
    {
        $http = new FakeHttpClient();
        $client = new OAuth2Client($this->options(), $http);

        $request = $client->createAuthorizationUrl();

        self::assertNotEmpty($request->state);
        self::assertMatchesRegularExpression('/^[A-Za-z0-9\-_]+$/', $request->state);
        self::assertNotNull($request->codeVerifier);
        self::assertSame(Pkce::challengeS256($request->codeVerifier), $request->codeChallenge);
        self::assertSame('S256', $request->codeChallengeMethod);

        $params = FakeHttpClient::queryParams($request->url);
        self::assertStringStartsWith('https://idp.example.com/authorize?', $request->url);
        self::assertSame('code', $params['response_type']);
        self::assertSame('client-id', $params['client_id']);
        self::assertSame('https://app.example.com/callback', $params['redirect_uri']);
        self::assertSame('openid profile', $params['scope']);
        self::assertSame($request->state, $params['state']);
        self::assertSame($request->codeChallenge, $params['code_challenge']);
        self::assertSame('S256', $params['code_challenge_method']);
        self::assertArrayNotHasKey('nonce', $params);
        self::assertSame(0, $http->requestCount());

        $stored = $client->getStateStore()->consume($request->state);
        self::assertNotNull($stored);
        self::assertSame($request->codeVerifier, $stored->codeVerifier);
        self::assertSame('https://app.example.com/callback', $stored->redirectUri);
        self::assertSame(['openid', 'profile'], $stored->scopes);
        self::assertSame($request->nonce, $stored->nonce);
        self::assertSame($request->state, $request->getState());
        self::assertSame($request->url, $request->getUrl());
    }

    public function testCreateAuthorizationUrlWithCustomParams(): void
    {
        $client = new OAuth2Client($this->options(), new FakeHttpClient());

        $request = $client->createAuthorizationUrl(
            scopes: ['api:read', 'api:write'],
            state: 'fixed-state',
            nonce: 'nonce-123',
            extraParams: [
                'prompt' => 'consent',
                'response_type' => 'token',
                'client_id' => 'evil',
                'state' => 'evil',
                'ignored' => null,
                'max_age' => 60,
            ],
        );

        $params = FakeHttpClient::queryParams($request->url);
        self::assertSame('fixed-state', $request->state);
        self::assertSame('code', $params['response_type']);
        self::assertSame('client-id', $params['client_id']);
        self::assertSame('fixed-state', $params['state']);
        self::assertSame('consent', $params['prompt']);
        self::assertSame('60', $params['max_age']);
        self::assertSame('nonce-123', $params['nonce']);
        self::assertSame('api:read api:write', $params['scope']);
        self::assertSame($request->codeChallenge, $params['code_challenge']);
        self::assertArrayNotHasKey('ignored', $params);
        self::assertSame(['api:read', 'api:write'], $request->scopes);
        self::assertSame('nonce-123', $request->nonce);
    }

    public function testCreateAuthorizationUrlWithoutPkce(): void
    {
        $client = new OAuth2Client($this->options(), new FakeHttpClient());

        $request = $client->createAuthorizationUrl(usePkce: false);

        $params = FakeHttpClient::queryParams($request->url);
        self::assertNull($request->codeVerifier);
        self::assertNull($request->codeChallenge);
        self::assertNull($request->codeChallengeMethod);
        self::assertArrayNotHasKey('code_challenge', $params);
        self::assertArrayNotHasKey('code_challenge_method', $params);

        $stored = $client->getStateStore()->consume($request->state);
        self::assertNotNull($stored);
        self::assertNull($stored->codeVerifier);
    }

    public function testCreateAuthorizationUrlOmitsRedirectUriAndScopeWhenEmpty(): void
    {
        $client = new OAuth2Client($this->options(['redirectUri' => null, 'scopes' => []]), new FakeHttpClient());

        $request = $client->createAuthorizationUrl();

        $params = FakeHttpClient::queryParams($request->url);
        self::assertArrayNotHasKey('redirect_uri', $params);
        self::assertArrayNotHasKey('scope', $params);
        self::assertNull($request->redirectUri);
        self::assertSame([], $request->scopes);
    }

    public function testCreateAuthorizationUrlPreservesExistingEndpointQuery(): void
    {
        $client = new OAuth2Client(
            $this->options(['authorizationEndpoint' => 'https://idp.example.com/authorize?tenant=main']),
            new FakeHttpClient(),
        );

        $request = $client->createAuthorizationUrl();

        $params = FakeHttpClient::queryParams($request->url);
        self::assertSame('main', $params['tenant']);
        self::assertSame('code', $params['response_type']);
    }

    public function testCreateAuthorizationUrlRejectsInvalidExtraParam(): void
    {
        $client = new OAuth2Client($this->options(), new FakeHttpClient());

        $this->expectException(InvalidConfigurationException::class);
        $client->createAuthorizationUrl(extraParams: ['nested' => ['a' => 'b']]);
    }

    public function testStaticBuildAuthorizationUrlWithStateCallable(): void
    {
        $request = AuthorizationRequest::buildAuthorizationUrl(
            $this->options(),
            state: static fn (): string => 'from-callable',
            nonce: 'n',
            usePkce: false,
        );

        self::assertSame('from-callable', $request->state);
        self::assertSame('n', $request->nonce);
        self::assertSame('https://idp.example.com/authorize', strtok($request->url, '?'));
    }

    public function testStaticBuildAuthorizationUrlRejectsEmptyState(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        AuthorizationRequest::buildAuthorizationUrl($this->options(), state: '  ');
    }

    public function testCreateAuthorizationUrlPreservesEndpointFragmentAndCachesOptions(): void
    {
        $options = $this->options(['authorizationEndpoint' => 'https://idp.example.com/authorize?tenant=main#section']);
        $client = new OAuth2Client($options, new FakeHttpClient());

        $first = $client->createAuthorizationUrl(state: 'state-1');
        $second = AuthorizationRequest::buildAuthorizationUrl($options, state: 'state-2', usePkce: false);

        self::assertStringEndsWith('#section', $first->url);
        self::assertStringEndsWith('#section', $second->url);
        self::assertStringContainsString('tenant=main&response_type=code', $first->url);
        self::assertStringContainsString('tenant=main&response_type=code', $second->url);
    }
}
