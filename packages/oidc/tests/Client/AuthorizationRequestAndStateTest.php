<?php

declare(strict_types=1);

namespace Renesans\Oidc\Tests\Client;

use PHPUnit\Framework\Attributes\Test;
use Renesans\OAuth2\Client\Pkce;
use Renesans\Oidc\Client\DiscoveryClient;
use Renesans\Oidc\Client\InMemoryOidcAuthorizationStateStore;
use Renesans\Oidc\Client\OidcAuthorizationState;
use Renesans\Oidc\Client\OidcClient;
use Renesans\Oidc\Exception\InvalidConfigurationException;
use Renesans\Oidc\Tests\Support\FakeHttpClient;
use Renesans\Oidc\Tests\Support\OidcTestCase;

final class AuthorizationRequestAndStateTest extends OidcTestCase
{
    /**
     * @param array<string, mixed>|null $optionOverrides
     */
    private function client(FakeHttpClient $http, ?array $optionOverrides = []): OidcClient
    {
        $options = $this->oidcOptions($optionOverrides ?? []);
        $discovery = new DiscoveryClient($http, null, $this->clock(), $this->providerMetadata());

        return new OidcClient($options, $http, null, $discovery);
    }

    #[Test]
    public function createAuthorizationUrlBuildsOidcRequestAndStoresState(): void
    {
        $http = new FakeHttpClient();
        $client = $this->client($http);
        $request = $client->createAuthorizationUrl(state: 'state-123', nonce: 'nonce-456');

        self::assertSame('state-123', $request->state);
        self::assertSame('nonce-456', $request->nonce);
        self::assertSame('state-123', $request->getState());
        self::assertSame('nonce-456', $request->getNonce());
        self::assertSame($request->url, $request->getUrl());
        self::assertSame(['openid', 'profile', 'email'], $request->scopes);
        self::assertSame('https://client.example/callback', $request->redirectUri);
        self::assertNotNull($request->codeVerifier);
        self::assertSame('S256', $request->codeChallengeMethod);
        self::assertSame(Pkce::challengeS256($request->codeVerifier), $request->codeChallenge);

        self::assertStringStartsWith('https://op.example.com/authorize?', $request->url);
        $params = FakeHttpClient::queryParams($request->url);
        self::assertSame('code', $params['response_type']);
        self::assertSame('client-1', $params['client_id']);
        self::assertSame('https://client.example/callback', $params['redirect_uri']);
        self::assertSame('openid profile email', $params['scope']);
        self::assertSame('state-123', $params['state']);
        self::assertSame('nonce-456', $params['nonce']);
        self::assertSame($request->codeChallenge, $params['code_challenge']);
        self::assertSame('S256', $params['code_challenge_method']);
        self::assertSame(0, $http->requestCount());
    }

    #[Test]
    public function createAuthorizationUrlGeneratesRandomStateNonceAndEnsuresOpenidScope(): void
    {
        $http = new FakeHttpClient();
        $client = $this->client($http);
        $request = $client->createAuthorizationUrl(scopes: ['profile', 'email']);

        self::assertNotSame('', $request->state);
        self::assertNotSame('', $request->nonce);
        self::assertSame(['openid', 'profile', 'email'], $request->scopes);
        $params = FakeHttpClient::queryParams($request->url);
        self::assertSame('openid profile email', $params['scope']);
        self::assertNotSame($request->state, $request->nonce);
    }

    #[Test]
    public function createAuthorizationUrlSupportsDisablingPkceAndExtraParams(): void
    {
        $http = new FakeHttpClient();
        $client = $this->client($http, ['maxAge' => 120, 'usePkce' => false]);
        $request = $client->createAuthorizationUrl(
            scopes: ['openid'],
            state: 's',
            nonce: 'n',
            usePkce: false,
            extraParams: [
                'prompt' => 'login',
                'login_hint' => 'alice@example.com',
                'screen_hint' => true,
                'ignored' => null,
                'scope' => 'openid admin',
                'state' => 'evil',
                'response_type' => 'token',
            ],
        );

        self::assertNull($request->codeVerifier);
        self::assertNull($request->codeChallenge);
        self::assertNull($request->codeChallengeMethod);

        $params = FakeHttpClient::queryParams($request->url);
        self::assertArrayNotHasKey('code_challenge', $params);
        self::assertArrayNotHasKey('code_challenge_method', $params);
        self::assertSame('login', $params['prompt']);
        self::assertSame('alice@example.com', $params['login_hint']);
        self::assertSame('true', $params['screen_hint']);
        self::assertArrayNotHasKey('ignored', $params);
        self::assertSame('openid', $params['scope']);
        self::assertSame('s', $params['state']);
        self::assertSame('code', $params['response_type']);
        self::assertSame('120', $params['max_age']);
    }

    #[Test]
    public function createAuthorizationUrlValidatesInputs(): void
    {
        $client = $this->client(new FakeHttpClient());

        try {
            $client->createAuthorizationUrl(state: ' ');
            self::fail('Expected empty state error');
        } catch (InvalidConfigurationException) {
            self::addToAssertionCount(1);
        }

        try {
            $client->createAuthorizationUrl(nonce: ' ');
            self::fail('Expected empty nonce error');
        } catch (InvalidConfigurationException) {
            self::addToAssertionCount(1);
        }

        try {
            $client->createAuthorizationUrl(scopes: ['bad scope']);
            self::fail('Expected invalid scope error');
        } catch (InvalidConfigurationException) {
            self::addToAssertionCount(1);
        }

        try {
            $client->createAuthorizationUrl(extraParams: ['bad' => ['array']]);
            self::fail('Expected invalid extra param error');
        } catch (InvalidConfigurationException) {
            self::addToAssertionCount(1);
        }

        try {
            $client->createAuthorizationUrl(extraParams: ['' => 'value']);
            self::fail('Expected empty extra param name error');
        } catch (InvalidConfigurationException) {
            self::addToAssertionCount(1);
        }
    }

    #[Test]
    public function extraParamsCanProvideMaxAgeWhenOptionsDoNot(): void
    {
        $client = $this->client(new FakeHttpClient());
        $request = $client->createAuthorizationUrl(state: 's', nonce: 'n', extraParams: ['max_age' => 60]);
        $params = FakeHttpClient::queryParams($request->url);

        self::assertSame('60', $params['max_age']);
    }

    #[Test]
    public function authorizationStateStoreIsOneTimeAndExpires(): void
    {
        $store = new InMemoryOidcAuthorizationStateStore();
        $state = new OidcAuthorizationState(
            state: 'abc',
            codeVerifier: 'verifier',
            redirectUri: 'https://client.example/callback',
            scopes: ['openid'],
            nonce: 'nonce',
            createdAt: $this->now,
            expiresAt: $this->now + 600,
            maxAge: 30,
        );

        $store->save($state);
        self::assertSame(1, $store->count($this->now));
        $consumed = $store->consume('abc', $this->now + 599);
        self::assertNotNull($consumed);
        self::assertSame('verifier', $consumed->codeVerifier);
        self::assertSame('nonce', $consumed->nonce);
        self::assertSame(30, $consumed->maxAge);
        self::assertNull($store->consume('abc', $this->now + 599));
        self::assertSame(0, $store->count($this->now));

        $store->save($state);
        self::assertNull($store->consume('abc', $this->now + 600));

        $store->save($state);
        self::assertSame(1, $store->cleanup($this->now + 600));
        self::assertSame(0, $store->cleanup($this->now + 600));
    }

    #[Test]
    public function authorizationStateValidatesInputs(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new OidcAuthorizationState(state: ' ');
    }
}
