<?php

declare(strict_types=1);

namespace Renesans\Oidc\Tests\Client;

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Renesans\Jwt\JwtManager;
use Renesans\Jwt\JwtOptions;
use Renesans\Jwt\Key\KeySet;
use Renesans\Oidc\Client\DiscoveryClient;
use Renesans\Oidc\Client\IdTokenValidator;
use Renesans\Oidc\Client\InMemoryJwksCache;
use Renesans\Oidc\Client\JwksFetcher;
use Renesans\Oidc\Client\OidcClient;
use Renesans\OAuth2\Client\PushedAuthorizationRequest;
use Renesans\Oidc\Exception\UserInfoException;
use Renesans\Oidc\Tests\Support\FakeHttpClient;
use Renesans\Oidc\Tests\Support\OidcTestCase;

final class OidcHardeningTest extends OidcTestCase
{
    #[Test]
    public function userInfoRequiresSubjectWhenExpectedSubjectIsKnown(): void
    {
        $http = new FakeHttpClient();
        $http->enqueue($this->jsonResponse(['name' => 'Alice']));
        $metadata = $this->providerMetadata();
        $client = new OidcClient($this->oidcOptions(), $http, null, new DiscoveryClient($http, null, $this->clock(), $metadata));

        try {
            $client->fetchUserInfo('access-token-1', 'user-1');
            self::fail('Expected missing subject rejection');
        } catch (UserInfoException $exception) {
            self::assertStringContainsString('sub', $exception->getMessage());
        }

        $http->enqueue($this->jsonResponse(['name' => 'Alice']));
        self::assertSame('Alice', $client->fetchUserInfo('access-token-1')['name']);
    }

    #[Test]
    public function createAuthorizationUrlAutomaticallyUsesPushedAuthorizationRequestWhenRequired(): void
    {
        $http = new FakeHttpClient();
        $parCalls = 0;
        $http->route(function (RequestInterface $request) use (&$parCalls): ResponseInterface {
            if (str_ends_with((string) $request->getUri(), '/par')) {
                $parCalls++;

                return $this->jsonResponse([
                    'request_uri' => 'urn:ietf:params:oauth:request_uri:auto-par',
                    'expires_in' => 90,
                ], 201);
            }

            return $this->jsonResponse(['error' => 'not_found'], 404);
        });
        $metadata = $this->providerMetadata([
            'require_pushed_authorization_requests' => true,
            'pushed_authorization_request_endpoint' => 'https://op.example.com/par',
        ]);
        $client = new OidcClient($this->oidcOptions(), $http, null, new DiscoveryClient($http, null, $this->clock(), $metadata));

        $request = $client->createAuthorizationUrl(state: 'state-par', nonce: 'nonce-par');
        self::assertSame(1, $parCalls);
        self::assertStringContainsString('request_uri=urn%3Aietf%3Aparams%3Aoauth%3Arequest_uri%3Aauto-par', $request->url);
        self::assertSame('client-1', FakeHttpClient::queryParams($request->url)['client_id']);

        $pushed = $client->createPushedAuthorizationRequest(state: 'state-par-2', nonce: 'nonce-par-2');
        self::assertInstanceOf(PushedAuthorizationRequest::class, $pushed);
        self::assertSame(2, $parCalls);
    }

    #[Test]
    public function verifyJarmResponseForceRefreshesUnknownKid(): void
    {
        $http = new FakeHttpClient();
        $oldKey = $this->rsaKey('old-kid');
        $newKey = $this->newRsaKey('new-kid');
        $jwksCalls = 0;
        $metadata = $this->providerMetadata(['jwks_uri' => 'https://op.example.com/jwks']);
        $http->route(function (RequestInterface $request) use (&$jwksCalls, $oldKey, $newKey): ResponseInterface {
            if (str_ends_with((string) $request->getUri(), '/jwks')) {
                $jwksCalls++;

                return $jwksCalls === 1
                    ? $this->jsonResponse($this->jwksFor($oldKey))
                    : $this->jsonResponse($this->jwksFor($oldKey, $newKey));
            }

            return $this->jsonResponse(['error' => 'not_found'], 404);
        });
        $fetcher = new JwksFetcher($http, $this->clock(), 3600, new InMemoryJwksCache($this->clock(), 3600));
        $fetcher->getKeys($metadata->jwksUri);
        $client = new OidcClient(
            $this->oidcOptions(),
            $http,
            null,
            new DiscoveryClient($http, null, $this->clock(), $metadata),
            null,
            $fetcher,
            $this->clock(),
        );
        $jwt = (new JwtManager(
            new KeySet([$newKey]),
            new JwtOptions(typ: 'oauth-authz-resp+jwt', clock: $this->clock()),
        ))->issue([
            'iss' => 'https://op.example.com',
            'aud' => 'client-1',
            'iat' => $this->now,
            'exp' => $this->now + 300,
            'code' => 'jarm-code',
            'state' => 'jarm-state',
        ], algorithm: 'RS256');

        $verified = $client->verifyJarmResponse($jwt);
        self::assertSame('jarm-code', $verified->code);
        self::assertSame(2, $jwksCalls);
    }

    #[Test]
    public function refreshIsSingleFlightForRepeatedOldToken(): void
    {
        $http = new FakeHttpClient();
        $tokenCalls = 0;
        $http->route(function (RequestInterface $request) use (&$tokenCalls): ResponseInterface {
            if (str_ends_with((string) $request->getUri(), '/token')) {
                $tokenCalls++;

                return $this->jsonResponse([
                    'access_token' => 'new-access',
                    'token_type' => 'Bearer',
                    'expires_in' => 1200,
                    'refresh_token' => 'new-refresh',
                ]);
            }

            return $this->jsonResponse(['error' => 'not_found'], 404);
        });
        $metadata = $this->providerMetadata();
        $client = new OidcClient($this->oidcOptions(), $http, null, new DiscoveryClient($http, null, $this->clock(), $metadata));
        $oldToken = new \Renesans\Oidc\Client\OidcToken(
            accessToken: 'old-access',
            idToken: 'old-id-token',
            claims: new \Renesans\Oidc\Client\OidcClaims([
                'sub' => 'user-1',
                'iss' => 'https://op.example.com',
                'aud' => 'client-1',
                'iat' => $this->now,
                'exp' => $this->now + 3600,
            ]),
            refreshToken: 'old-refresh',
            expiresAt: $this->now + 3600,
            scopes: ['openid'],
        );

        $first = $client->refreshToken($oldToken);
        $second = $client->refreshToken($oldToken);

        self::assertSame($first, $second);
        self::assertSame('new-access', $second->accessToken);
        self::assertSame(1, $tokenCalls);
    }

    #[Test]
    public function exchangeKeepsStateAfterTransientFailure(): void
    {
        $http = new FakeHttpClient();
        $key = $this->rsaKey();
        $claims = [
            'iss' => 'https://op.example.com',
            'sub' => 'user-1',
            'aud' => 'client-1',
            'iat' => $this->now,
            'exp' => $this->now + 3600,
            'nonce' => 'nonce-1',
        ];
        $attempt = 0;
        $http->route(function (RequestInterface $request) use (&$attempt, $key, $claims): ResponseInterface {
            $uri = (string) $request->getUri();

            if (str_ends_with($uri, '/jwks')) {
                return $this->jsonResponse($this->jwksFor($key));
            }

            if (str_ends_with($uri, '/token')) {
                $attempt++;

                if ($attempt === 1) {
                    return $this->jsonResponse(['error' => 'temporarily_unavailable'], 503);
                }

                return $this->jsonResponse([
                    'access_token' => 'access-token-1',
                    'token_type' => 'Bearer',
                    'expires_in' => 3600,
                    'id_token' => $this->idToken($key, $claims),
                ]);
            }

            return $this->jsonResponse(['error' => 'not_found'], 404);
        });
        $metadata = $this->providerMetadata();
        $client = new OidcClient($this->oidcOptions(), $http, null, new DiscoveryClient($http, null, $this->clock(), $metadata));
        $client->createAuthorizationUrl(state: 'state-retry', nonce: 'nonce-1');

        try {
            $client->exchangeAuthorizationCode('code-1', 'state-retry');
            self::fail('Expected provider failure');
        } catch (\Renesans\Oidc\Exception\OidcProviderException) {
            self::addToAssertionCount(1);
        }

        $result = $client->exchangeAuthorizationCode('code-1', 'state-retry');
        self::assertSame('user-1', $result->subject());
        self::assertSame(2, $attempt);
    }
}
