<?php

declare(strict_types=1);

namespace Renesans\Oidc\Tests\Provider;

use PHPUnit\Framework\Attributes\Test;
use Renesans\Http\Message\ServerRequest;
use Renesans\Jwt\Algorithm;
use Renesans\OAuth2\Server\Model\AuthorizationCode;
use Renesans\OAuth2\Server\Model\RefreshToken;
use Renesans\OAuth2\Server\Model\ScopeSet;
use Renesans\OAuth2\Server\ServerOptions;
use Renesans\OAuth2\Server\Store\InMemoryAccessTokenStore;
use Renesans\OAuth2\Server\Store\InMemoryRefreshTokenStore;
use Renesans\OAuth2\Server\Token\TokenService;
use Renesans\Oidc\Provider\IdTokenIssuer;
use Renesans\Oidc\Provider\InMemoryUserInfoProvider;
use Renesans\Oidc\Provider\OidcIdTokenProvider;
use Renesans\Oidc\Provider\UserInfoHandler;
use Renesans\Oidc\Provider\UserInfoProviderInterface;
use Renesans\Oidc\Tests\Support\OidcTestCase;

final class UserInfoAndIdTokenProviderTest extends OidcTestCase
{
    /**
     * @param list<string> $scopes
     */
    private function issueToken(
        InMemoryAccessTokenStore $store,
        array $scopes = ['openid', 'profile', 'email'],
        ?string $userId = 'user-1',
        string $clientId = 'client-1',
        int $ttl = 3600,
    ): string {
        $options = new ServerOptions(
            issuer: 'https://op.example.com',
            accessTokenTtl: $ttl,
            allowedScopes: ['openid', 'profile', 'email', 'read'],
            clock: $this->clock(),
        );
        $service = new TokenService($store, new InMemoryRefreshTokenStore($this->clock()), $options);

        return $service->issueAccessToken($clientId, $userId, ScopeSet::fromArray($scopes))->value;
    }

    #[Test]
    public function userInfoHandlerReturnsClaimsForGetAndPost(): void
    {
        $store = new InMemoryAccessTokenStore($this->clock());
        $token = $this->issueToken($store);
        $userProvider = new InMemoryUserInfoProvider([
            'user-1' => ['name' => 'Alice', 'email' => 'alice@example.com'],
        ]);
        $handler = new UserInfoHandler($store, new ServerOptions(clock: $this->clock()), $userProvider);
        $url = 'https://op.example.com/userinfo';

        $response = $handler->handle(new ServerRequest('GET', $url, ['Authorization' => 'Bearer ' . $token]));
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json; charset=utf-8', $response->getHeaderLine('Content-Type'));
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertSame('no-cache', $response->getHeaderLine('Pragma'));
        $claims = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('user-1', $claims['sub']);
        self::assertSame('Alice', $claims['name']);
        self::assertSame('alice@example.com', $claims['email']);

        $postHeader = $handler->handle(new ServerRequest('POST', $url, [
            'Authorization' => 'Bearer ' . $token,
            'Content-Type' => 'application/x-www-form-urlencoded',
        ]));
        self::assertSame(200, $postHeader->getStatusCode());

        $postBody = $handler->handle(new ServerRequest(
            'POST',
            $url,
            ['Content-Type' => 'application/x-www-form-urlencoded'],
            http_build_query(['access_token' => $token]),
        ));
        self::assertSame(200, $postBody->getStatusCode());
        self::assertSame('user-1', json_decode((string) $postBody->getBody(), true, 512, JSON_THROW_ON_ERROR)['sub']);
    }

    #[Test]
    public function userInfoHandlerFiltersClaimsByTokenScopes(): void
    {
        $store = new InMemoryAccessTokenStore($this->clock());
        $provider = new InMemoryUserInfoProvider([
            'user-1' => ['name' => 'Alice', 'email' => 'alice@example.com', 'email_verified' => true],
        ]);
        $handler = new UserInfoHandler($store, new ServerOptions(clock: $this->clock()), $provider);
        $url = 'https://op.example.com/userinfo';

        $profileToken = $this->issueToken($store, ['openid', 'profile']);
        $profileResponse = $handler->handle(new ServerRequest('GET', $url, ['Authorization' => 'Bearer ' . $profileToken]));
        $profileClaims = json_decode((string) $profileResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('user-1', $profileClaims['sub']);
        self::assertSame('Alice', $profileClaims['name']);
        self::assertArrayNotHasKey('email', $profileClaims);

        $emailToken = $this->issueToken($store, ['openid', 'email']);
        $emailResponse = $handler->handle(new ServerRequest('GET', $url, ['Authorization' => 'Bearer ' . $emailToken]));
        $emailClaims = json_decode((string) $emailResponse->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('user-1', $emailClaims['sub']);
        self::assertSame('alice@example.com', $emailClaims['email']);
        self::assertTrue($emailClaims['email_verified']);
        self::assertArrayNotHasKey('name', $emailClaims);

        $openIdToken = $this->issueToken($store, ['openid']);
        $openIdResponse = $handler->handle(new ServerRequest('GET', $url, ['Authorization' => 'Bearer ' . $openIdToken]));
        self::assertSame(
            ['sub' => 'user-1'],
            json_decode((string) $openIdResponse->getBody(), true, 512, JSON_THROW_ON_ERROR),
        );
    }

    #[Test]
    public function userInfoHandlerPassesSubjectScopesAndContextToProvider(): void
    {
        $store = new InMemoryAccessTokenStore($this->clock());
        $token = $this->issueToken($store, ['openid', 'profile'], 'user-7', 'client-3');
        $provider = new class () implements UserInfoProviderInterface {
            /** @var list<string> */
            public array $scopes = [];

            /** @var array<string, mixed> */
            public array $context = [];

            public function getClaims(string $subject, array $scopes, array $context = []): array
            {
                $this->scopes = $scopes;
                $this->context = $context;

                return ['sub' => 'spoofed', 'custom' => 'value'];
            }
        };
        $handler = new UserInfoHandler($store, new ServerOptions(clock: $this->clock()), $provider);
        $response = $handler->handle(new ServerRequest('GET', 'https://op.example.com/userinfo', [
            'Authorization' => 'Bearer ' . $token,
        ]));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['openid', 'profile'], $provider->scopes);
        self::assertSame(['clientId' => 'client-3'], $provider->context);
        $claims = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('user-7', $claims['sub']);
        self::assertSame('value', $claims['custom']);
    }

    #[Test]
    public function userInfoHandlerRejectsMissingMalformedAndInvalidTokens(): void
    {
        $store = new InMemoryAccessTokenStore($this->clock());
        $valid = $this->issueToken($store);
        $handler = new UserInfoHandler($store, new ServerOptions(clock: $this->clock()), new InMemoryUserInfoProvider());
        $url = 'https://op.example.com/userinfo';

        $missing = $handler->handle(new ServerRequest('GET', $url));
        self::assertSame(401, $missing->getStatusCode());
        self::assertSame('no-store', $missing->getHeaderLine('Cache-Control'));
        self::assertStringContainsString('Bearer', $missing->getHeaderLine('WWW-Authenticate'));
        self::assertStringContainsString('error="invalid_request"', $missing->getHeaderLine('WWW-Authenticate'));
        self::assertSame('invalid_request', json_decode((string) $missing->getBody(), true, 512, JSON_THROW_ON_ERROR)['error']);

        $malformed = $handler->handle(new ServerRequest('GET', $url, ['Authorization' => 'Basic abc']));
        self::assertSame(401, $malformed->getStatusCode());
        self::assertSame('invalid_request', json_decode((string) $malformed->getBody(), true, 512, JSON_THROW_ON_ERROR)['error']);

        $multipleHeaders = $handler->handle(new ServerRequest('GET', $url, [
            'Authorization' => ['Bearer ' . $valid, 'Bearer ' . $valid],
        ]));
        self::assertSame(401, $multipleHeaders->getStatusCode());

        $invalid = $handler->handle(new ServerRequest('GET', $url, ['Authorization' => 'Bearer unknown-token']));
        self::assertSame(401, $invalid->getStatusCode());
        self::assertStringContainsString('error="invalid_token"', $invalid->getHeaderLine('WWW-Authenticate'));
        self::assertSame('invalid_token', json_decode((string) $invalid->getBody(), true, 512, JSON_THROW_ON_ERROR)['error']);

        $expired = $this->issueToken($store, ttl: 5);
        $this->now += 10;
        $expiredResponse = $handler->handle(new ServerRequest('GET', $url, ['Authorization' => 'Bearer ' . $expired]));
        self::assertSame(401, $expiredResponse->getStatusCode());
        self::assertSame('invalid_token', json_decode((string) $expiredResponse->getBody(), true, 512, JSON_THROW_ON_ERROR)['error']);
    }

    #[Test]
    public function userInfoHandlerRequiresOpenIdScopeAndEndUserSubject(): void
    {
        $store = new InMemoryAccessTokenStore($this->clock());
        $noOpenId = $this->issueToken($store, ['profile']);
        $clientToken = $this->issueToken($store, ['openid'], null, 'client-1');
        $handler = new UserInfoHandler($store, new ServerOptions(clock: $this->clock()), new InMemoryUserInfoProvider());
        $url = 'https://op.example.com/userinfo';

        $response = $handler->handle(new ServerRequest('GET', $url, ['Authorization' => 'Bearer ' . $noOpenId]));
        self::assertSame(403, $response->getStatusCode());
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertStringContainsString('error="insufficient_scope"', $response->getHeaderLine('WWW-Authenticate'));
        self::assertStringContainsString('scope="openid"', $response->getHeaderLine('WWW-Authenticate'));
        self::assertSame('insufficient_scope', json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR)['error']);

        $clientResponse = $handler->handle(new ServerRequest('GET', $url, ['Authorization' => 'Bearer ' . $clientToken]));
        self::assertSame(401, $clientResponse->getStatusCode());
        self::assertSame('invalid_token', json_decode((string) $clientResponse->getBody(), true, 512, JSON_THROW_ON_ERROR)['error']);
    }

    #[Test]
    public function userInfoHandlerRejectsConflictingTokenTransportsAndMethods(): void
    {
        $store = new InMemoryAccessTokenStore($this->clock());
        $token = $this->issueToken($store);
        $handler = new UserInfoHandler($store, new ServerOptions(clock: $this->clock()), new InMemoryUserInfoProvider());
        $url = 'https://op.example.com/userinfo';

        $conflict = $handler->handle(new ServerRequest(
            'POST',
            $url,
            [
                'Authorization' => 'Bearer ' . $token,
                'Content-Type' => 'application/x-www-form-urlencoded',
            ],
            http_build_query(['access_token' => $token]),
        ));
        self::assertSame(400, $conflict->getStatusCode());
        self::assertSame('invalid_request', json_decode((string) $conflict->getBody(), true, 512, JSON_THROW_ON_ERROR)['error']);

        $method = $handler->handle(new ServerRequest('PUT', $url, ['Authorization' => 'Bearer ' . $token]));
        self::assertSame(400, $method->getStatusCode());
        self::assertSame('GET, POST', $method->getHeaderLine('Allow'));
    }

    #[Test]
    public function idTokenIssuerUsesScopesCodeHashAndOriginalAuthTime(): void
    {
        $key = $this->rsaKey();
        $options = $this->providerOptions($key);
        $issuer = new IdTokenIssuer($options);

        $token = $issuer->issue(
            subject: 'user-1',
            clientId: 'client-1',
            scopes: ['openid'],
            accessToken: 'access',
            authTime: $this->now - 90,
            extraClaims: ['name' => 'Alice', 'email' => 'a@example.com', 'cnf' => ['jkt' => 'thumbprint']],
            code: 'auth-code',
        );
        $claims = $this->jwtManager($key)->validate($token)->getClaims();
        self::assertArrayNotHasKey('name', $claims);
        self::assertArrayNotHasKey('email', $claims);
        self::assertSame(['jkt' => 'thumbprint'], $claims['cnf']);
        self::assertSame($this->now - 90, $claims['auth_time']);
        self::assertSame($this->leftHalfHash(Algorithm::RS256, 'auth-code'), $claims['c_hash']);
        self::assertSame($this->leftHalfHash(Algorithm::RS256, 'access'), $claims['at_hash']);

        $profileToken = $issuer->issue(
            subject: 'user-1',
            clientId: 'client-1',
            scopes: ['openid', 'profile'],
            extraClaims: ['name' => 'Alice', 'email' => 'a@example.com'],
        );
        $profileClaims = $this->jwtManager($key)->validate($profileToken)->getClaims();
        self::assertSame('Alice', $profileClaims['name']);
        self::assertArrayNotHasKey('email', $profileClaims);

        $provider = new OidcIdTokenProvider($issuer);
        $refresh = new RefreshToken(
            tokenHash: 'hash',
            clientId: 'client-1',
            userId: 'user-1',
            scopes: ScopeSet::fromArray(['openid']),
            expiresAt: $this->now + 600,
            createdAt: $this->now - 300,
            familyId: 'family-1',
            authTime: $this->now - 120,
        );
        $refreshed = $provider->issueForRefresh($refresh, 'access-refresh');
        self::assertIsString($refreshed);
        self::assertSame($this->now - 120, $this->jwtManager($key)->validate($refreshed)->getClaim('auth_time'));
    }

    #[Test]
    public function idTokenProviderIssuesTokensForAuthorizationCodeAndRefresh(): void
    {
        $key = $this->rsaKey();
        $options = $this->providerOptions($key);
        $provider = new OidcIdTokenProvider(new IdTokenIssuer($options));

        $code = new AuthorizationCode(
            codeHash: 'hash',
            clientId: 'client-1',
            userId: 'user-1',
            redirectUri: 'https://client.example/callback',
            scopes: ScopeSet::fromArray(['openid', 'profile']),
            expiresAt: $this->now + 600,
            nonce: 'nonce-code',
            authTime: $this->now - 30,
            createdAt: $this->now,
        );

        $token = $provider->issueForAuthorizationCode($code, 'access-code', ['code' => 'raw-code']);
        self::assertIsString($token);
        $claims = $this->jwtManager($key)->validate($token)->getClaims();
        self::assertSame('user-1', $claims['sub']);
        self::assertSame('client-1', $claims['aud']);
        self::assertSame('nonce-code', $claims['nonce']);
        self::assertSame($this->now - 30, $claims['auth_time']);
        self::assertSame($this->leftHalfHash(Algorithm::RS256, 'access-code'), $claims['at_hash']);
        self::assertSame($this->leftHalfHash(Algorithm::RS256, 'raw-code'), $claims['c_hash']);

        $nonOidcCode = new AuthorizationCode(
            codeHash: 'hash',
            clientId: 'client-1',
            userId: 'user-1',
            redirectUri: 'https://client.example/callback',
            scopes: ScopeSet::fromArray(['profile']),
            expiresAt: $this->now + 600,
        );
        self::assertNull($provider->issueForAuthorizationCode($nonOidcCode, 'access'));

        $refresh = new RefreshToken(
            tokenHash: 'hash',
            clientId: 'client-1',
            userId: 'user-1',
            scopes: ScopeSet::fromArray(['openid', 'profile']),
            expiresAt: $this->now + 600,
            createdAt: $this->now,
            familyId: 'family-1',
        );
        $refreshedToken = $provider->issueForRefresh($refresh, 'access-refresh');
        self::assertIsString($refreshedToken);
        $refreshedClaims = $this->jwtManager($key)->validate($refreshedToken)->getClaims();
        self::assertSame('user-1', $refreshedClaims['sub']);
        self::assertArrayNotHasKey('nonce', $refreshedClaims);
        self::assertSame($this->leftHalfHash(Algorithm::RS256, 'access-refresh'), $refreshedClaims['at_hash']);

        $nonOidcRefresh = new RefreshToken(
            tokenHash: 'hash',
            clientId: 'client-1',
            userId: 'user-1',
            scopes: ScopeSet::fromArray(['profile']),
            expiresAt: $this->now + 600,
            createdAt: $this->now,
            familyId: 'family-2',
        );
        self::assertNull($provider->issueForRefresh($nonOidcRefresh, 'access'));

        $clientRefresh = new RefreshToken(
            tokenHash: 'hash',
            clientId: 'client-1',
            userId: null,
            scopes: ScopeSet::fromArray(['openid']),
            expiresAt: $this->now + 600,
            createdAt: $this->now,
            familyId: 'family-3',
        );
        self::assertNull($provider->issueForRefresh($clientRefresh, 'access'));
        self::assertIsString($provider->issueForAuthorizationCode($code, 'access', ['extra' => 'context']));
    }
}
