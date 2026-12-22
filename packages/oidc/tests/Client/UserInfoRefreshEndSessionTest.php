<?php

declare(strict_types=1);

namespace Renesans\Oidc\Tests\Client;

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Renesans\Oidc\Client\AddressFilteringHttpClientInterface;
use Renesans\Oidc\Client\NonRedirectingHttpClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Renesans\Jwt\Key\KeyInterface;
use Renesans\Oidc\Client\DiscoveryClient;
use Renesans\Oidc\Client\OidcAuthenticationResult;
use Renesans\Oidc\Client\OidcClaims;
use Renesans\Oidc\Client\OidcClient;
use Renesans\Oidc\Client\OidcToken;
use Renesans\Oidc\Exception\InvalidIdTokenException;
use Renesans\Oidc\Exception\OidcException;
use Renesans\Oidc\Exception\OidcProviderException;
use Renesans\Oidc\Exception\UserInfoException;
use Renesans\Oidc\Tests\Support\FakeHttpClient;
use Renesans\Oidc\Tests\Support\OidcTestCase;

final class UserInfoRefreshEndSessionTest extends OidcTestCase
{
    /**
     * @param array<string, mixed> $optionOverrides
     * @param array<string, mixed>|null $metadataOverrides
     */
    private function clientWithRoutes(FakeHttpClient $http, array $optionOverrides = [], ?array $metadataOverrides = null): OidcClient
    {
        $metadata = $this->providerMetadata($metadataOverrides ?? []);
        $discovery = new DiscoveryClient($http, null, $this->clock(), $metadata);

        return new OidcClient($this->oidcOptions($optionOverrides), $http, null, $discovery);
    }

    /**
     * @param array<string, mixed> $claims
     */
    private function token(KeyInterface $key, array $claims = []): OidcToken
    {
        $all = array_merge([
            'iss' => 'https://op.example.com',
            'sub' => 'user-1',
            'aud' => 'client-1',
            'iat' => $this->now,
            'exp' => $this->now + 3600,
        ], $claims);

        return new OidcToken(
            accessToken: 'access-token-1',
            idToken: $this->idToken($key, $all),
            claims: new OidcClaims($all),
            refreshToken: 'refresh-token-1',
            expiresAt: $this->now + 3600,
            scopes: ['openid', 'profile', 'email'],
        );
    }

    #[Test]
    public function fetchUserInfoSendsBearerTokenAndChecksSubject(): void
    {
        $http = new FakeHttpClient();
        $http->route(function (RequestInterface $request): ResponseInterface {
            return $this->jsonResponse([
                'sub' => 'user-1',
                'name' => 'Alice',
                'email' => 'alice@example.com',
            ]);
        });
        $client = $this->clientWithRoutes($http);
        $claims = $client->fetchUserInfo('access-token-1', 'user-1');

        self::assertSame('user-1', $claims['sub']);
        self::assertSame('Alice', $claims['name']);
        self::assertSame('https://op.example.com/userinfo', (string) $http->lastRequest()->getUri());
        self::assertSame('GET', $http->lastRequest()->getMethod());
        self::assertSame('Bearer access-token-1', $http->lastRequest()->getHeaderLine('Authorization'));
        self::assertSame('application/json', $http->lastRequest()->getHeaderLine('Accept'));

        $http->enqueue($this->jsonResponse(['sub' => 'user-1', 'name' => 'Alice']));
        $client->fetchUserInfo('access-token-1');
        self::assertSame(2, $http->requestCount());

        $key = $this->rsaKey();
        $http->enqueue($this->jsonResponse(['sub' => 'user-1']));
        $claims = $client->fetchUserInfo($this->token($key));
        self::assertSame('user-1', $claims['sub']);
    }

    #[Test]
    public function fetchUserInfoRejectsSubjectMismatch(): void
    {
        $http = new FakeHttpClient();
        $http->enqueue($this->jsonResponse(['sub' => 'other-user', 'name' => 'Mallory']));
        $client = $this->clientWithRoutes($http);

        try {
            $client->fetchUserInfo('access-token-1', 'user-1');
            self::fail('Expected subject mismatch');
        } catch (UserInfoException $exception) {
            self::assertStringContainsString('subject', $exception->getMessage());
        }
    }

    #[Test]
    public function fetchUserInfoReadsTokenSubjectWhenExpectedSubjectOmitted(): void
    {
        $http = new FakeHttpClient();
        $http->enqueue($this->jsonResponse(['sub' => 'other-user']));
        $client = $this->clientWithRoutes($http);
        $token = $this->token($this->rsaKey());

        $this->expectException(UserInfoException::class);
        $client->fetchUserInfo($token);
    }

    #[Test]
    public function fetchUserInfoHandlesHttpErrorsInvalidJsonAndMissingEndpoint(): void
    {
        $http = new FakeHttpClient();
        $client = $this->clientWithRoutes($http);

        $http->enqueue($this->jsonResponse(['error' => 'invalid_token', 'error_description' => 'Expired'], 401));
        try {
            $client->fetchUserInfo('access-token-1');
            self::fail('Expected HTTP error');
        } catch (UserInfoException $exception) {
            self::assertSame(401, $exception->getHttpStatus());
            self::assertSame('invalid_token', $exception->getError());
            self::assertStringContainsString('invalid_token', $exception->getMessage());
        }

        $http->enqueue($this->jsonResponse('{bad json'));
        try {
            $client->fetchUserInfo('access-token-1');
            self::fail('Expected JSON error');
        } catch (UserInfoException $exception) {
            self::assertSame(200, $exception->getHttpStatus());
        }

        $http->enqueue($this->jsonResponse(['error' => 'server_error'], 200));
        try {
            $client->fetchUserInfo('access-token-1');
            self::fail('Expected error member');
        } catch (UserInfoException $exception) {
            self::assertSame('server_error', $exception->getError());
        }

        $http->enqueue($this->jsonResponse(['sub' => '']));
        try {
            $client->fetchUserInfo('access-token-1');
            self::fail('Expected invalid sub');
        } catch (UserInfoException) {
            self::addToAssertionCount(1);
        }

        $missingEndpointClient = $this->clientWithRoutes(new FakeHttpClient(), metadataOverrides: [
            'userinfo_endpoint' => null,
        ]);
        try {
            $missingEndpointClient->fetchUserInfo('access-token-1');
            self::fail('Expected missing userinfo endpoint');
        } catch (OidcProviderException) {
            self::addToAssertionCount(1);
        }

        try {
            $client->fetchUserInfo('   ');
            self::fail('Expected empty token error');
        } catch (OidcException) {
            self::addToAssertionCount(1);
        }
    }

    #[Test]
    public function fetchUserInfoWrapsTransportErrors(): void
    {
        $failing = new class () implements ClientInterface, NonRedirectingHttpClientInterface, AddressFilteringHttpClientInterface {
            public function withAddressFilter(\Closure $addressFilter): ClientInterface
            {
                return $this;
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                throw new class ('timeout') extends \RuntimeException implements ClientExceptionInterface {
                };
            }
        };
        $options = $this->oidcOptions();
        $discovery = new DiscoveryClient($failing, null, $this->clock(), $this->providerMetadata());
        $client = new OidcClient($options, $failing, null, $discovery);

        $this->expectException(UserInfoException::class);
        $client->fetchUserInfo('token');
    }

    #[Test]
    public function refreshTokenValidatesNewIdTokenAndRotatesTokens(): void
    {
        $key = $this->rsaKey();
        $oldClaims = [
            'iss' => 'https://op.example.com',
            'sub' => 'user-1',
            'aud' => 'client-1',
            'iat' => $this->now,
            'exp' => $this->now + 3600,
        ];
        $oldToken = $this->token($key, ['nonce' => 'nonce-1']);
        $newClaims = [
            'iss' => 'https://op.example.com',
            'sub' => 'user-1',
            'aud' => 'client-1',
            'iat' => $this->now + 10,
            'exp' => $this->now + 3610,
            'at_hash' => $this->leftHalfHash(\Renesans\Jwt\Algorithm::RS256, 'new-access'),
        ];
        $http = new FakeHttpClient();
        $http->route(function (RequestInterface $request) use ($key, $newClaims): ResponseInterface {
            if (str_ends_with((string) $request->getUri(), '/jwks')) {
                return $this->jsonResponse($this->jwksFor($key));
            }

            self::assertSame('POST', $request->getMethod());
            $form = FakeHttpClient::formParams($request);
            self::assertSame('refresh_token', $form['grant_type']);
            self::assertSame('refresh-token-1', $form['refresh_token']);

            return $this->jsonResponse([
                'access_token' => 'new-access',
                'token_type' => 'Bearer',
                'expires_in' => 1200,
                'refresh_token' => 'refresh-token-2',
                'scope' => 'openid profile',
                'id_token' => $this->idToken($key, $newClaims),
            ]);
        });
        $client = $this->clientWithRoutes($http);
        $this->now += 10;
        $refreshed = $client->refreshToken($oldToken);

        self::assertSame('new-access', $refreshed->accessToken);
        self::assertSame('refresh-token-2', $refreshed->refreshToken);
        self::assertSame('user-1', $refreshed->claims->getSubject());
        self::assertSame(['openid', 'profile'], $refreshed->scopes);
        self::assertSame($this->now + 1200, $refreshed->expiresAt);
        self::assertNotSame($oldToken->idToken, $refreshed->idToken);
        self::assertNotNull($oldToken->claims->get('nonce'));
    }

    #[Test]
    public function refreshTokenWithoutNewIdTokenKeepsExistingIdToken(): void
    {
        $key = $this->rsaKey();
        $oldToken = $this->token($key);
        $http = new FakeHttpClient();
        $http->route(function (RequestInterface $request): ResponseInterface {
            return $this->jsonResponse([
                'access_token' => 'new-access',
                'expires_in' => 900,
            ]);
        });
        $client = $this->clientWithRoutes($http);
        $refreshed = $client->refreshToken($oldToken);

        self::assertSame('new-access', $refreshed->accessToken);
        self::assertSame('refresh-token-1', $refreshed->refreshToken);
        self::assertSame($oldToken->idToken, $refreshed->idToken);
        self::assertSame($oldToken->claims->toArray(), $refreshed->claims->toArray());
        self::assertSame(['openid', 'profile', 'email'], $refreshed->scopes);
    }

    #[Test]
    public function refreshTokenRejectsInconsistentOrInvalidNewIdToken(): void
    {
        $key = $this->rsaKey();
        $oldToken = $this->token($key);

        $wrongSubjectClaims = [
            'iss' => 'https://op.example.com',
            'sub' => 'other-user',
            'aud' => 'client-1',
            'iat' => $this->now,
            'exp' => $this->now + 3600,
        ];
        $http = new FakeHttpClient();
        $tokenData = [
            'access_token' => 'new-access',
            'id_token' => $this->idToken($key, $wrongSubjectClaims),
        ];
        $http->route(function (RequestInterface $request) use ($key, &$tokenData): ResponseInterface {
            if (str_ends_with((string) $request->getUri(), '/jwks')) {
                return $this->jsonResponse($this->jwksFor($key));
            }

            return $this->jsonResponse($tokenData);
        });
        $client = $this->clientWithRoutes($http);

        try {
            $client->refreshToken($oldToken);
            self::fail('Expected subject mismatch');
        } catch (InvalidIdTokenException $exception) {
            self::assertStringContainsString('subject', $exception->getMessage());
        }

        foreach (['', 123] as $invalidToken) {
            $tokenData = [
                'access_token' => 'new-access',
                'id_token' => $invalidToken,
            ];

            try {
                $client->refreshToken($oldToken);
                self::fail('Expected invalid id_token');
            } catch (InvalidIdTokenException) {
                self::addToAssertionCount(1);
            }
        }

        $noRefresh = new OidcToken(
            accessToken: 'access',
            idToken: $oldToken->idToken,
            claims: $oldToken->claims,
        );
        try {
            $client->refreshToken($noRefresh);
            self::fail('Expected missing refresh token');
        } catch (OidcException $exception) {
            self::assertStringContainsString('refresh token', $exception->getMessage());
        }
    }

    #[Test]
    public function refreshTokenValidatesAtHashAgainstNewAccessToken(): void
    {
        $key = $this->rsaKey();
        $oldToken = $this->token($key);
        $claims = [
            'iss' => 'https://op.example.com',
            'sub' => 'user-1',
            'aud' => 'client-1',
            'iat' => $this->now,
            'exp' => $this->now + 3600,
            'at_hash' => $this->leftHalfHash(\Renesans\Jwt\Algorithm::RS256, 'wrong-access'),
        ];
        $http = new FakeHttpClient();
        $http->route(function (RequestInterface $request) use ($key, $claims): ResponseInterface {
            if (str_ends_with((string) $request->getUri(), '/jwks')) {
                return $this->jsonResponse($this->jwksFor($key));
            }

            return $this->jsonResponse([
                'access_token' => 'new-access',
                'id_token' => $this->idToken($key, $claims),
            ]);
        });
        $client = $this->clientWithRoutes($http);

        $this->expectException(InvalidIdTokenException::class);
        $client->refreshToken($oldToken);
    }

    #[Test]
    public function buildEndSessionUrlIncludesProvidedParameters(): void
    {
        $client = $this->clientWithRoutes(new FakeHttpClient(), [
            'postLogoutRedirectUri' => 'https://client.example/default-logout',
        ]);

        $url = $client->buildEndSessionUrl('id-token', 'https://client.example/logout', 'logout-state');
        self::assertNotNull($url);
        self::assertStringStartsWith('https://op.example.com/logout?', $url);
        $params = FakeHttpClient::queryParams($url);
        self::assertSame('id-token', $params['id_token_hint']);
        self::assertSame('https://client.example/logout', $params['post_logout_redirect_uri']);
        self::assertSame('logout-state', $params['state']);

        $defaultUrl = $client->buildEndSessionUrl('id-token');
        self::assertNotNull($defaultUrl);
        $defaultParams = FakeHttpClient::queryParams($defaultUrl);
        self::assertSame('id-token', $defaultParams['id_token_hint']);
        self::assertSame('https://client.example/default-logout', $defaultParams['post_logout_redirect_uri']);

        $bareUrl = $client->buildEndSessionUrl();
        self::assertNotNull($bareUrl);
        self::assertStringStartsWith('https://op.example.com/logout?', $bareUrl);
        self::assertSame(
            'https://client.example/default-logout',
            FakeHttpClient::queryParams($bareUrl)['post_logout_redirect_uri'],
        );

        $withoutEndpoint = $this->clientWithRoutes(new FakeHttpClient(), metadataOverrides: [
            'end_session_endpoint' => null,
        ]);
        self::assertNull($withoutEndpoint->buildEndSessionUrl('id-token'));
    }

    #[Test]
    public function oidcClientDiscoveryRefreshAndCacheWork(): void
    {
        $http = new FakeHttpClient();
        $issuer = 'https://op.example.com';
        $http->enqueue(
            $this->jsonResponse($this->providerMetadata()->toArray()),
            $this->jsonResponse($this->providerMetadata(['scopes_supported' => ['openid', 'profile']])->toArray()),
        );
        $client = new OidcClient($this->oidcOptions(), $http, null, null, null, null, $this->clock());

        $first = $client->getDiscovery();
        self::assertSame(['openid', 'profile', 'email'], $first->scopesSupported);
        self::assertSame(1, $http->requestCount());

        $client->getDiscovery();
        self::assertCount(1, $http->requests());

        $refreshed = $client->refreshDiscovery();
        self::assertSame(['openid', 'profile'], $refreshed->scopesSupported);
        self::assertSame(2, $http->requestCount());
        self::assertSame($this->oidcOptions()->issuer, $client->getOptions()->issuer);
        self::assertNull($client->oauth2Client());
        $client->clearJwksCache();
        self::assertInstanceOf(\Renesans\Oidc\Client\InMemoryOidcAuthorizationStateStore::class, $client->getStateStore());
    }

    #[Test]
    public function claimsAndResultValueObjectsExposeHelpers(): void
    {
        $claims = new OidcClaims([
            'sub' => 'user-1',
            'iss' => 'https://op.example.com',
            'aud' => ['client-1', 'client-2'],
            'exp' => 100,
            'iat' => 50,
            'nonce' => 'n',
            'auth_time' => 40,
        ]);
        self::assertSame('user-1', $claims->getString('sub'));
        self::assertNull($claims->getString('missing'));
        self::assertSame('fallback', $claims->getString('missing', 'fallback'));
        self::assertSame(100, $claims->getInt('exp'));
        self::assertSame(7, $claims->getInt('missing', 7));
        self::assertSame(['client-1', 'client-2'], $claims->getAudience());
        self::assertSame(40, $claims->get('auth_time'));
        self::assertFalse(isset($claims['missing']));

        $audClaims = new OidcClaims(['aud' => 'single']);
        self::assertSame(['single'], $audClaims->getAudience());
        self::assertSame([], (new OidcClaims(['aud' => 12]))->getAudience());
        self::assertSame(['ok'], (new OidcClaims(['aud' => ['ok', 12]]))->getAudience());

        try {
            $claims['sub'] = 'x';
            self::fail('Expected immutability');
        } catch (\LogicException) {
            self::addToAssertionCount(1);
        }

        try {
            unset($claims['sub']);
            self::fail('Expected immutability');
        } catch (\LogicException) {
            self::addToAssertionCount(1);
        }

        $key = $this->rsaKey();
        $token = $this->token($key);
        $tokenWithoutExpiry = new OidcToken('access', $token->idToken, $claims);
        self::assertFalse($tokenWithoutExpiry->isExpired($this->now));
        self::assertNull($tokenWithoutExpiry->getExpiresIn());
        self::assertFalse($tokenWithoutExpiry->hasRefreshToken());
        self::assertTrue($token->isExpired($this->now + 3600));
        self::assertSame(0, $token->getExpiresIn($this->now + 5000));

        $result = new OidcAuthenticationResult($token, $claims, ['sub' => 'user-1']);
        self::assertSame(['sub' => 'user-1'], $result->userinfo());
        self::assertSame($claims, $result->idTokenClaims());
        self::assertSame($token, $result->token);

        $this->expectException(\InvalidArgumentException::class);
        new OidcToken(' ', $token->idToken, $claims);
    }

    #[Test]
    public function tokenRejectsInvalidData(): void
    {
        $claims = new OidcClaims([]);

        foreach ([['', 'id'], ['access', ''], ['access', 'id', ['']]] as $case) {
            try {
                if (count($case) === 2) {
                    new OidcToken($case[0], $case[1], $claims);
                } else {
                    new OidcToken($case[0], $case[1], $claims, scopes: $case[2]);
                }

                self::fail('Expected invalid token');
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }

        self::addToAssertionCount(1);
    }
}
