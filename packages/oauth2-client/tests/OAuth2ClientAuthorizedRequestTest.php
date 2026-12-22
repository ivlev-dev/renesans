<?php

declare(strict_types=1);

namespace Renesans\OAuth2\Client\Tests;

use Renesans\Http\Message\Request;
use Renesans\OAuth2\Client\Exception\OAuth2ClientException;
use Renesans\OAuth2\Client\InMemoryTokenStore;
use Renesans\OAuth2\Client\OAuth2Client;
use Renesans\OAuth2\Client\OAuth2Token;
use Renesans\OAuth2\Client\Tests\Support\FakeHttpClient;
use Renesans\OAuth2\Client\Tests\Support\OAuth2ClientTestCase;

final class OAuth2ClientAuthorizedRequestTest extends OAuth2ClientTestCase
{
    public function testAddsBearerTokenFromStore(): void
    {
        $http = new FakeHttpClient();
        $store = new InMemoryTokenStore();
        $store->save(new OAuth2Token('stored-access', expiresAt: 9999999999));
        $client = new OAuth2Client($this->options(), $http, tokenStore: $store);
        $http->enqueue($this->jsonResponse(200, ['ok' => true]));

        $response = $client->sendAuthorizedRequest(new Request('GET', 'https://api.example.com/resource'));

        self::assertSame(200, $response->getStatusCode());
        $sent = $http->lastRequest();
        self::assertSame('GET', $sent->getMethod());
        self::assertSame('https://api.example.com/resource', (string) $sent->getUri());
        self::assertSame('Bearer stored-access', $sent->getHeaderLine('Authorization'));
    }

    public function testExplicitTokenOverridesStoreAndReplacesExistingHeader(): void
    {
        $http = new FakeHttpClient();
        $store = new InMemoryTokenStore();
        $store->save(new OAuth2Token('stored'));
        $client = new OAuth2Client($this->options(), $http, tokenStore: $store);
        $http->enqueue($this->jsonResponse(200, []));

        $request = new Request('GET', 'https://api.example.com/resource', ['Authorization' => 'Basic old']);
        $client->sendAuthorizedRequest($request, new OAuth2Token('explicit'));

        self::assertSame('Bearer explicit', $http->lastRequest()->getHeaderLine('Authorization'));
    }

    public function testNoTokenAvailableThrows(): void
    {
        $client = new OAuth2Client($this->options(), new FakeHttpClient());

        $this->expectException(OAuth2ClientException::class);
        $client->sendAuthorizedRequest(new Request('GET', 'https://api.example.com/resource'));
    }

    public function testExpiredTokenIsRefreshedBeforeSending(): void
    {
        $now = 1000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $http = new FakeHttpClient();
        $store = new InMemoryTokenStore();
        $store->save(new OAuth2Token('expired-access', 'Bearer', 'refresh-token', 1000));
        $client = new OAuth2Client($this->options(['clock' => $clock]), $http, tokenStore: $store);

        $http->enqueue(
            $this->jsonResponse(200, [
                'access_token' => 'fresh-access',
                'refresh_token' => 'fresh-refresh',
                'expires_in' => 3600,
            ]),
            $this->jsonResponse(200, ['ok' => true]),
        );

        $response = $client->sendAuthorizedRequest(new Request('GET', 'https://api.example.com/data'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(2, $http->requestCount());

        $tokenRequest = $http->requests()[0];
        self::assertSame('https://idp.example.com/token', (string) $tokenRequest->getUri());
        self::assertSame('refresh_token', FakeHttpClient::formParams($tokenRequest)['grant_type']);

        $apiRequest = $http->requests()[1];
        self::assertSame('https://api.example.com/data', (string) $apiRequest->getUri());
        self::assertSame('Bearer fresh-access', $apiRequest->getHeaderLine('Authorization'));

        $stored = $store->get();
        self::assertNotNull($stored);
        self::assertSame('fresh-access', $stored->accessToken);
        self::assertSame('fresh-refresh', $stored->refreshToken);
    }

    public function testTokenWithinLeewayIsRefreshed(): void
    {
        $now = 990;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $http = new FakeHttpClient();
        $store = new InMemoryTokenStore();
        $store->save(new OAuth2Token('soon-expired', 'Bearer', 'refresh', 1000));
        $client = new OAuth2Client($this->options(['clock' => $clock, 'leeway' => 30]), $http, tokenStore: $store);

        $http->enqueue(
            $this->jsonResponse(200, ['access_token' => 'fresh']),
            $this->jsonResponse(200, []),
        );

        $client->sendAuthorizedRequest(new Request('GET', 'https://api.example.com/data'));

        self::assertSame(2, $http->requestCount());
        self::assertSame('Bearer fresh', $http->lastRequest()->getHeaderLine('Authorization'));
    }

    public function testRefreshDisabledSendsExpiredTokenAsIs(): void
    {
        $http = new FakeHttpClient();
        $store = new InMemoryTokenStore();
        $store->save(new OAuth2Token('expired-access', 'Bearer', 'refresh-token', 1));
        $client = new OAuth2Client($this->options(), $http, tokenStore: $store);
        $http->enqueue($this->jsonResponse(200, []));

        $client->sendAuthorizedRequest(new Request('GET', 'https://api.example.com/data'), refreshIfExpired: false);

        self::assertSame(1, $http->requestCount());
        self::assertSame('Bearer expired-access', $http->lastRequest()->getHeaderLine('Authorization'));
    }

    public function testOn401RefreshesOnceAndRetries(): void
    {
        $http = new FakeHttpClient();
        $store = new InMemoryTokenStore();
        $store->save(new OAuth2Token('old-access', 'Bearer', 'old-refresh', 9999999999));
        $client = new OAuth2Client($this->options(), $http, tokenStore: $store);

        $http->enqueue(
            $this->jsonResponse(401, ['error' => 'invalid_token']),
            $this->jsonResponse(200, ['access_token' => 'new-access', 'refresh_token' => 'new-refresh', 'expires_in' => 3600]),
            $this->jsonResponse(200, ['ok' => true]),
        );

        $response = $client->sendAuthorizedRequest(new Request('GET', 'https://api.example.com/secure'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(3, $http->requestCount());
        self::assertSame('Bearer old-access', $http->requests()[0]->getHeaderLine('Authorization'));
        self::assertSame('https://idp.example.com/token', (string) $http->requests()[1]->getUri());
        self::assertSame('Bearer new-access', $http->requests()[2]->getHeaderLine('Authorization'));
        self::assertSame('new-refresh', $store->get()?->refreshToken);
    }

    public function testSecond401AfterRefreshIsReturnedWithoutLoop(): void
    {
        $http = new FakeHttpClient();
        $store = new InMemoryTokenStore();
        $store->save(new OAuth2Token('old-access', 'Bearer', 'old-refresh', 9999999999));
        $client = new OAuth2Client($this->options(), $http, tokenStore: $store);

        $http->enqueue(
            $this->jsonResponse(401, ['error' => 'invalid_token']),
            $this->jsonResponse(200, ['access_token' => 'new-access', 'refresh_token' => 'new-refresh', 'expires_in' => 3600]),
            $this->jsonResponse(401, ['error' => 'invalid_token']),
        );

        $response = $client->sendAuthorizedRequest(new Request('GET', 'https://api.example.com/secure'));

        self::assertSame(401, $response->getStatusCode());
        self::assertSame(3, $http->requestCount());
    }

    public function test401WithoutRefreshTokenNotRetried(): void
    {
        $http = new FakeHttpClient();
        $store = new InMemoryTokenStore();
        $store->save(new OAuth2Token('access', expiresAt: 9999999999));
        $client = new OAuth2Client($this->options(), $http, tokenStore: $store);
        $http->enqueue($this->jsonResponse(401, ['error' => 'invalid_token']));

        $response = $client->sendAuthorizedRequest(new Request('GET', 'https://api.example.com/secure'));

        self::assertSame(401, $response->getStatusCode());
        self::assertSame(1, $http->requestCount());
    }

    public function testPostBodyIsSeekableForRetry(): void
    {
        $http = new FakeHttpClient();
        $store = new InMemoryTokenStore();
        $store->save(new OAuth2Token('old-access', 'Bearer', 'old-refresh', 9999999999));
        $client = new OAuth2Client($this->options(), $http, tokenStore: $store);
        $http->enqueue(
            $this->jsonResponse(401, []),
            $this->jsonResponse(200, ['access_token' => 'new-access', 'expires_in' => 3600]),
            $this->jsonResponse(200, []),
        );

        $client->sendAuthorizedRequest(new Request('POST', 'https://api.example.com/secure', [], '{"a":1}'));

        self::assertSame('{"a":1}', (string) $http->requests()[2]->getBody());
        self::assertSame('Bearer new-access', $http->requests()[2]->getHeaderLine('Authorization'));
    }
}
