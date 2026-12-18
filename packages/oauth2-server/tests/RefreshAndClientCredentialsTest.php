<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Server\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\OAuth2\Server\ServerOptions;
use Renesans\OAuth2\Server\Tests\Support\OAuthTestCase;

final class RefreshAndClientCredentialsTest extends OAuthTestCase
{
    #[Test]
    public function refreshTokenRotationIssuesNewTokensAndRevokesOld(): void
    {
        [$server, $clients, $codes, , , $options] = $this->createDefaults();
        $auth = $this->authorizationEndpoint($clients, $codes, $options);
        $token = $server->tokenEndpoint();
        $tokens = $this->issueTokensViaCodeFlow($token, $auth);
        $oldRefresh = (string) $tokens['refresh_token'];

        $response = $token->handle($this->tokenRequest([
            'grant_type' => 'refresh_token',
            'refresh_token' => $oldRefresh,
        ], 'web-app', 'app-secret'));

        self::assertSame(200, $response->getStatusCode());
        $body = $this->decodeJson($response);
        self::assertIsString($body['access_token']);
        self::assertNotSame($tokens['access_token'], $body['access_token']);
        self::assertIsString($body['refresh_token']);
        self::assertNotSame($oldRefresh, $body['refresh_token']);
        self::assertSame('openid profile', $body['scope']);
        self::assertSame('Bearer', $body['token_type']);

        $oldToken = $server->refreshTokens()->findByToken($oldRefresh);
        self::assertNotNull($oldToken);
        self::assertTrue($oldToken->isRevoked());
        $newToken = $server->refreshTokens()->findByToken($body['refresh_token']);
        self::assertNotNull($newToken);
        self::assertFalse($newToken->isRevoked());
        self::assertSame($oldToken->familyId, $newToken->familyId);
        self::assertSame($oldToken->tokenHash, $newToken->parentTokenHash);
    }

    #[Test]
    public function refreshTokenReuseDetectionRevokesFamily(): void
    {
        [$server, $clients, $codes, , , $options] = $this->createDefaults();
        $auth = $this->authorizationEndpoint($clients, $codes, $options);
        $token = $server->tokenEndpoint();
        $tokens = $this->issueTokensViaCodeFlow($token, $auth);
        $oldRefresh = (string) $tokens['refresh_token'];

        $first = $token->handle($this->tokenRequest([
            'grant_type' => 'refresh_token',
            'refresh_token' => $oldRefresh,
        ], 'web-app', 'app-secret'));
        self::assertSame(200, $first->getStatusCode());
        $newRefresh = (string) $this->decodeJson($first)['refresh_token'];

        $replay = $token->handle($this->tokenRequest([
            'grant_type' => 'refresh_token',
            'refresh_token' => $oldRefresh,
        ], 'web-app', 'app-secret'));
        self::assertSame(400, $replay->getStatusCode());
        self::assertSame('invalid_grant', $this->decodeJson($replay)['error']);

        $current = $server->refreshTokens()->findByToken($newRefresh);
        self::assertNotNull($current);
        self::assertTrue($current->isRevoked());

        $afterReuse = $token->handle($this->tokenRequest([
            'grant_type' => 'refresh_token',
            'refresh_token' => $newRefresh,
        ], 'web-app', 'app-secret'));
        self::assertSame(400, $afterReuse->getStatusCode());
        self::assertSame('invalid_grant', $this->decodeJson($afterReuse)['error']);
    }

    #[Test]
    public function refreshTokenScopeCanBeNarrowedButNotExpanded(): void
    {
        [$server, $clients, $codes, , , $options] = $this->createDefaults();
        $auth = $this->authorizationEndpoint($clients, $codes, $options);
        $token = $server->tokenEndpoint();
        $tokens = $this->issueTokensViaCodeFlow($token, $auth, [
            'scope' => 'openid profile email',
        ]);
        $refresh = (string) $tokens['refresh_token'];

        $narrowed = $token->handle($this->tokenRequest([
            'grant_type' => 'refresh_token',
            'refresh_token' => $refresh,
            'scope' => 'profile',
        ], 'web-app', 'app-secret'));

        self::assertSame(200, $narrowed->getStatusCode());
        $body = $this->decodeJson($narrowed);
        self::assertSame('profile', $body['scope']);
        $access = $server->accessTokens()->findByToken((string) $body['access_token']);
        self::assertNotNull($access);
        self::assertSame('profile', $access->scopes->toString());

        $expanded = $token->handle($this->tokenRequest([
            'grant_type' => 'refresh_token',
            'refresh_token' => (string) $body['refresh_token'],
            'scope' => 'openid profile',
        ], 'web-app', 'app-secret'));

        self::assertSame(400, $expanded->getStatusCode());
        self::assertSame('invalid_scope', $this->decodeJson($expanded)['error']);

        $exceedsClient = $token->handle($this->tokenRequest([
            'grant_type' => 'refresh_token',
            'refresh_token' => (string) $body['refresh_token'],
            'scope' => 'admin',
        ], 'web-app', 'app-secret'));

        self::assertSame(400, $exceedsClient->getStatusCode());
        self::assertSame('invalid_scope', $this->decodeJson($exceedsClient)['error']);
    }

    #[Test]
    public function refreshTokenRejectsUnknownExpiredWrongClientAndMissing(): void
    {
        [$server, $clients, $codes, , , $options] = $this->createDefaults();
        $auth = $this->authorizationEndpoint($clients, $codes, $options);
        $token = $server->tokenEndpoint();
        $tokens = $this->issueTokensViaCodeFlow($token, $auth);
        $refresh = (string) $tokens['refresh_token'];

        $unknown = $token->handle($this->tokenRequest([
            'grant_type' => 'refresh_token',
            'refresh_token' => 'unknown-token',
        ], 'web-app', 'app-secret'));
        self::assertSame(400, $unknown->getStatusCode());
        self::assertSame('invalid_grant', $this->decodeJson($unknown)['error']);

        $missing = $token->handle($this->tokenRequest([
            'grant_type' => 'refresh_token',
        ], 'web-app', 'app-secret'));
        self::assertSame(400, $missing->getStatusCode());
        self::assertSame('invalid_request', $this->decodeJson($missing)['error']);

        $wrongClient = $token->handle($this->formPost([
            'grant_type' => 'refresh_token',
            'refresh_token' => $refresh,
            'client_id' => 'spa',
        ]));
        self::assertSame(400, $wrongClient->getStatusCode());
        self::assertSame('invalid_grant', $this->decodeJson($wrongClient)['error']);

        $this->now += 2592001;

        $expired = $token->handle($this->tokenRequest([
            'grant_type' => 'refresh_token',
            'refresh_token' => $refresh,
        ], 'web-app', 'app-secret'));
        self::assertSame(400, $expired->getStatusCode());
        self::assertSame('invalid_grant', $this->decodeJson($expired)['error']);
    }

    #[Test]
    public function refreshRotationCanBeDisabled(): void
    {
        $options = new ServerOptions(clock: $this->clock(), enableRefreshRotation: false);
        [$server, $clients, $codes, , , ] = $this->createDefaults($options);
        $auth = $this->authorizationEndpoint($clients, $codes, $options);
        $token = $server->tokenEndpoint();
        $tokens = $this->issueTokensViaCodeFlow($token, $auth);
        $refresh = (string) $tokens['refresh_token'];

        $first = $token->handle($this->tokenRequest([
            'grant_type' => 'refresh_token',
            'refresh_token' => $refresh,
        ], 'web-app', 'app-secret'));
        self::assertSame(200, $first->getStatusCode());

        $old = $server->refreshTokens()->findByToken($refresh);
        self::assertNotNull($old);
        self::assertFalse($old->isRevoked());

        $second = $token->handle($this->tokenRequest([
            'grant_type' => 'refresh_token',
            'refresh_token' => $refresh,
        ], 'web-app', 'app-secret'));
        self::assertSame(200, $second->getStatusCode());
    }

    #[Test]
    public function clientCredentialsGrantIssuesAccessTokenOnlyWithinClientScopes(): void
    {
        [$server] = $this->createDefaults();
        $token = $server->tokenEndpoint();

        $response = $token->handle($this->tokenRequest([
            'grant_type' => 'client_credentials',
            'scope' => 'read write',
        ], 'service', 'service-secret'));

        self::assertSame(200, $response->getStatusCode());
        $body = $this->decodeJson($response);
        self::assertIsString($body['access_token']);
        self::assertSame('Bearer', $body['token_type']);
        self::assertSame(3600, $body['expires_in']);
        self::assertSame('read write', $body['scope']);
        self::assertArrayNotHasKey('refresh_token', $body);

        $access = $server->accessTokens()->findByToken((string) $body['access_token']);
        self::assertNotNull($access);
        self::assertNull($access->userId);
        self::assertSame('service', $access->clientId);
        self::assertSame('service', $access->subject());

        $defaultScope = $token->handle($this->tokenRequest([
            'grant_type' => 'client_credentials',
        ], 'service', 'service-secret'));
        self::assertSame(200, $defaultScope->getStatusCode());
        self::assertSame('read write admin', $this->decodeJson($defaultScope)['scope']);

        $exceeds = $token->handle($this->tokenRequest([
            'grant_type' => 'client_credentials',
            'scope' => 'read admin extra',
        ], 'service', 'service-secret'));
        self::assertSame(400, $exceeds->getStatusCode());
        self::assertSame('invalid_scope', $this->decodeJson($exceeds)['error']);

        $invalidScope = $token->handle($this->tokenRequest([
            'grant_type' => 'client_credentials',
            'scope' => 'bad,scope',
        ], 'service', 'service-secret'));
        self::assertSame(400, $invalidScope->getStatusCode());
        self::assertSame('invalid_scope', $this->decodeJson($invalidScope)['error']);
    }

    #[Test]
    public function clientCredentialsRejectsPublicClientsAndUnauthorizedGrants(): void
    {
        [$server] = $this->createDefaults();
        $token = $server->tokenEndpoint();

        $public = $token->handle($this->formPost([
            'grant_type' => 'client_credentials',
            'client_id' => 'spa',
        ]));
        self::assertSame(401, $public->getStatusCode());
        self::assertSame('invalid_client', $this->decodeJson($public)['error']);
        self::assertStringContainsString('Basic', $public->getHeaderLine('WWW-Authenticate'));

        $notAllowed = $token->handle($this->tokenRequest([
            'grant_type' => 'client_credentials',
        ], 'web-app', 'app-secret'));
        self::assertSame(400, $notAllowed->getStatusCode());
        self::assertSame('unauthorized_client', $this->decodeJson($notAllowed)['error']);

        $unsupported = $token->handle($this->tokenRequest([
            'grant_type' => 'password',
        ], 'web-app', 'app-secret'));
        self::assertSame(400, $unsupported->getStatusCode());
        self::assertSame('unsupported_grant_type', $this->decodeJson($unsupported)['error']);

        $missingGrant = $token->handle($this->tokenRequest([], 'web-app', 'app-secret'));
        self::assertSame(400, $missingGrant->getStatusCode());
        self::assertSame('invalid_request', $this->decodeJson($missingGrant)['error']);

        $authCodeNotAllowed = $token->handle($this->tokenRequest([
            'grant_type' => 'authorization_code',
            'code' => 'abc',
            'redirect_uri' => 'https://service.example/cb',
        ], 'service', 'service-secret'));
        self::assertSame(400, $authCodeNotAllowed->getStatusCode());
        self::assertSame('unauthorized_client', $this->decodeJson($authCodeNotAllowed)['error']);
    }
}
