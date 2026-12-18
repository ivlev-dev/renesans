<?php

declare(strict_types=1);

namespace Renesans\Oidc\Tests\Client;

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Renesans\Oidc\Client\DiscoveryClient;
use Renesans\Oidc\Client\InMemoryDiscoveryCache;
use Renesans\Oidc\Client\OidcDiscovery;
use Renesans\Oidc\Client\OidcOptions;
use Renesans\Oidc\Client\ProviderMetadata;
use Renesans\Oidc\Exception\DiscoveryException;
use Renesans\Oidc\Exception\InvalidConfigurationException;
use Renesans\Oidc\Tests\Support\FakeHttpClient;
use Renesans\Oidc\Tests\Support\OidcTestCase;

final class OptionsAndMetadataTest extends OidcTestCase
{
    #[Test]
    public function optionsNormalizeIssuerAndExposeDefaults(): void
    {
        $options = new OidcOptions(
            issuer: 'https://op.example.com/',
            clientId: 'client-1',
            clientSecret: null,
            redirectUri: 'https://client.example/callback',
            clock: $this->clock(),
        );

        self::assertSame('https://op.example.com', $options->issuer);
        self::assertSame('client-1', $options->clientId);
        self::assertNull($options->clientSecret);
        self::assertSame(['openid', 'profile', 'email'], $options->scopes);
        self::assertSame('code', $options->responseType);
        self::assertTrue($options->usePkce);
        self::assertSame(30, $options->leewaySeconds);
        self::assertSame(3600, $options->discoveryTtlSeconds);
        self::assertSame(OidcOptions::AUTH_NONE, $options->tokenEndpointAuthMethod);
        self::assertNull($options->maxAge);
        self::assertNull($options->postLogoutRedirectUri);
        self::assertSame($this->now, $options->now());
        $this->now += 15;
        self::assertSame($this->now, $options->now());
        self::assertNotNull($options->clock());
    }

    #[Test]
    public function optionsSupportCustomValuesAndSecretAuth(): void
    {
        $options = $this->oidcOptions([
            'issuer' => 'https://op.example.com///',
            'clientSecret' => 'secret',
            'scopes' => ['profile', 'email'],
            'usePkce' => false,
            'leewaySeconds' => 5,
            'discoveryTtlSeconds' => 60,
            'maxAge' => 120,
            'postLogoutRedirectUri' => 'https://client.example/logout',
            'tokenEndpointAuthMethod' => OidcOptions::AUTH_CLIENT_SECRET_POST,
        ]);

        self::assertSame('https://op.example.com', $options->issuer);
        self::assertSame(OidcOptions::AUTH_CLIENT_SECRET_POST, $options->tokenEndpointAuthMethod);
        self::assertSame(120, $options->maxAge);
        self::assertSame('https://client.example/logout', $options->postLogoutRedirectUri);
        self::assertSame('secret', $options->clientSecret);
        self::assertSame(['profile', 'email'], $options->scopes);
    }

    #[Test]
    public function optionsRejectInvalidValues(): void
    {
        $invalid = [
            static fn (): OidcOptions => new OidcOptions('', 'c', null, 'https://client.example/cb'),
            static fn (): OidcOptions => new OidcOptions('not-a-url', 'c', null, 'https://client.example/cb'),
            static fn (): OidcOptions => new OidcOptions('https://op.example.com', ' ', null, 'https://client.example/cb'),
            static fn (): OidcOptions => new OidcOptions('https://op.example.com', 'c', null, 'not-a-url'),
            static fn (): OidcOptions => new OidcOptions('https://op.example.com', 'c', null, 'https://client.example/cb', scopes: ['']),
            static fn (): OidcOptions => new OidcOptions('https://op.example.com', 'c', null, 'https://client.example/cb', scopes: ['a b']),
            static fn (): OidcOptions => new OidcOptions('https://op.example.com', 'c', null, 'https://client.example/cb', responseType: 'id_token'),
            static fn (): OidcOptions => new OidcOptions('https://op.example.com', 'c', null, 'https://client.example/cb', leewaySeconds: -1),
            static fn (): OidcOptions => new OidcOptions('https://op.example.com', 'c', null, 'https://client.example/cb', discoveryTtlSeconds: 0),
            static fn (): OidcOptions => new OidcOptions('https://op.example.com', 'c', null, 'https://client.example/cb', maxAge: -1),
            static fn (): OidcOptions => new OidcOptions('https://op.example.com', 'c', null, 'https://client.example/cb', postLogoutRedirectUri: 'bad'),
            static fn (): OidcOptions => new OidcOptions('https://op.example.com', 'c', null, 'https://client.example/cb', tokenEndpointAuthMethod: 'private_key_jwt'),
            static fn (): OidcOptions => new OidcOptions('https://op.example.com', 'c', null, 'https://client.example/cb', tokenEndpointAuthMethod: OidcOptions::AUTH_CLIENT_SECRET_BASIC),
            static fn (): OidcOptions => new OidcOptions('https://op.example.com', 'c', 's', 'https://client.example/cb', tokenEndpointAuthMethod: OidcOptions::AUTH_NONE),
        ];

        foreach ($invalid as $factory) {
            try {
                $factory();
                self::fail('Expected InvalidConfigurationException');
            } catch (InvalidConfigurationException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function optionsTreatEmptyClientSecretAsPublic(): void
    {
        $options = $this->oidcOptions(['clientSecret' => '']);

        self::assertNull($options->clientSecret);
        self::assertSame(OidcOptions::AUTH_NONE, $options->tokenEndpointAuthMethod);
    }

    #[Test]
    public function metadataParsesValidDocumentAndDefaultsOptionalFields(): void
    {
        $issuer = 'https://op.example.com';
        $metadata = ProviderMetadata::fromArray([
            'issuer' => $issuer . '/',
            'authorization_endpoint' => $issuer . '/authorize',
            'token_endpoint' => $issuer . '/token',
            'jwks_uri' => $issuer . '/jwks',
            'response_types_supported' => ['code'],
            'subject_types_supported' => ['public'],
            'id_token_signing_alg_values_supported' => ['RS256'],
        ], $issuer . '/');

        self::assertSame($issuer, $metadata->issuer);
        self::assertSame($issuer . '/authorize', $metadata->authorizationEndpoint);
        self::assertSame($issuer . '/token', $metadata->tokenEndpoint);
        self::assertSame($issuer . '/jwks', $metadata->jwksUri);
        self::assertNull($metadata->userinfoEndpoint);
        self::assertNull($metadata->revocationEndpoint);
        self::assertNull($metadata->endSessionEndpoint);
        self::assertNull($metadata->introspectionEndpoint);
        self::assertNull($metadata->scopesSupported);
        self::assertSame(['client_secret_basic', 'client_secret_post', 'none'], $metadata->tokenEndpointAuthMethodsSupported);
        self::assertSame(['S256', 'plain'], $metadata->codeChallengeMethodsSupported);
        self::assertSame([], $metadata->claimsSupported);
        self::assertTrue($metadata->supportsCodeFlow());
        self::assertTrue($metadata->supportsSigningAlgorithm('RS256'));
        self::assertFalse($metadata->supportsSigningAlgorithm('ES256'));

        $array = $metadata->toArray();
        self::assertSame($issuer, $array['issuer']);
        self::assertSame(['code'], $array['response_types_supported']);
        self::assertArrayNotHasKey('userinfo_endpoint', $array);
    }

    #[Test]
    public function metadataRejectsIssuerMismatchAndMissingFields(): void
    {
        $issuer = 'https://op.example.com';
        $valid = [
            'issuer' => $issuer,
            'authorization_endpoint' => $issuer . '/authorize',
            'token_endpoint' => $issuer . '/token',
            'jwks_uri' => $issuer . '/jwks',
            'response_types_supported' => ['code'],
            'subject_types_supported' => ['public'],
            'id_token_signing_alg_values_supported' => ['RS256'],
        ];

        try {
            ProviderMetadata::fromArray(['issuer' => 'https://evil.example.com'] + $valid, $issuer);
            self::fail('Expected issuer mismatch');
        } catch (DiscoveryException) {
            self::addToAssertionCount(1);
        }

        foreach (['issuer', 'authorization_endpoint', 'token_endpoint', 'jwks_uri', 'response_types_supported', 'subject_types_supported', 'id_token_signing_alg_values_supported'] as $field) {
            $document = $valid;
            unset($document[$field]);

            try {
                ProviderMetadata::fromArray($document, $issuer);
                self::fail('Expected missing field failure for ' . $field);
            } catch (DiscoveryException) {
                self::addToAssertionCount(1);
            }
        }

        try {
            ProviderMetadata::fromArray(['response_types_supported' => ['token']] + $valid, $issuer);
            self::fail('Expected unsupported response type');
        } catch (DiscoveryException) {
            self::addToAssertionCount(1);
        }

        try {
            ProviderMetadata::fromArray(['authorization_endpoint' => 'http:///broken'] + $valid, $issuer);
            self::fail('Expected invalid URL');
        } catch (DiscoveryException) {
            self::addToAssertionCount(1);
        }
    }

    #[Test]
    public function metadataDirectConstructorValidatesInputs(): void
    {
        $metadata = new ProviderMetadata(
            issuer: 'https://op.example.com/',
            authorizationEndpoint: 'https://op.example.com/authorize',
            tokenEndpoint: 'https://op.example.com/token',
            jwksUri: 'https://op.example.com/jwks',
        );

        self::assertSame('https://op.example.com', $metadata->issuer);

        $this->expectException(DiscoveryException::class);
        new ProviderMetadata(
            issuer: 'https://op.example.com',
            authorizationEndpoint: 'https://op.example.com/authorize',
            tokenEndpoint: 'https://op.example.com/token',
            jwksUri: 'https://op.example.com/jwks',
            responseTypesSupported: ['token'],
        );
    }

    #[Test]
    public function discoveryFetchesCachesAndRefreshesMetadata(): void
    {
        $http = new FakeHttpClient();
        $cache = new InMemoryDiscoveryCache($this->clock(), 3600);
        $discovery = new DiscoveryClient($http, $cache, $this->clock());
        $document = $this->providerMetadata()->toArray();
        $http->enqueue($this->jsonResponse($document), $this->jsonResponse(['issuer' => 'https://op.example.com'] + $document), $this->jsonResponse($document));

        $first = $discovery->discover('https://op.example.com/', 3600);
        self::assertSame('https://op.example.com', $first->issuer);
        self::assertSame(1, $http->requestCount());
        self::assertSame('GET', $http->lastRequest()->getMethod());
        self::assertSame('https://op.example.com/.well-known/openid-configuration', (string) $http->lastRequest()->getUri());
        self::assertSame('application/json', $http->lastRequest()->getHeaderLine('Accept'));

        $second = $discovery->discover('https://op.example.com', 3600);
        self::assertSame(1, $http->requestCount());
        self::assertSame($first->issuer, $second->issuer);

        $this->now += 3599;
        $discovery->discover('https://op.example.com', 3600);
        self::assertSame(1, $http->requestCount());

        $this->now += 1;
        $discovery->discover('https://op.example.com', 3600);
        self::assertSame(2, $http->requestCount());

        $discovery->discover('https://op.example.com', 3600, true);
        self::assertSame(3, $http->requestCount());
    }

    #[Test]
    public function discoverySupportsInjectedMetadataAndRejectsIssuerMismatch(): void
    {
        $http = new FakeHttpClient();
        $metadata = $this->providerMetadata();
        $discovery = new DiscoveryClient($http, null, $this->clock(), $metadata);

        self::assertSame($metadata, $discovery->discover('https://op.example.com/'));
        self::assertSame(0, $http->requestCount());

        $this->expectException(DiscoveryException::class);
        $discovery->discover('https://other.example.com');
    }

    #[Test]
    public function discoveryReportsHttpTransportAndJsonErrors(): void
    {
        $http = new FakeHttpClient();
        $discovery = new DiscoveryClient($http, null, $this->clock());

        $http->enqueue($this->jsonResponse(['error' => 'temporarily_unavailable'], 503));
        try {
            $discovery->discover('https://op.example.com');
            self::fail('Expected HTTP error');
        } catch (DiscoveryException $exception) {
            self::assertStringContainsString('503', $exception->getMessage());
        }

        $http->enqueue($this->jsonResponse('{not json'));
        try {
            $discovery->discover('https://op.example.com');
            self::fail('Expected JSON error');
        } catch (DiscoveryException $exception) {
            self::assertStringContainsString('JSON', $exception->getMessage());
        }

        $http->enqueue($this->jsonResponse('[1,2,3]'));
        try {
            $discovery->discover('https://op.example.com');
            self::fail('Expected object error');
        } catch (DiscoveryException $exception) {
            self::assertStringContainsString('JSON object', $exception->getMessage());
        }

        $http->enqueue($this->jsonResponse(['issuer' => 'https://op.example.com']));
        try {
            $discovery->discover('https://op.example.com');
            self::fail('Expected metadata validation error');
        } catch (DiscoveryException) {
            self::addToAssertionCount(1);
        }

        $failing = new class implements ClientInterface {
            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                throw new class ('network down') extends \RuntimeException implements ClientExceptionInterface {
                };
            }
        };
        $failingDiscovery = new DiscoveryClient($failing, null, $this->clock());
        try {
            $failingDiscovery->discover('https://op.example.com');
            self::fail('Expected transport error');
        } catch (DiscoveryException $exception) {
            self::assertStringContainsString('network down', $exception->getMessage());
        }
    }

    #[Test]
    public function discoveryRejectsInvalidTtlAndIssuer(): void
    {
        $discovery = new DiscoveryClient(new FakeHttpClient(), null, $this->clock());

        try {
            $discovery->discover('https://op.example.com', 0);
            self::fail('Expected ttl error');
        } catch (DiscoveryException) {
            self::addToAssertionCount(1);
        }

        try {
            $discovery->discover('not a url');
            self::fail('Expected issuer error');
        } catch (DiscoveryException) {
            self::addToAssertionCount(1);
        }
    }

    #[Test]
    public function inMemoryDiscoveryCacheHandlesTtlDeleteAndClear(): void
    {
        $cache = new InMemoryDiscoveryCache($this->clock(), 60);
        $metadata = $this->providerMetadata();

        $cache->set('https://op.example.com/', $metadata);
        self::assertSame($metadata, $cache->get('https://op.example.com'));
        self::assertSame(1, $cache->count());

        $this->now += 59;
        self::assertNotNull($cache->get('https://op.example.com'));
        $this->now += 1;
        self::assertNull($cache->get('https://op.example.com'));
        self::assertSame(0, $cache->count());

        $cache->set('https://op.example.com', $metadata, $this->now + 100);
        $cache->delete('https://op.example.com');
        self::assertNull($cache->get('https://op.example.com'));

        $cache->set('https://op.example.com', $metadata);
        $cache->clear();
        self::assertSame(0, $cache->count());

        $this->expectException(\InvalidArgumentException::class);
        new InMemoryDiscoveryCache($this->clock(), 0);
    }

    #[Test]
    public function oidcDiscoveryAliasWorks(): void
    {
        $http = new FakeHttpClient();
        $http->enqueue($this->jsonResponse($this->providerMetadata()->toArray()));
        $discovery = new OidcDiscovery($http, null, $this->clock());

        self::assertSame('https://op.example.com', $discovery->discover('https://op.example.com')->issuer);
    }

    #[Test]
    public function discoveryClientUsesCacheAcrossNormalizedIssuerVariants(): void
    {
        $http = new FakeHttpClient();
        $http->enqueue($this->jsonResponse($this->providerMetadata()->toArray()));
        $cache = new InMemoryDiscoveryCache($this->clock());
        $discovery = new DiscoveryClient($http, $cache, $this->clock());

        $first = $discovery->discover('https://op.example.com/');
        $second = $discovery->discover('https://op.example.com');

        self::assertSame($first, $second);
        self::assertSame(1, $http->requestCount());
    }
}
