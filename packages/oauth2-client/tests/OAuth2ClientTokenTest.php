<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Client\Tests;

use Renesans\OAuth2\Client\Exception\InvalidConfigurationException;
use Renesans\OAuth2\Client\Exception\InvalidStateException;
use Renesans\OAuth2\Client\Exception\MissingRefreshTokenException;
use Renesans\OAuth2\Client\Exception\OAuth2ClientException;
use Renesans\OAuth2\Client\Exception\OAuth2ServerErrorException;
use Renesans\OAuth2\Client\Exception\TokenRequestException;
use Renesans\OAuth2\Client\InMemoryTokenStore;
use Renesans\OAuth2\Client\OAuth2Client;
use Renesans\OAuth2\Client\OAuth2Token;
use Renesans\OAuth2\Client\Tests\Support\FakeHttpClient;
use Renesans\OAuth2\Client\Tests\Support\OAuth2ClientTestCase;

final class OAuth2ClientTokenTest extends OAuth2ClientTestCase
{
    public function testExchangeAuthorizationCodeHappyPathWithBasicAuth(): void
    {
        $http = new FakeHttpClient();
        $store = new InMemoryTokenStore();
        $client = new OAuth2Client($this->options(), $http, tokenStore: $store);
        $auth = $client->createAuthorizationUrl();

        $http->enqueue($this->jsonResponse(200, [
            'access_token' => 'access-1',
            'token_type' => 'Bearer',
            'refresh_token' => 'refresh-1',
            'expires_in' => 3600,
            'scope' => 'openid profile email',
        ]));

        $token = $client->exchangeAuthorizationCode('the-code', $auth->state);

        self::assertSame('access-1', $token->accessToken);
        self::assertSame('refresh-1', $token->refreshToken);
        self::assertTrue($token->hasRefreshToken());
        self::assertSame(['openid', 'profile', 'email'], $token->scopes);
        self::assertSame($token, $store->get());

        $request = $http->lastRequest();
        self::assertSame('POST', $request->getMethod());
        self::assertSame('https://idp.example.com/token', (string) $request->getUri());
        self::assertSame('application/x-www-form-urlencoded', $request->getHeaderLine('Content-Type'));
        self::assertSame('application/json', $request->getHeaderLine('Accept'));
        $expectedBasic = 'Basic ' . base64_encode(rawurlencode('client-id') . ':' . rawurlencode('client-secret'));
        self::assertSame($expectedBasic, $request->getHeaderLine('Authorization'));

        $form = FakeHttpClient::formParams($request);
        self::assertSame('authorization_code', $form['grant_type']);
        self::assertSame('the-code', $form['code']);
        self::assertSame('https://app.example.com/callback', $form['redirect_uri']);
        self::assertSame($auth->codeVerifier, $form['code_verifier']);
        self::assertArrayNotHasKey('client_secret', $form);
    }

    public function testExchangeAuthorizationCodeFallsBackToStoredScopes(): void
    {
        $http = new FakeHttpClient();
        $client = new OAuth2Client($this->options(), $http);
        $auth = $client->createAuthorizationUrl(scopes: ['api:read']);

        $http->enqueue($this->jsonResponse(200, ['access_token' => 'a']));

        $token = $client->exchangeAuthorizationCode('code', $auth->state);

        self::assertSame(['api:read'], $token->scopes);
    }

    public function testExchangeAuthorizationCodeBasicAuthUrlEncodesCredentials(): void
    {
        $http = new FakeHttpClient();
        $client = new OAuth2Client(
            $this->options(['clientId' => 'my client', 'clientSecret' => 's+:/ secret']),
            $http,
        );
        $auth = $client->createAuthorizationUrl();

        $http->enqueue($this->jsonResponse(200, ['access_token' => 'a']));
        $client->exchangeAuthorizationCode('code', $auth->state);

        $expected = 'Basic ' . base64_encode(rawurlencode('my client') . ':' . rawurlencode('s+:/ secret'));
        self::assertSame($expected, $http->lastRequest()->getHeaderLine('Authorization'));
    }

    public function testExchangeAuthorizationCodePublicClientSendsClientIdInForm(): void
    {
        $http = new FakeHttpClient();
        $client = new OAuth2Client($this->options(['clientSecret' => null]), $http);
        $auth = $client->createAuthorizationUrl();

        $http->enqueue($this->jsonResponse(200, ['access_token' => 'a']));
        $client->exchangeAuthorizationCode('code', $auth->state);

        $request = $http->lastRequest();
        self::assertFalse($request->hasHeader('Authorization'));
        $form = FakeHttpClient::formParams($request);
        self::assertSame('client-id', $form['client_id']);
        self::assertArrayNotHasKey('client_secret', $form);
        self::assertSame($auth->codeVerifier, $form['code_verifier']);
    }

    public function testExchangeAuthorizationCodeClientSecretPostSendsCredentialsInForm(): void
    {
        $http = new FakeHttpClient();
        $client = new OAuth2Client(
            $this->options(['tokenEndpointAuthMethod' => 'client_secret_post']),
            $http,
        );
        $auth = $client->createAuthorizationUrl();

        $http->enqueue($this->jsonResponse(200, ['access_token' => 'a']));
        $client->exchangeAuthorizationCode('code', $auth->state);

        $request = $http->lastRequest();
        self::assertFalse($request->hasHeader('Authorization'));
        $form = FakeHttpClient::formParams($request);
        self::assertSame('client-id', $form['client_id']);
        self::assertSame('client-secret', $form['client_secret']);
    }

    public function testExchangeAuthorizationCodeExtraParamsDoNotOverrideRequired(): void
    {
        $http = new FakeHttpClient();
        $client = new OAuth2Client($this->options(), $http);
        $auth = $client->createAuthorizationUrl();

        $http->enqueue($this->jsonResponse(200, ['access_token' => 'a']));
        $client->exchangeAuthorizationCode('code', $auth->state, [
            'code' => 'evil',
            'grant_type' => 'evil',
            'custom' => 'value',
        ]);

        $form = FakeHttpClient::formParams($http->lastRequest());
        self::assertSame('authorization_code', $form['grant_type']);
        self::assertSame('code', $form['code']);
        self::assertSame('value', $form['custom']);
    }

    public function testExchangeAuthorizationCodeWithUnknownStateThrows(): void
    {
        $http = new FakeHttpClient();
        $client = new OAuth2Client($this->options(), $http);

        try {
            $client->exchangeAuthorizationCode('code', 'unknown');
            self::fail('Expected InvalidStateException');
        } catch (InvalidStateException) {
            self::assertSame(0, $http->requestCount());
        }
    }

    public function testExchangeAuthorizationCodeReplayIsRejected(): void
    {
        $http = new FakeHttpClient();
        $client = new OAuth2Client($this->options(), $http);
        $auth = $client->createAuthorizationUrl();

        $http->enqueue(
            $this->jsonResponse(200, ['access_token' => 'a']),
            $this->jsonResponse(200, ['access_token' => 'b']),
        );

        $client->exchangeAuthorizationCode('code', $auth->state);

        $this->expectException(InvalidStateException::class);
        try {
            $client->exchangeAuthorizationCode('code', $auth->state);
        } finally {
            self::assertSame(1, $http->requestCount());
        }
    }

    public function testExchangeAuthorizationCodeRejectsExpiredState(): void
    {
        $now = 1000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $http = new FakeHttpClient();
        $client = new OAuth2Client($this->options(['clock' => $clock]), $http);
        $auth = $client->createAuthorizationUrl();
        $now = 1000 + 601;

        $this->expectException(InvalidStateException::class);
        $client->exchangeAuthorizationCode('code', $auth->state);
    }

    public function testExchangeAuthorizationCodeKeepsStateOnServerErrorForRetry(): void
    {
        $http = new FakeHttpClient();
        $client = new OAuth2Client($this->options(), $http);
        $auth = $client->createAuthorizationUrl();
        $http->enqueue($this->errorResponse(400, 'invalid_grant', 'Code expired'));

        try {
            $client->exchangeAuthorizationCode('code', $auth->state);
            self::fail('Expected TokenRequestException');
        } catch (TokenRequestException $error) {
            self::assertSame('invalid_grant', $error->error);
            self::assertSame('Code expired', $error->errorDescription);
            self::assertSame(400, $error->statusCode);
            self::assertStringContainsString('invalid_grant', $error->getMessage());
        }

        $http->enqueue($this->jsonResponse(200, ['access_token' => 'retried-access']));
        $token = $client->exchangeAuthorizationCode('code', $auth->state);
        self::assertSame('retried-access', $token->accessToken);
        self::assertNull($client->getStateStore()->consume($auth->state));
    }

    public function testOAuth2ErrorResponseThrowsTokenRequestException(): void
    {
        $http = new FakeHttpClient();
        $client = new OAuth2Client($this->options(), $http);
        $http->enqueue($this->errorResponse(401, 'invalid_client', 'Bad credentials'));

        try {
            $client->clientCredentials();
            self::fail('Expected TokenRequestException');
        } catch (TokenRequestException $error) {
            self::assertSame('invalid_client', $error->error);
            self::assertSame('Bad credentials', $error->errorDescription);
            self::assertSame(401, $error->statusCode);
            self::assertStringNotContainsString('client-secret', $error->getMessage());
        }
    }

    public function testNonJsonErrorThrowsServerErrorWithBodyAndStatus(): void
    {
        $http = new FakeHttpClient();
        $client = new OAuth2Client($this->options(), $http);
        $http->enqueue(new \Renesans\Http\Message\Response(502, [], '<html>Bad Gateway</html>'));

        try {
            $client->clientCredentials();
            self::fail('Expected OAuth2ServerErrorException');
        } catch (OAuth2ServerErrorException $error) {
            self::assertSame(502, $error->statusCode);
            self::assertStringContainsString('502', $error->getMessage());
            self::assertStringContainsString('Bad Gateway', $error->getMessage());
        }
    }

    public function testServerErrorWithOAuthJsonThrowsServerErrorException(): void
    {
        $http = new FakeHttpClient();
        $client = new OAuth2Client($this->options(), $http);
        $http->enqueue($this->errorResponse(500, 'server_error', 'Try later'));

        try {
            $client->clientCredentials();
            self::fail('Expected OAuth2ServerErrorException');
        } catch (OAuth2ServerErrorException $error) {
            self::assertSame(500, $error->statusCode);
            self::assertSame('server_error', $error->error);
            self::assertSame('Try later', $error->errorDescription);
        }
    }

    public function testInvalidJsonSuccessResponseThrows(): void
    {
        $http = new FakeHttpClient();
        $client = new OAuth2Client($this->options(), $http);
        $http->enqueue(new \Renesans\Http\Message\Response(200, [], 'not json'));

        $this->expectException(TokenRequestException::class);
        $client->clientCredentials();
    }

    public function testMissingAccessTokenThrowsTokenRequestException(): void
    {
        $http = new FakeHttpClient();
        $client = new OAuth2Client($this->options(), $http);
        $http->enqueue($this->jsonResponse(200, ['token_type' => 'Bearer']));

        try {
            $client->clientCredentials();
            self::fail('Expected TokenRequestException');
        } catch (TokenRequestException $error) {
            self::assertSame(200, $error->statusCode);
            self::assertStringContainsString('access_token', $error->getMessage());
        }
    }

    public function testErrorFieldInSuccessResponseThrows(): void
    {
        $http = new FakeHttpClient();
        $client = new OAuth2Client($this->options(), $http);
        $http->enqueue($this->errorResponse(200, 'invalid_request'));

        $this->expectException(TokenRequestException::class);
        $client->clientCredentials();
    }

    public function testRefreshTokenRotationAndStoreUpdate(): void
    {
        $http = new FakeHttpClient();
        $store = new InMemoryTokenStore();
        $old = new OAuth2Token('old-access', 'Bearer', 'old-refresh', 1000, ['openid']);
        $store->save($old);
        $client = new OAuth2Client($this->options(), $http, tokenStore: $store);

        $http->enqueue($this->jsonResponse(200, [
            'access_token' => 'new-access',
            'refresh_token' => 'new-refresh',
            'expires_in' => 3600,
        ]));

        $token = $client->refreshToken($old);

        self::assertSame('new-access', $token->accessToken);
        self::assertSame('new-refresh', $token->refreshToken);
        self::assertSame($token, $store->get());
        self::assertSame(['openid'], $token->scopes);

        $request = $http->lastRequest();
        self::assertSame('POST', $request->getMethod());
        self::assertSame('https://idp.example.com/token', (string) $request->getUri());
        $form = FakeHttpClient::formParams($request);
        self::assertSame('refresh_token', $form['grant_type']);
        self::assertSame('old-refresh', $form['refresh_token']);
        self::assertArrayNotHasKey('scope', $form);
        self::assertNotSame('old-refresh', $token->refreshToken);
    }

    public function testRefreshTokenPreservesOldRefreshTokenWhenNotRotated(): void
    {
        $http = new FakeHttpClient();
        $store = new InMemoryTokenStore();
        $old = new OAuth2Token('old-access', 'Bearer', 'old-refresh', 1000, ['openid']);
        $client = new OAuth2Client($this->options(), $http, tokenStore: $store);

        $http->enqueue($this->jsonResponse(200, ['access_token' => 'new-access']));

        $token = $client->refreshToken($old);

        self::assertSame('new-access', $token->accessToken);
        self::assertSame('old-refresh', $token->refreshToken);
        self::assertSame(['openid'], $token->scopes);
        self::assertSame($token, $store->get());
    }

    public function testRefreshTokenWithScopes(): void
    {
        $http = new FakeHttpClient();
        $store = new InMemoryTokenStore();
        $old = new OAuth2Token('old-access', 'Bearer', 'ref', 1000, ['openid']);
        $client = new OAuth2Client($this->options(), $http, tokenStore: $store);

        $http->enqueue($this->jsonResponse(200, ['access_token' => 'new-access']));

        $token = $client->refreshToken($old, ['api:read', 'api:write']);

        $form = FakeHttpClient::formParams($http->lastRequest());
        self::assertSame('api:read api:write', $form['scope']);
        self::assertSame(['api:read', 'api:write'], $token->scopes);
        self::assertSame($token, $store->get());
    }

    public function testRefreshTokenThrowsWhenNoRefreshToken(): void
    {
        $client = new OAuth2Client($this->options(), new FakeHttpClient());
        $token = new OAuth2Token('access');

        $this->expectException(MissingRefreshTokenException::class);
        $client->refreshToken($token);
    }

    public function testRefreshTokenAcceptsStringRefreshToken(): void
    {
        $http = new FakeHttpClient();
        $client = new OAuth2Client($this->options(), $http);
        $http->enqueue($this->jsonResponse(200, ['access_token' => 'new-access']));

        $token = $client->refreshToken('raw-refresh');

        self::assertSame('new-access', $token->accessToken);
        self::assertSame('raw-refresh', $token->refreshToken);
        $form = FakeHttpClient::formParams($http->lastRequest());
        self::assertSame('raw-refresh', $form['refresh_token']);
    }

    public function testRefreshTokenStringUsesExplicitTokenOverStoredToken(): void
    {
        $http = new FakeHttpClient();
        $store = new InMemoryTokenStore();
        $store->save(new OAuth2Token('stored-access', 'Bearer', 'stored-refresh', 1000, ['openid']));
        $client = new OAuth2Client($this->options(), $http, tokenStore: $store);
        $http->enqueue($this->jsonResponse(200, ['access_token' => 'new-access']));

        $token = $client->refreshToken('explicit-refresh');

        $form = FakeHttpClient::formParams($http->lastRequest());
        self::assertSame('explicit-refresh', $form['refresh_token']);
        self::assertSame('explicit-refresh', $token->refreshToken);
    }

    public function testRefreshTokenRejectsEmptyString(): void
    {
        $client = new OAuth2Client($this->options(), new FakeHttpClient());

        $this->expectException(MissingRefreshTokenException::class);
        $client->refreshToken('');
    }

    public function testClientCredentials(): void
    {
        $http = new FakeHttpClient();
        $store = new InMemoryTokenStore();
        $client = new OAuth2Client($this->options(), $http, tokenStore: $store);
        $http->enqueue($this->jsonResponse(200, [
            'access_token' => 'svc-access',
            'expires_in' => 120,
        ]));

        $token = $client->clientCredentials(['api:read']);

        self::assertSame('svc-access', $token->accessToken);
        self::assertSame(['api:read'], $token->scopes);
        self::assertSame($token, $store->get());

        $form = FakeHttpClient::formParams($http->lastRequest());
        self::assertSame('client_credentials', $form['grant_type']);
        self::assertSame('api:read', $form['scope']);
        self::assertSame('https://idp.example.com/token', (string) $http->lastRequest()->getUri());
    }

    public function testClientCredentialsUsesDefaultScopes(): void
    {
        $http = new FakeHttpClient();
        $client = new OAuth2Client($this->options(), $http);
        $http->enqueue($this->jsonResponse(200, ['access_token' => 'svc']));

        $client->clientCredentials();

        $form = FakeHttpClient::formParams($http->lastRequest());
        self::assertSame('openid profile', $form['scope']);
    }

    public function testRevokeTokenAcceptsSuccessEvenWithUnknownTokenBody(): void
    {
        $http = new FakeHttpClient();
        $client = new OAuth2Client(
            $this->options(['revocationEndpoint' => 'https://idp.example.com/revoke']),
            $http,
        );
        $http->enqueue($this->jsonResponse(200, ['status' => 'unknown']));

        $client->revokeToken(new OAuth2Token('access'));

        $request = $http->lastRequest();
        self::assertSame('POST', $request->getMethod());
        self::assertSame('https://idp.example.com/revoke', (string) $request->getUri());
        self::assertSame('application/x-www-form-urlencoded', $request->getHeaderLine('Content-Type'));
        $form = FakeHttpClient::formParams($request);
        self::assertSame('access', $form['token']);
        self::assertSame('access_token', $form['token_type_hint']);
        self::assertStringStartsWith('Basic ', $request->getHeaderLine('Authorization'));
    }

    public function testRevokeTokenAcceptsEmptySuccess(): void
    {
        $http = new FakeHttpClient();
        $client = new OAuth2Client(
            $this->options(['revocationEndpoint' => 'https://idp.example.com/revoke']),
            $http,
        );
        $http->enqueue($this->emptyResponse(200));

        $client->revokeToken('token-string', 'refresh_token');

        $form = FakeHttpClient::formParams($http->lastRequest());
        self::assertSame('token-string', $form['token']);
        self::assertSame('refresh_token', $form['token_type_hint']);
    }

    public function testRevokeTokenRequiresEndpoint(): void
    {
        $client = new OAuth2Client($this->options(), new FakeHttpClient());

        $this->expectException(InvalidConfigurationException::class);
        $client->revokeToken('token');
    }

    public function testRevokeTokenThrowsOnError(): void
    {
        $http = new FakeHttpClient();
        $client = new OAuth2Client(
            $this->options(['revocationEndpoint' => 'https://idp.example.com/revoke']),
            $http,
        );
        $http->enqueue($this->errorResponse(400, 'invalid_request', 'Missing token'));

        $this->expectException(TokenRequestException::class);
        $client->revokeToken('token');
    }

    public function testIntrospectTokenReturnsResponseArray(): void
    {
        $http = new FakeHttpClient();
        $client = new OAuth2Client(
            $this->options(['introspectionEndpoint' => 'https://idp.example.com/introspect']),
            $http,
        );
        $http->enqueue($this->jsonResponse(200, [
            'active' => true,
            'sub' => 'user-1',
            'scope' => 'openid profile',
        ]));

        $result = $client->introspectToken('access-token', 'refresh_token');

        self::assertTrue($result['active']);
        self::assertSame('user-1', $result['sub']);
        $request = $http->lastRequest();
        self::assertSame('https://idp.example.com/introspect', (string) $request->getUri());
        $form = FakeHttpClient::formParams($request);
        self::assertSame('access-token', $form['token']);
        self::assertSame('refresh_token', $form['token_type_hint']);
    }

    public function testIntrospectTokenRequiresEndpoint(): void
    {
        $client = new OAuth2Client($this->options(), new FakeHttpClient());

        $this->expectException(InvalidConfigurationException::class);
        $client->introspectToken('token');
    }

    public function testIntrospectTokenRejectsEmptyToken(): void
    {
        $client = new OAuth2Client(
            $this->options(['introspectionEndpoint' => 'https://idp.example.com/introspect']),
            new FakeHttpClient(),
        );

        $this->expectException(OAuth2ClientException::class);
        $client->introspectToken('');
    }

    public function testIntrospectTokenThrowsOnOAuthError(): void
    {
        $http = new FakeHttpClient();
        $client = new OAuth2Client(
            $this->options(['introspectionEndpoint' => 'https://idp.example.com/introspect']),
            $http,
        );
        $http->enqueue($this->errorResponse(401, 'invalid_client'));

        $this->expectException(TokenRequestException::class);
        $client->introspectToken('token');
    }

    public function testDefaultHeadersAreSentAndReservedHeadersNotOverridden(): void
    {
        $http = new FakeHttpClient();
        $client = new OAuth2Client(
            $this->options([
                'defaultHeaders' => [
                    'X-Tenant' => 'main',
                    'Accept' => 'text/plain',
                    'Content-Type' => 'application/json',
                    'Authorization' => 'Bearer evil',
                ],
            ]),
            $http,
        );
        $http->enqueue($this->jsonResponse(200, ['access_token' => 'a']));

        $client->clientCredentials();

        $request = $http->lastRequest();
        self::assertSame('main', $request->getHeaderLine('X-Tenant'));
        self::assertSame('application/json', $request->getHeaderLine('Accept'));
        self::assertSame('application/x-www-form-urlencoded', $request->getHeaderLine('Content-Type'));
        self::assertStringStartsWith('Basic ', $request->getHeaderLine('Authorization'));
    }

    public function testDefaultTokenStoreSavedOnExchange(): void
    {
        $http = new FakeHttpClient();
        $store = new InMemoryTokenStore();
        $client = new OAuth2Client($this->options(), $http, tokenStore: $store);
        $auth = $client->createAuthorizationUrl();
        $http->enqueue($this->jsonResponse(200, ['access_token' => 'a']));

        $client->exchangeAuthorizationCode('code', $auth->state);

        self::assertSame('a', $store->get()?->accessToken);
        self::assertSame($client->getOptions()->tokenEndpoint, 'https://idp.example.com/token');
        self::assertSame($client->getTokenStore(), $store);
        self::assertSame($store, $client->getTokenStore());
    }

    public function testRefreshTokenWithoutNewRefreshTokenKeepsOldAndPersistsOnce(): void
    {
        $http = new FakeHttpClient();
        $store = new class () implements \Renesans\OAuth2\Client\TokenStoreInterface {
            public int $saves = 0;

            private ?OAuth2Token $token = null;

            public function get(string $key = 'default'): ?OAuth2Token
            {
                return $this->token;
            }

            public function save(OAuth2Token $token, string $key = 'default'): void
            {
                $this->saves++;
                $this->token = $token;
            }

            public function clear(string $key = 'default'): void
            {
                $this->token = null;
            }
        };
        $client = new OAuth2Client($this->options(), $http, tokenStore: $store);
        $http->enqueue($this->jsonResponse(200, [
            'access_token' => 'new-access',
            'expires_in' => 3600,
        ]));

        $token = $client->refreshToken(new OAuth2Token('old-access', 'Bearer', 'old-refresh', null, ['openid']));

        self::assertSame('old-refresh', $token->refreshToken);
        self::assertSame(1, $store->saves);
        self::assertSame($token, $store->get());
    }
}
