<?php

declare(strict_types=1);

namespace Renesans\Oidc\Tests\Client;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Renesans\Jwt\Key\KeySet;
use Renesans\Oidc\Client\DiscoveryClient;
use Renesans\Oidc\Client\JwksFetcher;
use Renesans\Oidc\Client\OidcClient;
use Renesans\Oidc\Client\RedisJwksCache;
use Renesans\Oidc\Provider\JwkExporter;
use Renesans\Oidc\Tests\Support\FakeHttpClient;
use Renesans\Oidc\Tests\Support\RedisOidcTestCase;

final class RedisJwksCacheTest extends RedisOidcTestCase
{
    #[Test]
    public function cacheRoundtripsKeysWithKidAndExpiresByClock(): void
    {
        $client = $this->createClient();
        $prefix = $this->redisPrefix . 'jwks:';
        $cache = new RedisJwksCache($client, $prefix, $this->clock(), 60);
        $rsa = $this->rsaKey('kid-rsa');
        $ec = $this->ecKey('kid-ec');
        $keys = new KeySet([$rsa, $ec]);

        $result = $this->runInCoroutine(function () use ($cache, $client, $prefix, $keys): array {
            $missing = $cache->get('https://issuer.example.com/jwks');
            $cache->set('https://issuer.example.com/jwks', $keys, $this->now + 30);
            $ttl = $client->ttl($prefix . 'https://issuer.example.com/jwks');
            $loaded = $cache->get('https://issuer.example.com/jwks');
            $beforeExpiry = $cache->get('https://issuer.example.com/jwks', $this->now + 29);
            $atExpiry = $cache->get('https://issuer.example.com/jwks', $this->now + 30);
            $existsAfterExpiry = $client->exists($prefix . 'https://issuer.example.com/jwks');

            return [$missing, $ttl, $loaded, $beforeExpiry, $atExpiry, $existsAfterExpiry];
        });

        self::assertNull($result[0]);
        self::assertIsInt($result[1]);
        self::assertGreaterThan(0, $result[1]);
        self::assertLessThanOrEqual(30, $result[1]);
        self::assertInstanceOf(KeySet::class, $result[2]);
        self::assertSame(2, $result[2]->count());
        self::assertSame('kid-rsa', $result[2]->keys()[0]->kid());
        self::assertSame('kid-ec', $result[2]->keys()[1]->kid());
        self::assertInstanceOf(KeySet::class, $result[3]);
        self::assertNull($result[4]);
        self::assertSame(0, $result[5]);
    }

    #[Test]
    public function cacheDeleteClearPrefixSeparationAndCorruptedPayload(): void
    {
        $client = $this->createClient();
        $primaryPrefix = $this->redisPrefix . 'jwks:';
        $otherPrefix = $this->redisPrefix . 'jwks-other:';
        $cache = new RedisJwksCache($client, $primaryPrefix, $this->clock());
        $other = new RedisJwksCache($client, $otherPrefix, $this->clock());
        $keys = new KeySet([$this->rsaKey('kid-1')]);

        $result = $this->runInCoroutine(function () use ($cache, $other, $client, $primaryPrefix, $keys): array {
            $cache->set('https://a.example.com/jwks', $keys);
            $cache->set('https://b.example.com/jwks', $keys);
            $other->set('https://other.example.com/jwks', $keys);

            $cache->delete('https://a.example.com/jwks');
            $deleted = $cache->get('https://a.example.com/jwks');
            $bStill = $cache->get('https://b.example.com/jwks');

            $client->set($primaryPrefix . 'https://corrupt.example.com/jwks', 'garbage');
            $corrupt = $cache->get('https://corrupt.example.com/jwks');
            $corruptExists = $client->exists($primaryPrefix . 'https://corrupt.example.com/jwks');

            $cache->clear();
            $bAfterClear = $cache->get('https://b.example.com/jwks');
            $otherAfterClear = $other->get('https://other.example.com/jwks');

            return [$deleted, $bStill, $corrupt, $corruptExists, $bAfterClear, $otherAfterClear];
        });

        self::assertNull($result[0]);
        self::assertInstanceOf(KeySet::class, $result[1]);
        self::assertNull($result[2]);
        self::assertSame(0, $result[3]);
        self::assertNull($result[4]);
        self::assertInstanceOf(KeySet::class, $result[5]);
    }

    #[Test]
    public function fetcherUsesRedisCacheForHitExpiryForceRefreshAndClear(): void
    {
        $client = $this->createClient();
        $prefix = $this->redisPrefix . 'jwks:';
        $http = new FakeHttpClient();
        $key = $this->rsaKey('kid-1');
        $http->enqueue(
            $this->jsonResponse($this->jwksFor($key)),
            $this->jsonResponse($this->jwksFor($key)),
            $this->jsonResponse($this->jwksFor($key)),
            $this->jsonResponse($this->jwksFor($key)),
            $this->jsonResponse($this->jwksFor($key)),
        );
        $cache = new RedisJwksCache($client, $prefix, $this->clock(), 60);
        $fetcher = new JwksFetcher($http, $this->clock(), 60, $cache);
        $jwksUri = 'https://op.example.com/jwks';

        $result = $this->runInCoroutine(function () use ($fetcher, $cache, $client, $http, $prefix, $jwksUri): array {
            $first = $fetcher->getKeys($jwksUri);
            $ttl = $client->ttl($prefix . $jwksUri);
            $second = $fetcher->getKeys($jwksUri);
            $countAfterHit = $http->requestCount();

            $this->now += 59;
            $fetcher->getKeys($jwksUri);
            $countAt59 = $http->requestCount();

            $this->now += 1;
            $fetcher->getKeys($jwksUri);
            $countAt60 = $http->requestCount();

            $fetcher->getKeys($jwksUri, true);
            $countAfterForce = $http->requestCount();

            $fetcher->clearCache($jwksUri);
            $cleared = $cache->get($jwksUri);
            $fetcher->getKeys($jwksUri);
            $countAfterClear = $http->requestCount();

            return [
                'first' => $first,
                'second' => $second,
                'ttl' => $ttl,
                'countAfterHit' => $countAfterHit,
                'countAt59' => $countAt59,
                'countAt60' => $countAt60,
                'countAfterForce' => $countAfterForce,
                'cleared' => $cleared,
                'countAfterClear' => $countAfterClear,
            ];
        });

        self::assertInstanceOf(KeySet::class, $result['first']);
        self::assertInstanceOf(KeySet::class, $result['second']);
        self::assertSame('kid-1', $result['first']->keys()[0]->kid());
        self::assertIsInt($result['ttl']);
        self::assertGreaterThan(0, $result['ttl']);
        self::assertLessThanOrEqual(60, $result['ttl']);
        self::assertSame(1, $result['countAfterHit']);
        self::assertSame(1, $result['countAt59']);
        self::assertSame(2, $result['countAt60']);
        self::assertSame(3, $result['countAfterForce']);
        self::assertNull($result['cleared']);
        self::assertSame(4, $result['countAfterClear']);
    }

    #[Test]
    public function fetcherSeparatesIssuersByJwksUriAndKeepsKids(): void
    {
        $client = $this->createClient();
        $prefix = $this->redisPrefix . 'jwks:';
        $http = new FakeHttpClient();
        $issuerOneKey = $this->rsaKey('issuer-one-kid');
        $issuerTwoKey = $this->rsaKey('issuer-two-kid');
        $http->route(function (RequestInterface $request) use ($issuerOneKey, $issuerTwoKey): ResponseInterface {
            if (str_contains((string) $request->getUri(), 'issuer-one')) {
                return $this->jsonResponse($this->jwksFor($issuerOneKey));
            }

            return $this->jsonResponse($this->jwksFor($issuerTwoKey));
        });
        $cache = new RedisJwksCache($client, $prefix, $this->clock(), 60);
        $fetcher = new JwksFetcher($http, $this->clock(), 60, $cache);
        $uriOne = 'https://issuer-one.example.com/jwks';
        $uriTwo = 'https://issuer-two.example.com/jwks';

        $result = $this->runInCoroutine(function () use ($fetcher, $cache, $http, $uriOne, $uriTwo): array {
            $one = $fetcher->getKeys($uriOne);
            $two = $fetcher->getKeys($uriTwo);
            $cachedOne = $fetcher->getKeys($uriOne);
            $cachedTwo = $fetcher->getKeys($uriTwo);
            $countAfterHits = $http->requestCount();

            $cache->delete($uriOne);
            $this->now += 60;
            $oneExpired = $cache->get($uriOne);
            $twoExpired = $cache->get($uriTwo);

            return [$one, $two, $cachedOne, $cachedTwo, $countAfterHits, $oneExpired, $twoExpired];
        });

        self::assertInstanceOf(KeySet::class, $result[0]);
        self::assertSame('issuer-one-kid', $result[0]->keys()[0]->kid());
        self::assertInstanceOf(KeySet::class, $result[1]);
        self::assertSame('issuer-two-kid', $result[1]->keys()[0]->kid());
        self::assertSame('issuer-one-kid', $result[2]->keys()[0]->kid());
        self::assertSame('issuer-two-kid', $result[3]->keys()[0]->kid());
        self::assertSame(2, $result[4]);
        self::assertNull($result[5]);
        self::assertNull($result[6]);
    }

    #[Test]
    public function unknownKidTriggersSingleForceRefreshWithRedisCache(): void
    {
        $client = $this->createClient();
        $prefix = $this->redisPrefix . 'jwks:';
        $http = new FakeHttpClient();
        $oldKey = $this->rsaKey('old-kid');
        $newKey = $this->rsaKey('new-kid');
        $jwksCalls = 0;
        $claims = [
            'iss' => 'https://op.example.com',
            'sub' => 'user-1',
            'aud' => 'client-1',
            'iat' => $this->now,
            'exp' => $this->now + 3600,
            'nonce' => 'nonce-1',
        ];
        $http->route(function (RequestInterface $request) use ($oldKey, $newKey, &$jwksCalls, $claims): ResponseInterface {
            $uri = (string) $request->getUri();

            if (str_ends_with($uri, '/jwks')) {
                $jwksCalls++;

                return $jwksCalls === 1
                    ? $this->jsonResponse($this->jwksFor($oldKey))
                    : $this->jsonResponse($this->jwksFor($oldKey, $newKey));
            }

            if (str_ends_with($uri, '/token')) {
                return $this->jsonResponse([
                    'access_token' => 'access-token-1',
                    'id_token' => $this->idToken($newKey, $claims),
                ]);
            }

            return $this->jsonResponse(['error' => 'not_found'], 404);
        });
        $cache = new RedisJwksCache($client, $prefix, $this->clock(), 60);
        $fetcher = new JwksFetcher($http, $this->clock(), 60, $cache);
        $discovery = new DiscoveryClient($http, null, $this->clock(), $this->providerMetadata());
        $oidc = new OidcClient($this->oidcOptions(), $http, null, $discovery, null, $fetcher, $this->clock());

        $result = $this->runInCoroutine(function () use ($oidc): array {
            $oidc->createAuthorizationUrl(state: 's', nonce: 'nonce-1');
            $authentication = $oidc->exchangeAuthorizationCode('code', 's');

            return [$authentication->subject(), $authentication->token->accessToken];
        });

        self::assertSame('user-1', $result[0]);
        self::assertSame('access-token-1', $result[1]);
        self::assertSame(2, $jwksCalls);
        self::assertSame(3, $http->requestCount());
    }

    #[Test]
    public function forcedRefreshCooldownIsSharedAcrossFetchersViaRedis(): void
    {
        $client = $this->createClient();
        $prefix = $this->redisPrefix . 'jwks:';
        $http = new FakeHttpClient();
        $key = $this->rsaKey('kid-1');
        $http->route(fn (RequestInterface $request): ResponseInterface => $this->jsonResponse($this->jwksFor($key)));
        $cacheOne = new RedisJwksCache($client, $prefix, $this->clock(), 60);
        $cacheTwo = new RedisJwksCache($client, $prefix, $this->clock(), 60);
        $fetcherOne = new JwksFetcher($http, $this->clock(), 60, $cacheOne, false, false, 30);
        $fetcherTwo = new JwksFetcher($http, $this->clock(), 60, $cacheTwo, false, false, 30);
        $uri = 'https://op.example.com/jwks';

        $result = $this->runInCoroutine(function () use ($fetcherOne, $fetcherTwo, $http, $uri): array {
            $fetcherOne->getKeys($uri);
            $afterWarm = $http->requestCount();
            $fetcherOne->getKeys($uri, true);
            $afterFirstForce = $http->requestCount();
            $second = $fetcherTwo->getKeys($uri, true);
            $afterSecondForce = $http->requestCount();
            $this->now += 29;
            $fetcherTwo->getKeys($uri, true);
            $afterCooldownMinusOne = $http->requestCount();
            $this->now += 1;
            $fetcherTwo->getKeys($uri, true);
            $afterCooldown = $http->requestCount();

            return [
                $afterWarm,
                $afterFirstForce,
                $second,
                $afterSecondForce,
                $afterCooldownMinusOne,
                $afterCooldown,
            ];
        });

        self::assertSame(1, $result[0]);
        self::assertSame(2, $result[1]);
        self::assertInstanceOf(KeySet::class, $result[2]);
        self::assertSame(2, $result[3]);
        self::assertSame(2, $result[4]);
        self::assertSame(3, $result[5]);
    }

    #[Test]
    public function preservesMissingAlgorithmAndRejectsForeignJwksUri(): void
    {
        $client = $this->createClient();
        $prefix = $this->redisPrefix . 'jwks:';
        $cache = new RedisJwksCache($client, $prefix, $this->clock(), 60);
        $unpinned = $this->rsaKey('rsa-unpinned', null);
        $uri = 'https://issuer.example.com/jwks';

        $result = $this->runInCoroutine(function () use ($cache, $client, $prefix, $unpinned, $uri): array {
            $cache->set($uri, new KeySet([$unpinned]), $this->now + 60);
            $loaded = $cache->get($uri);
            $resolved = $loaded?->resolve('rsa-unpinned', 'RS512');

            $raw = $client->get($prefix . $uri);
            self::assertIsString($raw);
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            self::assertArrayNotHasKey('alg', $decoded['keys'][0]);

            $foreign = json_encode([
                'jwks_uri' => 'https://other.example.com/jwks',
                'keys' => $decoded['keys'],
                'expires_at' => $this->now + 60,
            ], JSON_THROW_ON_ERROR);
            $client->setex($prefix . $uri, 60, $foreign);
            $rejected = $cache->get($uri);
            $exists = $client->exists($prefix . $uri);

            return [$resolved?->kid(), $rejected, $exists];
        });

        self::assertSame('rsa-unpinned', $result[0]);
        self::assertNull($result[1]);
        self::assertSame(0, $result[2]);
    }

    #[Test]
    public function rejectsInvalidConfiguration(): void
    {
        $client = $this->createClient();

        try {
            new RedisJwksCache($client, '');
            self::fail('Expected invalid prefix');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        $this->expectException(InvalidArgumentException::class);
        new RedisJwksCache($client, $this->redisPrefix . 'jwks:', null, 0);
    }

    #[Test]
    public function cachedKeysInvalidateOnRawChangeExpiryAndKeySetUpdates(): void
    {
        $client = $this->createClient();
        $prefix = $this->redisPrefix . 'jwks:';
        $cache = new RedisJwksCache($client, $prefix, $this->clock(), 60);
        $uri = 'https://issuer.example.com/jwks';
        $firstKey = $this->rsaKey('kid-1');
        $replacementKey = $this->rsaKey('kid-2');
        $extraKey = $this->ecKey('kid-ec');

        $result = $this->runInCoroutine(function () use ($cache, $client, $prefix, $uri, $firstKey, $replacementKey, $extraKey): array {
            $cache->set($uri, new KeySet([$firstKey]), $this->now + 30);
            $first = $cache->get($uri, $this->now + 1);
            $second = $cache->get($uri, $this->now + 1);
            $sameObject = $first === $second;

            $replacementRaw = json_encode([
                'jwks_uri' => $uri,
                'keys' => [JwkExporter::export($replacementKey)],
                'expires_at' => $this->now + 30,
            ], JSON_THROW_ON_ERROR);
            $client->set($prefix . $uri, $replacementRaw);
            $changed = $cache->get($uri, $this->now + 2);
            $expired = $cache->get($uri, $this->now + 30);
            $existsAfterExpiry = $client->exists($prefix . $uri);

            $keys = new KeySet([$firstKey]);
            $cache->set($uri, $keys, $this->now + 60);
            $warm = $cache->get($uri, $this->now + 3);
            $keys->add($extraKey);
            $cache->set($uri, $keys, $this->now + 60);
            $updated = $cache->get($uri, $this->now + 3);
            $updatedKids = [];

            if ($updated !== null) {
                foreach ($updated->keys() as $key) {
                    $updatedKids[] = $key->kid();
                }
            }

            $client->set($prefix . $uri, 'garbage');
            $corrupt = $cache->get($uri, $this->now + 3);
            $existsAfterCorrupt = $client->exists($prefix . $uri);

            return [
                $first?->keys()[0]->kid(),
                $second?->count(),
                $changed?->keys()[0]->kid(),
                $expired,
                $existsAfterExpiry,
                $warm?->count(),
                $updatedKids,
                $corrupt,
                $existsAfterCorrupt,
                $sameObject,
            ];
        });

        self::assertSame('kid-1', $result[0]);
        self::assertSame(1, $result[1]);
        self::assertSame('kid-2', $result[2]);
        self::assertNull($result[3]);
        self::assertSame(0, $result[4]);
        self::assertSame(1, $result[5]);
        self::assertSame(['kid-1', 'kid-ec'], $result[6]);
        self::assertNull($result[7]);
        self::assertSame(0, $result[8]);
        self::assertTrue($result[9]);
    }
}
