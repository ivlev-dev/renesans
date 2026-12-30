<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Client\Tests;

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Renesans\Http\Message\Request;
use Renesans\Http\Message\Response;
use Renesans\Jwt\Algorithm;
use Renesans\Jwt\JwtManager;
use Renesans\Jwt\JwtOptions;
use Renesans\Jwt\Key\KeySet;
use Renesans\Jwt\Key\RsaKey;
use Renesans\OAuth2\Client\Exception\InvalidConfigurationException;
use Renesans\OAuth2\Client\Exception\OAuth2ClientException;
use Renesans\OAuth2\Client\Exception\OAuth2ServerErrorException;
use Renesans\OAuth2\Client\InMemoryTokenStore;
use Renesans\OAuth2\Client\JarmResponse;
use Renesans\OAuth2\Client\AddressFilteringHttpClientInterface;
use Renesans\OAuth2\Client\NonRedirectingHttpClientInterface;
use Renesans\OAuth2\Client\OAuth2Client;
use Renesans\OAuth2\Client\OAuth2Token;
use Renesans\OAuth2\Client\RefreshLockInterface;
use Renesans\OAuth2\Client\Tests\Support\FakeHttpClient;
use Renesans\OAuth2\Client\Tests\Support\OAuth2ClientTestCase;

final class SecurityAndConcurrencyTest extends OAuth2ClientTestCase
{
    #[Test]
    public function repeatedRefreshWithOldTokenIsSingleFlight(): void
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

        $first = $client->refreshToken($old);
        $second = $client->refreshToken($old);

        self::assertSame('new-access', $first->accessToken);
        self::assertSame($first, $second);
        self::assertSame(1, $http->requestCount());
    }

    #[Test]
    public function concurrentRefreshFromAnotherInstanceReturnsRotatedStoredToken(): void
    {
        $store = new InMemoryTokenStore();
        $old = new OAuth2Token('old-access', 'Bearer', 'old-refresh', 1000, ['openid']);
        $store->save($old);

        $httpA = new FakeHttpClient();
        $httpA->enqueue($this->jsonResponse(200, [
            'access_token' => 'rotated-access',
            'refresh_token' => 'rotated-refresh',
            'expires_in' => 3600,
        ]));
        $clientA = new OAuth2Client($this->options(), $httpA, tokenStore: $store);

        $hookLock = new class ($clientA, $old) implements RefreshLockInterface {
            public bool $fired = false;

            public function __construct(
                private readonly OAuth2Client $client,
                private readonly OAuth2Token $token,
            ) {
            }

            public function acquire(string $key, int $timeoutSeconds): bool
            {
                if (!$this->fired) {
                    $this->fired = true;
                    $this->client->refreshToken($this->token);
                }

                return true;
            }

            public function release(string $key): void
            {
            }
        };

        $httpB = new FakeHttpClient();
        $clientB = new OAuth2Client($this->options(), $httpB, tokenStore: $store, refreshLock: $hookLock);
        $result = $clientB->refreshToken($old);

        self::assertSame('rotated-access', $result->accessToken);
        self::assertSame('rotated-refresh', $result->refreshToken);
        self::assertSame(1, $httpA->requestCount());
        self::assertSame(0, $httpB->requestCount());
    }

    #[Test]
    public function lateRefreshOfOldTokenDoesNotReturnOrStoreStaleToken(): void
    {
        $http = new FakeHttpClient();
        $store = new InMemoryTokenStore();
        $old = new OAuth2Token('old-access', 'Bearer', 'old-refresh', 1000, ['openid']);
        $store->save($old);
        $client = new OAuth2Client($this->options(), $http, tokenStore: $store);
        $http->enqueue(
            $this->jsonResponse(200, [
                'access_token' => 'new-1-access',
                'refresh_token' => 'new-1-refresh',
                'expires_in' => 3600,
                'scope' => 'openid',
            ]),
            $this->jsonResponse(200, [
                'access_token' => 'new-2-access',
                'refresh_token' => 'new-2-refresh',
                'expires_in' => 7200,
                'scope' => 'openid',
            ]),
        );

        $first = $client->refreshToken($old);
        $second = $client->refreshToken($first);
        $late = $client->refreshToken($old);

        self::assertSame('new-1-access', $first->accessToken);
        self::assertSame('new-2-access', $second->accessToken);
        self::assertSame('new-2-access', $late->accessToken);
        $stored = $store->get();
        self::assertNotNull($stored);
        self::assertSame('new-2-refresh', $stored->refreshToken);
        self::assertSame('new-2-access', $stored->accessToken);
        self::assertSame(2, $http->requestCount());
    }

    #[Test]
    public function lateNetworkResponseDoesNotOverwriteNewerStoredToken(): void
    {
        $store = new InMemoryTokenStore();
        $old = new OAuth2Token('old-access', 'Bearer', 'old-refresh', 1000, ['openid']);
        $store->save($old);
        $newer = new OAuth2Token('newer-access', 'Bearer', 'newer-refresh', time() + 7200, ['openid']);
        $http = new class ($store, $newer) implements ClientInterface, NonRedirectingHttpClientInterface, AddressFilteringHttpClientInterface {
            public int $calls = 0;

            public function __construct(
                private readonly InMemoryTokenStore $store,
                private readonly OAuth2Token $newer,
            ) {
            }

            public function withAddressFilter(\Closure $addressFilter): ClientInterface
            {
                return $this;
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->calls++;
                $this->store->save($this->newer);

                return new Response(200, ['Content-Type' => 'application/json'], json_encode([
                    'access_token' => 'stale-response-access',
                    'refresh_token' => 'stale-response-refresh',
                    'expires_in' => 3600,
                    'scope' => 'openid',
                ], JSON_THROW_ON_ERROR));
            }
        };
        $client = new OAuth2Client($this->options(), $http, tokenStore: $store);
        $result = $client->refreshToken($old);

        self::assertSame('newer-access', $result->accessToken);
        $stored = $store->get();
        self::assertNotNull($stored);
        self::assertSame('newer-refresh', $stored->refreshToken);
        self::assertSame('newer-access', $stored->accessToken);
        self::assertSame(1, $http->calls);
    }

    #[Test]
    public function refreshScopesArePartOfCacheKeyAndAppliedToRotatedToken(): void
    {
        $http = new FakeHttpClient();
        $store = new InMemoryTokenStore();
        $old = new OAuth2Token('old-access', 'Bearer', 'old-refresh', 1000, ['openid', 'profile']);
        $store->save($old);
        $client = new OAuth2Client($this->options(), $http, tokenStore: $store);
        $http->enqueue(
            $this->jsonResponse(200, [
                'access_token' => 'first-access',
                'refresh_token' => 'first-refresh',
                'expires_in' => 3600,
                'scope' => 'openid profile',
            ]),
            $this->jsonResponse(200, [
                'access_token' => 'narrow-access',
                'refresh_token' => 'narrow-refresh',
                'expires_in' => 3600,
                'scope' => 'profile',
            ]),
        );

        $first = $client->refreshToken($old);
        $narrow = $client->refreshToken($old, ['profile']);
        $narrowCached = $client->refreshToken($old, ['profile']);
        $unscoped = $client->refreshToken($old);

        self::assertSame('first-access', $first->accessToken);
        self::assertSame(['openid', 'profile'], $first->scopes);
        self::assertSame('narrow-access', $narrow->accessToken);
        self::assertSame(['profile'], $narrow->scopes);
        self::assertSame($narrow, $narrowCached);
        self::assertSame('narrow-refresh', $narrow->refreshToken);
        self::assertSame('narrow-access', $unscoped->accessToken);
        self::assertSame('narrow-refresh', $store->get()?->refreshToken);
        self::assertSame(2, $http->requestCount());

        $requests = $http->requests();
        $secondForm = FakeHttpClient::formParams($requests[1]);
        self::assertSame('first-refresh', $secondForm['refresh_token']);
        self::assertSame('profile', $secondForm['scope']);
    }

    #[Test]
    public function endpointsRequireHttpsUnlessLoopbackOptIn(): void
    {
        try {
            new \Renesans\OAuth2\Client\OAuth2ClientOptions(
                clientId: 'c',
                clientSecret: null,
                redirectUri: 'https://app.example/cb',
                authorizationEndpoint: 'http://idp.example/authorize',
                tokenEndpoint: 'http://idp.example/token',
            );
            self::fail('Expected HTTP endpoint rejection');
        } catch (InvalidConfigurationException) {
            self::addToAssertionCount(1);
        }

        $loopback = new \Renesans\OAuth2\Client\OAuth2ClientOptions(
            clientId: 'c',
            clientSecret: null,
            redirectUri: 'https://app.example/cb',
            authorizationEndpoint: 'http://localhost:8080/authorize',
            tokenEndpoint: 'http://127.0.0.1:8080/token',
            allowInsecureHttp: true,
        );
        self::assertSame('http://127.0.0.1:8080/token', $loopback->tokenEndpoint);

        try {
            new \Renesans\OAuth2\Client\OAuth2ClientOptions(
                clientId: 'c',
                clientSecret: null,
                redirectUri: 'https://app.example/cb',
                authorizationEndpoint: 'http://idp.example/authorize',
                tokenEndpoint: 'http://idp.example/token',
                allowInsecureHttp: true,
            );
            self::fail('Expected non-loopback HTTP rejection');
        } catch (InvalidConfigurationException) {
            self::addToAssertionCount(1);
        }
    }

    #[Test]
    public function redirectResponsesAreRejected(): void
    {
        $http = new FakeHttpClient();
        $client = new OAuth2Client($this->options(), $http);
        $http->enqueue(new Response(302, ['Location' => 'https://evil.example/steal']));

        try {
            $client->clientCredentials();
            self::fail('Expected redirect rejection');
        } catch (OAuth2ServerErrorException $exception) {
            self::assertSame(302, $exception->statusCode);
            self::assertStringContainsString('redirect', $exception->getMessage());
        }
    }

    #[Test]
    public function unsafeHttpClientIsRejectedUnlessExplicitlyEnabled(): void
    {
        $plain = new class () implements ClientInterface {
            public int $calls = 0;

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->calls++;

                return new Response(200, ['Content-Type' => 'application/json'], '{"access_token":"a","token_type":"Bearer"}');
            }
        };
        $options = $this->options();
        $client = new OAuth2Client($options, $plain);

        try {
            $client->createAuthorizationUrl();
            $client->clientCredentials();
            self::fail('Expected unsafe client rejection');
        } catch (InvalidConfigurationException) {
            self::assertSame(0, $plain->calls);
        } catch (OAuth2ClientException $exception) {
            self::fail('Unexpected exception: ' . $exception::class);
        }

        $unsafeOptions = $this->options(['allowUnsafeRedirectingClient' => true]);
        $unsafeClient = new OAuth2Client($unsafeOptions, $plain);
        $token = $unsafeClient->clientCredentials();
        self::assertSame('a', $token->accessToken);
        self::assertSame(1, $plain->calls);
    }

    #[Test]
    public function jarmRejectsWrongTypAndCodeWithError(): void
    {
        $resource = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);
        self::assertNotFalse($resource);
        $pem = '';
        self::assertTrue(openssl_pkey_export($resource, $pem));
        $key = new RsaKey($pem, 'rsa-1', Algorithm::RS256);
        $keys = new KeySet([$key]);
        $now = 1_700_000_000;
        $wrongTyp = new JwtManager($keys, new JwtOptions(algorithm: Algorithm::RS256, typ: 'JWT', clock: static fn (): int => $now))
            ->issue(['iss' => 'https://idp.example.com', 'aud' => 'client-id', 'exp' => $now + 300, 'code' => 'c']);
        $validManager = new JwtManager($keys, new JwtOptions(algorithm: Algorithm::RS256, typ: 'oauth-authz-resp+jwt', clock: static fn (): int => $now));
        $both = $validManager->issue([
            'iss' => 'https://idp.example.com',
            'aud' => 'client-id',
            'exp' => $now + 300,
            'code' => 'c',
            'error' => 'access_denied',
        ]);

        foreach ([$wrongTyp, $both] as $jwt) {
            try {
                JarmResponse::verify($jwt, $keys, 'https://idp.example.com', 'client-id', $now);
                self::fail('Expected JARM rejection');
            } catch (OAuth2ClientException) {
                self::addToAssertionCount(1);
            }
        }

        $valid = $validManager->issue([
            'iss' => 'https://idp.example.com',
            'aud' => 'client-id',
            'exp' => $now + 300,
            'code' => 'c',
        ]);
        self::assertSame('c', JarmResponse::verify($valid, $keys, 'https://idp.example.com', 'client-id', $now)->code);
    }
}
