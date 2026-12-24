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
use Renesans\Jwt\Key\KeySet;
use Renesans\Oidc\Client\JwksFetcher;
use Renesans\Oidc\Exception\JwksException;
use Renesans\Oidc\Tests\Support\FakeHttpClient;
use Renesans\Oidc\Tests\Support\OidcTestCase;

final class JwksFetcherTest extends OidcTestCase
{
    #[Test]
    public function fetchesAndCachesKeysWithTtl(): void
    {
        $http = new FakeHttpClient();
        $key = $this->rsaKey();
        $http->enqueue(
            $this->jsonResponse($this->jwksFor($key)),
            $this->jsonResponse($this->jwksFor($key)),
            $this->jsonResponse($this->jwksFor($key)),
        );
        $fetcher = new JwksFetcher($http, $this->clock(), 60);

        $first = $fetcher->getKeys('https://op.example.com/jwks');
        self::assertInstanceOf(KeySet::class, $first);
        self::assertSame(1, $first->count());
        self::assertSame(1, $http->requestCount());
        self::assertSame('GET', $http->lastRequest()->getMethod());
        self::assertSame('application/json', $http->lastRequest()->getHeaderLine('Accept'));

        $fetcher->getKeys('https://op.example.com/jwks');
        self::assertSame(1, $http->requestCount());

        $this->now += 59;
        $fetcher->getKeys('https://op.example.com/jwks');
        self::assertCount(1, $http->requests());

        $this->now += 1;
        $fetcher->getKeys('https://op.example.com/jwks');
        self::assertSame(2, $http->requestCount());

        $fetcher->getKeys('https://op.example.com/jwks', true);
        self::assertSame(3, $http->requestCount());

        $fetcher->clearCache('https://op.example.com/jwks');
        $http->enqueue($this->jsonResponse($this->jwksFor($key)));
        $fetcher->getKeys('https://op.example.com/jwks');
        self::assertSame(4, $http->requestCount());

        $fetcher->getKeys('https://op.example.com/jwks');
        $fetcher->clearCache();
        $http->enqueue($this->jsonResponse($this->jwksFor($key)));
        $fetcher->getKeys('https://op.example.com/jwks');
        self::assertSame(5, $http->requestCount());
    }

    #[Test]
    public function rejectsInvalidResponses(): void
    {
        $http = new FakeHttpClient();
        $fetcher = new JwksFetcher($http, $this->clock());

        $http->enqueue($this->jsonResponse(['error' => 'unavailable'], 503));
        try {
            $fetcher->getKeys('https://op.example.com/jwks');
            self::fail('Expected HTTP error');
        } catch (JwksException $exception) {
            self::assertStringContainsString('503', $exception->getMessage());
        }

        $http->enqueue($this->jsonResponse('{broken'));
        try {
            $fetcher->getKeys('https://op.example.com/jwks');
            self::fail('Expected JSON error');
        } catch (JwksException) {
            self::addToAssertionCount(1);
        }

        $http->enqueue($this->jsonResponse([]));
        try {
            $fetcher->getKeys('https://op.example.com/jwks');
            self::fail('Expected missing keys error');
        } catch (JwksException) {
            self::addToAssertionCount(1);
        }

        $http->enqueue($this->jsonResponse(['keys' => []]));
        try {
            $fetcher->getKeys('https://op.example.com/jwks');
            self::fail('Expected empty keys error');
        } catch (JwksException) {
            self::addToAssertionCount(1);
        }

        $http->enqueue($this->jsonResponse(['keys' => [['kty' => 'oct', 'k' => 'abc']]]));
        try {
            $fetcher->getKeys('https://op.example.com/jwks');
            self::fail('Expected unsupported key error');
        } catch (JwksException) {
            self::addToAssertionCount(1);
        }

        $http->enqueue($this->jsonResponse('', 200));
        try {
            $fetcher->getKeys('https://op.example.com/jwks');
            self::fail('Expected empty body error');
        } catch (JwksException) {
            self::addToAssertionCount(1);
        }
    }

    #[Test]
    public function throttlesForcedRefreshesAndPicksUpRotatedKeyAfterCooldown(): void
    {
        $http = new FakeHttpClient();
        $oldKey = $this->rsaKey('old-kid');
        $newKey = $this->rsaKey('new-kid');
        $requests = 0;
        $http->route(function (RequestInterface $request) use ($oldKey, $newKey, &$requests): ResponseInterface {
            $requests++;

            return $this->jsonResponse($requests >= 3 ? $this->jwksFor($oldKey, $newKey) : $this->jwksFor($oldKey));
        });
        $fetcher = new JwksFetcher($http, $this->clock(), 3600, null, false, false, 30);
        $uri = 'https://op.example.com/jwks';

        $first = $fetcher->getKeys($uri);
        self::assertSame(1, $first->count());
        self::assertSame('old-kid', $first->keys()[0]->kid());
        self::assertSame(1, $requests);

        $forced = $fetcher->getKeys($uri, true);
        self::assertSame(1, $forced->count());
        self::assertSame(2, $requests);

        $throttled = $fetcher->getKeys($uri, true);
        self::assertSame(1, $throttled->count());
        self::assertSame('old-kid', $throttled->keys()[0]->kid());
        self::assertSame(2, $requests);

        $this->now += 29;
        $stillThrottled = $fetcher->getKeys($uri, true);
        self::assertSame('old-kid', $stillThrottled->keys()[0]->kid());
        self::assertSame(2, $requests);

        $this->now += 1;
        $fresh = $fetcher->getKeys($uri, true);
        self::assertSame(2, $fresh->count());
        self::assertSame('new-kid', $fresh->keys()[1]->kid());
        self::assertSame(3, $requests);
    }

    #[Test]
    public function throttlesFailedForcedRefreshAndResetsOnClear(): void
    {
        $http = new FakeHttpClient();
        $key = $this->rsaKey('old-kid');
        $uri = 'https://op.example.com/jwks';
        $http->enqueue(
            $this->jsonResponse(['error' => 'unavailable'], 503),
            $this->jsonResponse($this->jwksFor($key)),
            $this->jsonResponse($this->jwksFor($key)),
        );
        $fetcher = new JwksFetcher($http, $this->clock(), 3600, null, false, false, 30);

        try {
            $fetcher->getKeys($uri, true);
            self::fail('Expected JWKS HTTP error');
        } catch (JwksException $exception) {
            self::assertStringContainsString('503', $exception->getMessage());
        }

        try {
            $fetcher->getKeys($uri, true);
            self::fail('Expected throttled refresh');
        } catch (JwksException $exception) {
            self::assertStringContainsString('throttled', $exception->getMessage());
        }

        self::assertSame(1, $http->requestCount());

        $this->now += 30;
        $recovered = $fetcher->getKeys($uri, true);
        self::assertSame('old-kid', $recovered->keys()[0]->kid());
        self::assertSame(2, $http->requestCount());

        $fetcher->clearCache($uri);
        $afterClear = $fetcher->getKeys($uri, true);
        self::assertSame('old-kid', $afterClear->keys()[0]->kid());
        self::assertSame(3, $http->requestCount());
    }

    #[Test]
    public function rejectsNegativeRefreshCooldown(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new JwksFetcher(new FakeHttpClient(), $this->clock(), 3600, null, false, false, -1);
    }

    #[Test]
    public function wrapsTransportErrorsAndValidatesTtl(): void
    {
        $failing = new class () implements ClientInterface, NonRedirectingHttpClientInterface, AddressFilteringHttpClientInterface {
            public function withAddressFilter(\Closure $addressFilter): ClientInterface
            {
                return $this;
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                throw new class ('connection refused') extends \RuntimeException implements ClientExceptionInterface {
                };
            }
        };
        $fetcher = new JwksFetcher($failing, $this->clock());

        try {
            $fetcher->getKeys('https://op.example.com/jwks');
            self::fail('Expected transport error');
        } catch (JwksException $exception) {
            self::assertStringContainsString('connection refused', $exception->getMessage());
        }

        $this->expectException(\InvalidArgumentException::class);
        new JwksFetcher($failing, $this->clock(), 0);
    }
}
