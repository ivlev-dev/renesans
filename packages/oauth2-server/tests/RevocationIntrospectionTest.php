<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\OAuth2\Server\ServerOptions;
use Renesans\OAuth2\Server\Tests\Support\OAuthTestCase;

final class RevocationIntrospectionTest extends OAuthTestCase
{
    #[Test]
    public function introspectionReturnsActiveAccessTokenMetadata(): void
    {
        $options = new ServerOptions(
            clock: $this->clock(),
            issuer: 'https://auth.example.com',
            introspectionClients: ['web-app'],
        );
        [$server, $clients, $codes, $accessTokens, $refreshTokens, ] = $this->createDefaults($options);
        $auth = $this->authorizationEndpoint($clients, $codes, $options);
        $token = $server->tokenEndpoint();
        $tokens = $this->issueTokensViaCodeFlow($token, $auth);
        $introspection = $this->introspectionEndpoint($clients, $accessTokens, $refreshTokens, $options);

        $response = $introspection->handle($this->tokenRequest([
            'token' => (string) $tokens['access_token'],
            'token_type_hint' => 'access_token',
        ], 'web-app', 'app-secret'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertSame('no-cache', $response->getHeaderLine('Pragma'));
        self::assertStringContainsString('application/json', $response->getHeaderLine('Content-Type'));

        $body = $this->decodeJson($response);
        self::assertTrue($body['active']);
        self::assertSame('openid profile', $body['scope']);
        self::assertSame('web-app', $body['client_id']);
        self::assertSame('user-1', $body['sub']);
        self::assertSame('user-1', $body['username']);
        self::assertSame('Bearer', $body['token_type']);
        self::assertSame($this->now + 3600, $body['exp']);
        self::assertSame($this->now, $body['iat']);
        self::assertSame($this->now, $body['nbf']);
        self::assertSame('https://auth.example.com', $body['iss']);
        self::assertSame('https://auth.example.com', $body['aud']);
        self::assertArrayNotHasKey('jti', $body);
    }

    #[Test]
    public function introspectionSupportsRefreshTokensAndHints(): void
    {
        $options = new ServerOptions(clock: $this->clock(), introspectionClients: ['web-app']);
        [$server, $clients, $codes, $accessTokens, $refreshTokens, ] = $this->createDefaults($options);
        $auth = $this->authorizationEndpoint($clients, $codes, $options);
        $token = $server->tokenEndpoint();
        $tokens = $this->issueTokensViaCodeFlow($token, $auth);
        $introspection = $this->introspectionEndpoint($clients, $accessTokens, $refreshTokens, $options);

        $refresh = $introspection->handle($this->tokenRequest([
            'token' => (string) $tokens['refresh_token'],
            'token_type_hint' => 'refresh_token',
        ], 'web-app', 'app-secret'));
        self::assertSame(200, $refresh->getStatusCode());
        $refreshBody = $this->decodeJson($refresh);
        self::assertTrue($refreshBody['active']);
        self::assertSame('openid profile', $refreshBody['scope']);
        self::assertSame('web-app', $refreshBody['client_id']);
        self::assertSame('user-1', $refreshBody['sub']);
        self::assertSame('user-1', $refreshBody['username']);
        self::assertSame($this->now + 2592000, $refreshBody['exp']);
        self::assertSame($this->now, $refreshBody['iat']);
        self::assertArrayNotHasKey('token_type', $refreshBody);

        $wrongHint = $introspection->handle($this->tokenRequest([
            'token' => (string) $tokens['refresh_token'],
            'token_type_hint' => 'access_token',
        ], 'web-app', 'app-secret'));
        self::assertTrue($this->decodeJson($wrongHint)['active']);

        $accessWithRefreshHint = $introspection->handle($this->tokenRequest([
            'token' => (string) $tokens['access_token'],
            'token_type_hint' => 'refresh_token',
        ], 'web-app', 'app-secret'));
        self::assertTrue($this->decodeJson($accessWithRefreshHint)['active']);

        $unknownHint = $introspection->handle($this->tokenRequest([
            'token' => (string) $tokens['access_token'],
            'token_type_hint' => 'custom_hint',
        ], 'web-app', 'app-secret'));
        self::assertTrue($this->decodeJson($unknownHint)['active']);
    }

    #[Test]
    public function introspectionReturnsInactiveForUnknownExpiredAndRevokedTokens(): void
    {
        $options = new ServerOptions(clock: $this->clock(), introspectionClients: ['web-app']);
        [$server, $clients, $codes, $accessTokens, $refreshTokens, ] = $this->createDefaults($options);
        $auth = $this->authorizationEndpoint($clients, $codes, $options);
        $token = $server->tokenEndpoint();
        $tokens = $this->issueTokensViaCodeFlow($token, $auth);
        $introspection = $this->introspectionEndpoint($clients, $accessTokens, $refreshTokens, $options);

        $unknown = $introspection->handle($this->tokenRequest([
            'token' => 'does-not-exist',
        ], 'web-app', 'app-secret'));
        self::assertSame(200, $unknown->getStatusCode());
        self::assertSame(['active' => false], $this->decodeJson($unknown));

        $this->now += 3601;
        $expired = $introspection->handle($this->tokenRequest([
            'token' => (string) $tokens['access_token'],
        ], 'web-app', 'app-secret'));
        self::assertSame(['active' => false], $this->decodeJson($expired));

        $stillValidRefresh = $introspection->handle($this->tokenRequest([
            'token' => (string) $tokens['refresh_token'],
            'token_type_hint' => 'refresh_token',
        ], 'web-app', 'app-secret'));
        self::assertTrue($this->decodeJson($stillValidRefresh)['active']);
    }

    #[Test]
    public function introspectionDeniesByDefaultWithoutAllowlist(): void
    {
        $defaultOptions = new ServerOptions(clock: $this->clock());
        [$server, $clients, $codes, $accessTokens, $refreshTokens, ] = $this->createDefaults($defaultOptions);
        $auth = $this->authorizationEndpoint($clients, $codes, $defaultOptions);
        $token = $server->tokenEndpoint();
        $tokens = $this->issueTokensViaCodeFlow($token, $auth);
        $introspection = $this->introspectionEndpoint($clients, $accessTokens, $refreshTokens, $defaultOptions);

        $forbidden = $introspection->handle($this->tokenRequest([
            'token' => (string) $tokens['access_token'],
        ], 'web-app', 'app-secret'));
        self::assertSame(403, $forbidden->getStatusCode());
        self::assertSame('unauthorized_client', $this->decodeJson($forbidden)['error']);

        $emptyOptions = new ServerOptions(clock: $this->clock(), introspectionClients: []);
        $emptyIntrospection = $this->introspectionEndpoint($clients, $accessTokens, $refreshTokens, $emptyOptions);
        $emptyForbidden = $emptyIntrospection->handle($this->tokenRequest([
            'token' => (string) $tokens['access_token'],
        ], 'web-app', 'app-secret'));
        self::assertSame(403, $emptyForbidden->getStatusCode());
        self::assertSame('unauthorized_client', $this->decodeJson($emptyForbidden)['error']);
    }

    #[Test]
    public function introspectionErrorsAndTrustedClientRestriction(): void
    {
        $options = new ServerOptions(
            clock: $this->clock(),
            introspectionClients: ['service'],
            introspectionAllowCrossClient: true,
        );
        [$server, $clients, $codes, $accessTokens, $refreshTokens, ] = $this->createDefaults($options);
        $auth = $this->authorizationEndpoint($clients, $codes, $options);
        $token = $server->tokenEndpoint();
        $tokens = $this->issueTokensViaCodeFlow($token, $auth);
        $introspection = $this->introspectionEndpoint($clients, $accessTokens, $refreshTokens, $options);

        $forbidden = $introspection->handle($this->tokenRequest([
            'token' => (string) $tokens['access_token'],
        ], 'web-app', 'app-secret'));
        self::assertSame(403, $forbidden->getStatusCode());
        self::assertSame('unauthorized_client', $this->decodeJson($forbidden)['error']);

        $trusted = $introspection->handle($this->tokenRequest([
            'token' => (string) $tokens['access_token'],
        ], 'service', 'service-secret'));
        self::assertSame(200, $trusted->getStatusCode());
        self::assertTrue($this->decodeJson($trusted)['active']);

        $missingToken = $introspection->handle($this->tokenRequest([], 'service', 'service-secret'));
        self::assertSame(400, $missingToken->getStatusCode());
        self::assertSame('invalid_request', $this->decodeJson($missingToken)['error']);

        $invalidClient = $introspection->handle($this->tokenRequest([
            'token' => (string) $tokens['access_token'],
        ], 'service', 'wrong'));
        self::assertSame(401, $invalidClient->getStatusCode());
        self::assertSame('invalid_client', $this->decodeJson($invalidClient)['error']);
        self::assertSame('Basic realm="oauth2"', $invalidClient->getHeaderLine('WWW-Authenticate'));
    }

    #[Test]
    public function revocationRevokesAccessTokens(): void
    {
        $options = new ServerOptions(clock: $this->clock(), introspectionClients: ['web-app']);
        [$server, $clients, $codes, $accessTokens, $refreshTokens, ] = $this->createDefaults($options);
        $auth = $this->authorizationEndpoint($clients, $codes, $options);
        $token = $server->tokenEndpoint();
        $tokens = $this->issueTokensViaCodeFlow($token, $auth);
        $revocation = $this->revocationEndpoint($clients, $accessTokens, $refreshTokens, $options);
        $introspection = $this->introspectionEndpoint($clients, $accessTokens, $refreshTokens, $options);

        $response = $revocation->handle($this->tokenRequest([
            'token' => (string) $tokens['access_token'],
            'token_type_hint' => 'access_token',
        ], 'web-app', 'app-secret'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('', (string) $response->getBody());
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertSame('no-cache', $response->getHeaderLine('Pragma'));

        $introspected = $introspection->handle($this->tokenRequest([
            'token' => (string) $tokens['access_token'],
        ], 'web-app', 'app-secret'));
        self::assertSame(['active' => false], $this->decodeJson($introspected));

        $stillValidRefresh = $introspection->handle($this->tokenRequest([
            'token' => (string) $tokens['refresh_token'],
            'token_type_hint' => 'refresh_token',
        ], 'web-app', 'app-secret'));
        self::assertTrue($this->decodeJson($stillValidRefresh)['active']);
    }

    #[Test]
    public function revocationRevokesRefreshTokenAndAssociatedAccessTokens(): void
    {
        $options = new ServerOptions(clock: $this->clock(), introspectionClients: ['web-app']);
        [$server, $clients, $codes, $accessTokens, $refreshTokens, ] = $this->createDefaults($options);
        $auth = $this->authorizationEndpoint($clients, $codes, $options);
        $token = $server->tokenEndpoint();
        $tokens = $this->issueTokensViaCodeFlow($token, $auth);
        $revocation = $this->revocationEndpoint($clients, $accessTokens, $refreshTokens, $options);
        $introspection = $this->introspectionEndpoint($clients, $accessTokens, $refreshTokens, $options);

        $response = $revocation->handle($this->tokenRequest([
            'token' => (string) $tokens['refresh_token'],
            'token_type_hint' => 'refresh_token',
        ], 'web-app', 'app-secret'));
        self::assertSame(200, $response->getStatusCode());

        $refreshCheck = $introspection->handle($this->tokenRequest([
            'token' => (string) $tokens['refresh_token'],
            'token_type_hint' => 'refresh_token',
        ], 'web-app', 'app-secret'));
        self::assertSame(['active' => false], $this->decodeJson($refreshCheck));

        $accessCheck = $introspection->handle($this->tokenRequest([
            'token' => (string) $tokens['access_token'],
            'token_type_hint' => 'access_token',
        ], 'web-app', 'app-secret'));
        self::assertSame(['active' => false], $this->decodeJson($accessCheck));
    }

    #[Test]
    public function revocationSupportsHintFallbackAndAlwaysReturns200ForUnknownTokens(): void
    {
        $options = new ServerOptions(clock: $this->clock(), introspectionClients: ['web-app']);
        [$server, $clients, $codes, $accessTokens, $refreshTokens, ] = $this->createDefaults($options);
        $auth = $this->authorizationEndpoint($clients, $codes, $options);
        $token = $server->tokenEndpoint();
        $revocation = $this->revocationEndpoint($clients, $accessTokens, $refreshTokens, $options);
        $introspection = $this->introspectionEndpoint($clients, $accessTokens, $refreshTokens, $options);

        $firstPair = $this->issueTokensViaCodeFlow($token, $auth);
        $fallback = $revocation->handle($this->tokenRequest([
            'token' => (string) $firstPair['access_token'],
            'token_type_hint' => 'refresh_token',
        ], 'web-app', 'app-secret'));
        self::assertSame(200, $fallback->getStatusCode());
        $check = $introspection->handle($this->tokenRequest([
            'token' => (string) $firstPair['access_token'],
        ], 'web-app', 'app-secret'));
        self::assertSame(['active' => false], $this->decodeJson($check));

        $secondPair = $this->issueTokensViaCodeFlow($token, $auth);
        $fallbackRefresh = $revocation->handle($this->tokenRequest([
            'token' => (string) $secondPair['refresh_token'],
            'token_type_hint' => 'access_token',
        ], 'web-app', 'app-secret'));
        self::assertSame(200, $fallbackRefresh->getStatusCode());
        $checkRefresh = $introspection->handle($this->tokenRequest([
            'token' => (string) $secondPair['refresh_token'],
            'token_type_hint' => 'refresh_token',
        ], 'web-app', 'app-secret'));
        self::assertSame(['active' => false], $this->decodeJson($checkRefresh));

        $unknown = $revocation->handle($this->tokenRequest([
            'token' => 'unknown-token',
        ], 'web-app', 'app-secret'));
        self::assertSame(200, $unknown->getStatusCode());
        self::assertSame('', (string) $unknown->getBody());
    }

    #[Test]
    public function revocationIgnoresTokensOfOtherClientsAndValidatesInput(): void
    {
        $options = new ServerOptions(clock: $this->clock(), introspectionClients: ['web-app']);
        [$server, $clients, $codes, $accessTokens, $refreshTokens, ] = $this->createDefaults($options);
        $auth = $this->authorizationEndpoint($clients, $codes, $options);
        $token = $server->tokenEndpoint();
        $tokens = $this->issueTokensViaCodeFlow($token, $auth);
        $revocation = $this->revocationEndpoint($clients, $accessTokens, $refreshTokens, $options);
        $introspection = $this->introspectionEndpoint($clients, $accessTokens, $refreshTokens, $options);

        $otherClient = $revocation->handle($this->tokenRequest([
            'token' => (string) $tokens['access_token'],
        ], 'service', 'service-secret'));
        self::assertSame(200, $otherClient->getStatusCode());

        $stillActive = $introspection->handle($this->tokenRequest([
            'token' => (string) $tokens['access_token'],
        ], 'web-app', 'app-secret'));
        self::assertTrue($this->decodeJson($stillActive)['active']);

        $missingToken = $revocation->handle($this->tokenRequest([], 'web-app', 'app-secret'));
        self::assertSame(400, $missingToken->getStatusCode());
        self::assertSame('invalid_request', $this->decodeJson($missingToken)['error']);

        $invalidClient = $revocation->handle($this->tokenRequest([
            'token' => (string) $tokens['access_token'],
        ], 'web-app', 'wrong'));
        self::assertSame(401, $invalidClient->getStatusCode());
        self::assertSame('invalid_client', $this->decodeJson($invalidClient)['error']);
        self::assertSame('Basic realm="oauth2"', $invalidClient->getHeaderLine('WWW-Authenticate'));

        $get = $revocation->handle(new \Renesans\Http\Message\ServerRequest('GET', 'https://auth.example.com/revoke'));
        self::assertSame(400, $get->getStatusCode());
        self::assertSame('invalid_request', $this->decodeJson($get)['error']);
    }
}
