<?php

declare(strict_types=1);

namespace Renesans\AuthStorage\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Renesans\AuthStorage\Oidc\DatabaseDiscoveryCache;
use Renesans\AuthStorage\Oidc\DatabaseJwksCache;
use Renesans\AuthStorage\Oidc\DatabaseOidcAuthorizationStateStore;
use Renesans\AuthStorage\TableNames;
use Renesans\Http\Message\Response;
use Renesans\Jwt\Algorithm;
use Renesans\Jwt\Key\KeySet;
use Renesans\Jwt\Key\RsaKey;
use Renesans\Oidc\Client\DiscoveryClient;
use Renesans\Oidc\Client\AddressFilteringHttpClientInterface;
use Renesans\Oidc\Client\NonRedirectingHttpClientInterface;
use Renesans\Oidc\Client\JwksFetcher;
use Renesans\Oidc\Client\OidcAuthorizationRequest;
use Renesans\Oidc\Client\OidcAuthorizationState;
use Renesans\Oidc\Client\OidcClient;
use Renesans\Oidc\Client\OidcOptions;
use Renesans\Oidc\Client\ProviderMetadata;
use Renesans\Oidc\Exception\DiscoveryException;
use Renesans\Oidc\Exception\JwksException;
use Renesans\Oidc\Exception\OidcException;
use Renesans\Oidc\Provider\JwkExporter;

use function Renesans\Coroutine\all;
use function Renesans\Coroutine\async;

abstract class AbstractOidcStoreTestCase extends AbstractDatabaseTestCase
{
    private static ?string $rsaPem = null;

    #[Test]
    public function oidcAuthorizationStateStorePersistsConsumesExpiresAndCollects(): void
    {
        $this->runCoroutine(function (): void {
            $now = 1000;
            $clock = static function () use (&$now): int {
                return $now;
            };
            $store = new DatabaseOidcAuthorizationStateStore($this->connection, $this->tablePrefix, $clock);
            $state = new OidcAuthorizationState(
                'state-1',
                'verifier-1',
                'https://app.example.com/callback',
                ['openid', 'email'],
                'nonce-1',
                1000,
                2000,
                300,
            );
            $store->save($state);
            $consumed = $store->consume('state-1', 1000);
            self::assertNotNull($consumed);
            self::assertSame('state-1', $consumed->state);
            self::assertSame('verifier-1', $consumed->codeVerifier);
            self::assertSame('https://app.example.com/callback', $consumed->redirectUri);
            self::assertSame(['openid', 'email'], $consumed->scopes);
            self::assertSame('nonce-1', $consumed->nonce);
            self::assertSame(1000, $consumed->createdAt);
            self::assertSame(2000, $consumed->expiresAt);
            self::assertSame(300, $consumed->maxAge);
            self::assertNull($store->consume('state-1', 1000));
            self::assertNull($store->consume('missing', 1000));

            $store->save(new OidcAuthorizationState('expired', null, null, [], null, 1000, 1500));
            self::assertNull($store->consume('expired', 1500));
            $store->save(new OidcAuthorizationState('expired-save', null, null, [], null, 1000, 1000));
            self::assertNull($store->consume('expired-save', 1000));

            $store->save(new OidcAuthorizationState('keep', null, null, [], null, 1000, 3000));
            $store->save(new OidcAuthorizationState('old', null, null, [], null, 1000, 1100));
            $store->save(new OidcAuthorizationState('corrupt', null, null, [], null, 1000, 3000));
            $this->connection->execute(
                'UPDATE ' . $this->quotedTable(TableNames::OIDC_CLIENT_STATES)
                . ' SET payload = ? WHERE state_hash = ?',
                ['not-json', hash('sha256', 'corrupt')],
            );
            self::assertNull($store->consume('corrupt', 1000));
            $store->save(new OidcAuthorizationState('corrupt', null, null, [], null, 1000, 3000));
            $this->connection->execute(
                'UPDATE ' . $this->quotedTable(TableNames::OIDC_CLIENT_STATES)
                . ' SET payload = ? WHERE state_hash = ?',
                ['{"state":"corrupt","scopes":[1]}', hash('sha256', 'corrupt')],
            );
            self::assertSame(2, $store->cleanup(1500));
            self::assertSame(1, $store->count(1500));

            $now = 1000;
            $store->save(new OidcAuthorizationState('state-1', null, null, [], null, 1000, 1200));
            self::assertSame(1, $store->cleanup(1200));
        });
    }

    #[Test]
    public function oidcAuthorizationStateConsumeIsAtomicAndIsolatesPrefixes(): void
    {
        $this->runCoroutine(function (): void {
            $clock = static fn (): int => 1000;
            $store = new DatabaseOidcAuthorizationStateStore($this->connection, $this->tablePrefix, $clock);
            $secondConnection = $this->connectAnother(static::DRIVER);
            $secondStore = new DatabaseOidcAuthorizationStateStore($secondConnection, $this->tablePrefix, $clock);
            $store->save(new OidcAuthorizationState('concurrent', 'verifier', null, [], null, 1000, 2000));
            $results = all([
                async(static fn () => $store->consume('concurrent', 1000)),
                async(static fn () => $secondStore->consume('concurrent', 1000)),
            ])->await();
            $consumed = array_values(array_filter($results, static fn ($value): bool => $value !== null));
            self::assertCount(1, $consumed);
            self::assertSame('concurrent', $consumed[0]->state);

            $otherSchema = $this->createExtraSchema();
            $other = new DatabaseOidcAuthorizationStateStore($this->connection, $otherSchema->tablePrefix(), $clock);
            $store->save(new OidcAuthorizationState('shared', 'primary', null, [], null, 1000, 2000));
            $other->save(new OidcAuthorizationState('shared', 'other', null, [], null, 1000, 2000));
            self::assertSame('primary', $store->consume('shared', 1000)?->codeVerifier);
            self::assertSame('other', $other->consume('shared', 1000)?->codeVerifier);

            $this->expectException(OidcException::class);
            (new DatabaseOidcAuthorizationStateStore($this->connection, 'missing_tables_', $clock))->consume('x');
        });
    }

    #[Test]
    public function discoveryCacheRoundtripsExpiresDeletesClearsAndCollects(): void
    {
        $this->runCoroutine(function (): void {
            $now = 1000;
            $clock = static function () use (&$now): int {
                return $now;
            };
            $cache = new DatabaseDiscoveryCache($this->connection, $this->tablePrefix, $clock, 60);
            $metadata = $this->metadata('https://issuer.example.com');
            self::assertNull($cache->get('https://issuer.example.com'));
            $cache->set('https://issuer.example.com/', $metadata);
            $loaded = $cache->get('https://issuer.example.com');
            self::assertNotNull($loaded);
            self::assertSame('https://issuer.example.com', $loaded->issuer);
            self::assertSame('https://issuer.example.com/authorize', $loaded->authorizationEndpoint);
            self::assertSame('https://issuer.example.com/token', $loaded->tokenEndpoint);
            self::assertSame('https://issuer.example.com/jwks', $loaded->jwksUri);
            self::assertSame($metadata->toArray(), $loaded->toArray());
            self::assertNotNull($cache->get('https://issuer.example.com', 1059));
            self::assertNull($cache->get('https://issuer.example.com', 1060));
            self::assertSame(0, $cache->count(1060));

            $cache->set('https://issuer.example.com', $metadata, 2000);
            self::assertSame(1, $cache->count(1000));
            $cache->delete('https://issuer.example.com');
            self::assertNull($cache->get('https://issuer.example.com'));
            $cache->delete('https://issuer.example.com');

            $cache->set('https://a.example.com', $this->metadata('https://a.example.com'));
            $cache->set('https://b.example.com', $this->metadata('https://b.example.com'));
            $cache->clear();
            self::assertNull($cache->get('https://a.example.com'));
            self::assertSame(0, $cache->count());

            $cache->set('https://expired.example.com', $this->metadata('https://expired.example.com'), 1000);
            self::assertNull($cache->get('https://expired.example.com', 1000));
            $cache->set('https://keep.example.com', $this->metadata('https://keep.example.com'), 5000);
            $cache->set('https://expired-cleanup.example.com', $this->metadata('https://expired-cleanup.example.com'), 1200);
            $cache->set('https://corrupt.example.com', $this->metadata('https://corrupt.example.com'), 5000);
            $this->connection->execute(
                'UPDATE ' . $this->quotedTable(TableNames::OIDC_DISCOVERY_CACHE)
                . ' SET payload = ? WHERE issuer_hash = ?',
                ['not-json', hash('sha256', 'https://corrupt.example.com')],
            );
            self::assertNull($cache->get('https://corrupt.example.com', 1000));
            $cache->set('https://corrupt.example.com', $this->metadata('https://corrupt.example.com'), 5000);
            $this->connection->execute(
                'UPDATE ' . $this->quotedTable(TableNames::OIDC_DISCOVERY_CACHE)
                . ' SET payload = ? WHERE issuer_hash = ?',
                ['{"issuer":"https://corrupt.example.com","metadata":"bad"}', hash('sha256', 'https://corrupt.example.com')],
            );
            self::assertSame(2, $cache->cleanup(1500));
            self::assertSame(1, $cache->count(1500));

            try {
                new DatabaseDiscoveryCache($this->connection, $this->tablePrefix, $clock, 0);
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }

            $this->expectException(DiscoveryException::class);
            (new DatabaseDiscoveryCache($this->connection, 'missing_tables_', $clock))->get('https://issuer.example.com');
        });
    }

    #[Test]
    public function jwksCacheRoundtripsExpiresDeletesClearsAndCollects(): void
    {
        $this->runCoroutine(function (): void {
            $now = 1000;
            $clock = static function () use (&$now): int {
                return $now;
            };
            $cache = new DatabaseJwksCache($this->connection, $this->tablePrefix, $clock, 60);
            $keys = new KeySet([$this->rsaKey('kid-1'), $this->rsaKey('kid-2')]);
            $uri = 'https://issuer.example.com/jwks';
            self::assertNull($cache->get($uri));
            $cache->set($uri, $keys);
            $loaded = $cache->get($uri);
            self::assertNotNull($loaded);
            self::assertSame(2, $loaded->count());
            self::assertSame('kid-1', $loaded->keys()[0]->kid());
            self::assertSame('kid-2', $loaded->keys()[1]->kid());
            self::assertNotNull($cache->get($uri, 1059));
            self::assertNull($cache->get($uri, 1060));

            $cache->set($uri, $keys, 2000);
            $cache->delete($uri);
            self::assertNull($cache->get($uri));
            $cache->delete($uri);

            $otherUri = 'https://other.example.com/jwks';
            $cache->set($uri, $keys);
            $cache->set($otherUri, $keys);
            $cache->clear();
            self::assertNull($cache->get($uri));
            self::assertNull($cache->get($otherUri));

            $cache->set('https://expired.example.com/jwks', $keys, 1000);
            self::assertNull($cache->get('https://expired.example.com/jwks', 1000));
            $cache->set('https://keep.example.com/jwks', $keys, 5000);
            $cache->set('https://expired-cleanup.example.com/jwks', $keys, 1200);
            $cache->set('https://corrupt.example.com/jwks', $keys, 5000);
            $this->connection->execute(
                'UPDATE ' . $this->quotedTable(TableNames::OIDC_JWKS_CACHE)
                . ' SET payload = ? WHERE jwks_uri_hash = ?',
                ['not-json', hash('sha256', 'https://corrupt.example.com/jwks')],
            );
            self::assertNull($cache->get('https://corrupt.example.com/jwks', 1000));
            $cache->set('https://corrupt.example.com/jwks', $keys, 5000);
            $this->connection->execute(
                'UPDATE ' . $this->quotedTable(TableNames::OIDC_JWKS_CACHE)
                . ' SET payload = ? WHERE jwks_uri_hash = ?',
                ['{"keys":[{"kty":"RSA"}]}', hash('sha256', 'https://corrupt.example.com/jwks')],
            );
            self::assertNull($cache->get('https://corrupt.example.com/jwks', 1000));
            $cache->set('https://corrupt.example.com/jwks', $keys, 5000);
            $this->connection->execute(
                'UPDATE ' . $this->quotedTable(TableNames::OIDC_JWKS_CACHE)
                . ' SET payload = ? WHERE jwks_uri_hash = ?',
                ['{"keys":[]}', hash('sha256', 'https://corrupt.example.com/jwks')],
            );
            self::assertSame(2, $cache->cleanup(1500));
            self::assertSame(1, $cache->count(1500));

            try {
                new DatabaseJwksCache($this->connection, $this->tablePrefix, $clock, 0);
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }

            $this->expectException(JwksException::class);
            (new DatabaseJwksCache($this->connection, 'missing_tables_', $clock))->get($uri);
        });
    }

    #[Test]
    public function cachesIntegrateWithDiscoveryClientAndJwksFetcher(): void
    {
        $this->runCoroutine(function (): void {
            $now = 1000;
            $clock = static function () use (&$now): int {
                return $now;
            };
            $metadataJson = json_encode($this->metadata('https://issuer.example.com')->toArray(), JSON_THROW_ON_ERROR);
            $key = $this->rsaKey('kid-1');
            $jwksJson = json_encode(JwkExporter::exportKeys(new KeySet([$key])), JSON_THROW_ON_ERROR);
            $http = new class () implements ClientInterface, NonRedirectingHttpClientInterface, AddressFilteringHttpClientInterface {
                public function withAddressFilter(\Closure $addressFilter): ClientInterface
                {
                    return $this;
                }

                public int $requests = 0;
                public string $body = '';

                public function sendRequest(RequestInterface $request): ResponseInterface
                {
                    $this->requests++;

                    return new Response(200, ['Content-Type' => 'application/json'], $this->body);
                }
            };
            $http->body = $metadataJson;
            $discoveryCache = new DatabaseDiscoveryCache($this->connection, $this->tablePrefix, $clock, 60);
            $discovery = new DiscoveryClient($http, $discoveryCache, $clock);
            $first = $discovery->discover('https://issuer.example.com', 60);
            $second = $discovery->discover('https://issuer.example.com', 60);
            self::assertSame(1, $http->requests);
            self::assertSame($first->issuer, $second->issuer);
            $now = 1061;
            $discovery->discover('https://issuer.example.com', 60);
            self::assertSame(2, $http->requests);

            $now = 1000;
            $http->body = $jwksJson;
            $http->requests = 0;
            $jwksCache = new DatabaseJwksCache($this->connection, $this->tablePrefix, $clock, 60);
            $fetcher = new JwksFetcher($http, $clock, 60, $jwksCache);
            $uri = 'https://issuer.example.com/jwks';
            self::assertSame('kid-1', $fetcher->getKeys($uri)->keys()[0]->kid());
            self::assertSame('kid-1', $fetcher->getKeys($uri)->keys()[0]->kid());
            self::assertSame(1, $http->requests);
            $fetcher->getKeys($uri, true);
            self::assertSame(2, $http->requests);
            $fetcher->clearCache($uri);
            self::assertNull($jwksCache->get($uri, 1000));
            $fetcher->getKeys($uri);
            self::assertSame(3, $http->requests);
        });
    }

    #[Test]
    public function oidcAuthorizationStateStoreIntegratesWithOidcClient(): void
    {
        $this->runCoroutine(function (): void {
            $clock = static fn (): int => 1000;
            $store = new DatabaseOidcAuthorizationStateStore($this->connection, $this->tablePrefix, $clock);
            $metadata = $this->metadata('https://issuer.example.com');
            $http = new class () implements ClientInterface, NonRedirectingHttpClientInterface, AddressFilteringHttpClientInterface {
                public function withAddressFilter(\Closure $addressFilter): ClientInterface
                {
                    return $this;
                }

                public function sendRequest(RequestInterface $request): ResponseInterface
                {
                    throw new \LogicException('No HTTP request expected');
                }
            };
            $discovery = new DiscoveryClient($http, null, $clock, $metadata);
            $options = new OidcOptions(
                issuer: 'https://issuer.example.com',
                clientId: 'client-id',
                clientSecret: 'client-secret',
                redirectUri: 'https://app.example.com/callback',
                clock: $clock,
            );
            $client = new OidcClient($options, $http, null, $discovery, $store);
            $request = $client->createAuthorizationUrl(state: 'oidc-state', nonce: 'oidc-nonce');
            self::assertInstanceOf(OidcAuthorizationRequest::class, $request);
            $stored = $store->consume('oidc-state', 1000);
            self::assertNotNull($stored);
            self::assertSame($request->codeVerifier, $stored->codeVerifier);
            self::assertSame('oidc-nonce', $stored->nonce);
            self::assertSame(['openid', 'profile', 'email'], $stored->scopes);
            self::assertNull($store->consume('oidc-state', 1000));
        });
    }

    private function metadata(string $issuer): ProviderMetadata
    {
        return ProviderMetadata::fromArray([
            'issuer' => $issuer,
            'authorization_endpoint' => $issuer . '/authorize',
            'token_endpoint' => $issuer . '/token',
            'jwks_uri' => $issuer . '/jwks',
            'response_types_supported' => ['code'],
            'subject_types_supported' => ['public'],
            'id_token_signing_alg_values_supported' => ['RS256'],
            'scopes_supported' => ['openid', 'profile', 'email'],
            'claims_supported' => ['sub', 'email'],
        ], $issuer);
    }

    private function rsaKey(string $kid): RsaKey
    {
        if (self::$rsaPem === null) {
            $resource = openssl_pkey_new([
                'private_key_bits' => 2048,
                'private_key_type' => OPENSSL_KEYTYPE_RSA,
            ]);
            self::assertNotFalse($resource);
            $pem = '';
            self::assertTrue(openssl_pkey_export($resource, $pem));
            self::$rsaPem = $pem;
        }

        return new RsaKey(self::$rsaPem, $kid, Algorithm::RS256);
    }
}
