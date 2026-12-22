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
use Renesans\Oidc\Client\DiscoveryCacheInterface;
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

        try {
            ProviderMetadata::fromArray(['authorization_endpoint' => 'http://op.example.com/authorize'] + $valid, $issuer);
            self::fail('Expected plain HTTP endpoint rejection');
        } catch (DiscoveryException) {
            self::addToAssertionCount(1);
        }

        try {
            ProviderMetadata::fromArray(['authorization_endpoint' => 'https://evil.example.com/authorize'] + $valid, $issuer);
            self::fail('Expected cross-host endpoint rejection');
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

        $failing = new class () implements ClientInterface, NonRedirectingHttpClientInterface, AddressFilteringHttpClientInterface {
            public function withAddressFilter(\Closure $addressFilter): ClientInterface
            {
                return $this;
            }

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

    #[Test]
    public function optionsRequireHttpsAndAllowLoopbackHttpOnlyWithExplicitFlag(): void
    {
        $this->assertOidcOptionsRejected(static fn (): OidcOptions => new OidcOptions(
            'http://op.example.com',
            'client-1',
            null,
            'https://client.example/callback',
        ));
        $this->assertOidcOptionsRejected(static fn (): OidcOptions => new OidcOptions(
            'http://localhost:8080',
            'client-1',
            null,
            'https://client.example/callback',
        ));
        $this->assertOidcOptionsRejected(static fn (): OidcOptions => new OidcOptions(
            'http://op.example.com',
            'client-1',
            null,
            'https://client.example/callback',
            allowInsecureHttp: true,
        ));
        $this->assertOidcOptionsRejected(static fn (): OidcOptions => new OidcOptions(
            'https://user:pass@op.example.com',
            'client-1',
            null,
            'https://client.example/callback',
        ));
        $this->assertOidcOptionsRejected(static fn (): OidcOptions => new OidcOptions(
            'https://op.example.com#fragment',
            'client-1',
            null,
            'https://client.example/callback',
        ));

        $localhost = new OidcOptions(
            'http://localhost:8080/',
            'client-1',
            null,
            'http://localhost:3000/callback',
            allowInsecureHttp: true,
            allowedEndpointHosts: ['api.localhost'],
        );
        self::assertSame('http://localhost:8080', $localhost->issuer);
        self::assertTrue($localhost->allowInsecureHttp);
        self::assertSame(['api.localhost'], $localhost->allowedEndpointHosts);

        $loopbackV4 = new OidcOptions(
            'http://127.0.0.1:9000',
            'client-1',
            null,
            'https://client.example/callback',
            allowInsecureHttp: true,
        );
        self::assertSame('http://127.0.0.1:9000', $loopbackV4->issuer);
    }

    #[Test]
    public function metadataRejectsHttpEndpointsByDefaultAndAllowsFlaggedLoopback(): void
    {
        $issuer = 'https://op.example.com';
        $data = $this->providerMetadata()->toArray();
        $httpToken = $data;
        $httpToken['token_endpoint'] = 'http://op.example.com/token';

        try {
            ProviderMetadata::fromArray($httpToken, $issuer);
            self::fail('Expected HTTP token endpoint rejection');
        } catch (DiscoveryException) {
            self::addToAssertionCount(1);
        }

        $httpIssuer = 'http://op.example.com';
        $httpIssuerData = array_merge($data, [
            'issuer' => $httpIssuer,
            'authorization_endpoint' => $httpIssuer . '/authorize',
            'token_endpoint' => $httpIssuer . '/token',
            'jwks_uri' => $httpIssuer . '/jwks',
        ]);

        try {
            ProviderMetadata::fromArray($httpIssuerData, $httpIssuer);
            self::fail('Expected HTTP issuer rejection');
        } catch (DiscoveryException) {
            self::addToAssertionCount(1);
        }

        $localhostMetadata = ProviderMetadata::fromArray(
            [
                'issuer' => 'http://localhost:8080',
                'authorization_endpoint' => 'http://localhost:8080/authorize',
                'token_endpoint' => 'http://localhost:8080/token',
                'jwks_uri' => 'http://localhost:8080/jwks',
                'userinfo_endpoint' => 'http://api.localhost:8080/userinfo',
                'response_types_supported' => ['code'],
                'subject_types_supported' => ['public'],
                'id_token_signing_alg_values_supported' => ['RS256'],
            ],
            'http://localhost:8080',
            ['api.localhost'],
            true,
        );
        self::assertSame('http://localhost:8080', $localhostMetadata->issuer);
        self::assertTrue($localhostMetadata->allowInsecureHttp);
        self::assertSame(['api.localhost'], $localhostMetadata->allowedEndpointHosts);

        $noFlag = $data;
        $noFlag['userinfo_endpoint'] = 'http://localhost:8080/userinfo';
        try {
            ProviderMetadata::fromArray($noFlag, $issuer);
            self::fail('Expected non-loopback issuer to reject loopback endpoint');
        } catch (DiscoveryException) {
            self::addToAssertionCount(1);
        }
    }

    #[Test]
    public function metadataRejectsUserinfoFragmentAndUntrustedEndpointHosts(): void
    {
        $issuer = 'https://op.example.com';
        $valid = $this->providerMetadata()->toArray();

        foreach ([
            ['authorization_endpoint' => 'https://user:pass@op.example.com/authorize'],
            ['authorization_endpoint' => 'https://op.example.com/authorize#frag'],
            ['token_endpoint' => 'https://evil.example.com/token'],
            ['jwks_uri' => 'https://evil.example.com/jwks'],
            ['userinfo_endpoint' => 'https://127.0.0.1/userinfo'],
            ['device_authorization_endpoint' => 'https://evil.example.com/device'],
            ['issuer' => 'https://user:pass@op.example.com'],
        ] as $override) {
            try {
                ProviderMetadata::fromArray($override + $valid, $issuer);
                self::fail('Expected metadata rejection for ' . implode(', ', array_keys($override)));
            } catch (DiscoveryException) {
                self::addToAssertionCount(1);
            }
        }

        $crossHost = ProviderMetadata::fromArray(
            [
                'token_endpoint' => 'https://oauth2.googleapis.com/token',
            ] + $valid,
            $issuer,
            ['oauth2.googleapis.com'],
        );
        self::assertSame('https://oauth2.googleapis.com/token', $crossHost->tokenEndpoint);

        $wildcard = ProviderMetadata::fromArray(
            [
                'jwks_uri' => 'https://keys.cdn.example.com/jwks',
            ] + $valid,
            $issuer,
            ['*.example.com'],
        );
        self::assertSame('https://keys.cdn.example.com/jwks', $wildcard->jwksUri);
    }

    #[Test]
    public function discoveryRequiresHttpsExceptExplicitLoopbackOptIn(): void
    {
        $http = new FakeHttpClient();
        $discovery = new DiscoveryClient($http, null, $this->clock());

        try {
            $discovery->discover('http://op.example.com');
            self::fail('Expected HTTP issuer rejection in production mode');
        } catch (DiscoveryException) {
            self::addToAssertionCount(1);
        }
        self::assertSame(0, $http->requestCount());

        $localhost = 'http://localhost:8080';
        $document = [
            'issuer' => $localhost,
            'authorization_endpoint' => $localhost . '/authorize',
            'token_endpoint' => $localhost . '/token',
            'jwks_uri' => $localhost . '/jwks',
            'response_types_supported' => ['code'],
            'subject_types_supported' => ['public'],
            'id_token_signing_alg_values_supported' => ['RS256'],
        ];
        $http->enqueue($this->jsonResponse($document));
        $allowed = new DiscoveryClient($http, null, $this->clock(), allowInsecureHttp: true);
        $metadata = $allowed->discover($localhost);
        self::assertSame($localhost, $metadata->issuer);
        self::assertSame($localhost . '/authorize', $metadata->authorizationEndpoint);

        $http->enqueue($this->jsonResponse($document));
        try {
            $discovery->discover($localhost);
            self::fail('Expected localhost HTTP discovery rejection without flag');
        } catch (DiscoveryException) {
            self::addToAssertionCount(1);
        }

        $http->enqueue($this->jsonResponse([
            'token_endpoint' => 'https://evil.example.com/token',
        ] + $this->providerMetadata()->toArray()));
        try {
            $discovery->discover('https://op.example.com');
            self::fail('Expected untrusted endpoint host rejection');
        } catch (DiscoveryException) {
            self::addToAssertionCount(1);
        }
    }

    #[Test]
    public function cachedMetadataIsRevalidatedAgainstRequestedIssuerAndCurrentOptions(): void
    {
        $badIssuer = 'http://localhost:8080';
        $badMetadata = ProviderMetadata::fromArray([
            'issuer' => $badIssuer,
            'authorization_endpoint' => $badIssuer . '/authorize',
            'token_endpoint' => $badIssuer . '/token',
            'jwks_uri' => $badIssuer . '/jwks',
            'response_types_supported' => ['code'],
            'subject_types_supported' => ['public'],
            'id_token_signing_alg_values_supported' => ['RS256'],
        ], $badIssuer, [], true);

        $badHttp = $this->providerMetadata()->toArray();
        $badHttp['token_endpoint'] = 'http://localhost:8080/token';
        $badHttp['userinfo_endpoint'] = 'http://localhost:8080/userinfo';
        $badHttpMetadata = ProviderMetadata::fromArray($badHttp, 'https://op.example.com', ['localhost'], true);

        $badCrossHost = $this->providerMetadata()->toArray();
        $badCrossHost['token_endpoint'] = 'https://api.allowed.example/token';
        $badCrossHostMetadata = ProviderMetadata::fromArray($badCrossHost, 'https://op.example.com', ['api.allowed.example']);

        foreach ([$badMetadata, $badHttpMetadata, $badCrossHostMetadata] as $poisoned) {
            $cache = new class ($poisoned) implements DiscoveryCacheInterface {
                public int $gets = 0;

                public int $deletes = 0;

                public int $sets = 0;

                public function __construct(private ?ProviderMetadata $metadata)
                {
                }

                public function get(string $issuer, ?int $now = null): ?ProviderMetadata
                {
                    $this->gets++;

                    return $this->metadata;
                }

                public function set(string $issuer, ProviderMetadata $metadata, ?int $expiresAt = null): void
                {
                    $this->sets++;
                    $this->metadata = $metadata;
                }

                public function delete(string $issuer): void
                {
                    $this->deletes++;
                    $this->metadata = null;
                }
            };
            $http = new FakeHttpClient();
            $http->enqueue($this->jsonResponse($this->providerMetadata()->toArray()));
            $discovery = new DiscoveryClient($http, $cache, $this->clock());

            $metadata = $discovery->discover('https://op.example.com');

            self::assertSame('https://op.example.com', $metadata->issuer);
            self::assertSame('https://op.example.com/token', $metadata->tokenEndpoint);
            self::assertTrue($cache->gets >= 1);
            self::assertSame(1, $cache->deletes);
            self::assertSame(1, $http->requestCount());
            self::assertSame(1, $cache->sets);
            self::assertSame('https://op.example.com', $cache->get('https://op.example.com')?->issuer);
        }
    }

    #[Test]
    public function inMemoryCacheRejectsMetadataStoredUnderAnotherIssuerKey(): void
    {
        $cache = new InMemoryDiscoveryCache($this->clock(), 3600);
        $metadata = $this->providerMetadata();
        $cache->set('https://other.example.com', $metadata);

        self::assertNull($cache->get('https://other.example.com'));
        self::assertSame(0, $cache->count());
    }

    #[Test]
    public function discoveryRejectsRedirectFromDiscoveryEndpoint(): void
    {
        $http = new FakeHttpClient();
        $http->enqueue(new \Renesans\Http\Message\Response(
            302,
            ['Location' => 'https://evil.example/discovery'],
            '',
        ));
        $discovery = new DiscoveryClient($http, null, $this->clock());

        try {
            $discovery->discover('https://op.example.com');
            self::fail('Expected discovery redirect rejection');
        } catch (DiscoveryException $exception) {
            self::assertStringContainsString('redirect', $exception->getMessage());
        }

        self::assertSame(1, $http->requestCount());
    }

    private function assertOidcOptionsRejected(callable $factory): void
    {
        try {
            $factory();
            self::fail('Expected InvalidConfigurationException');
        } catch (InvalidConfigurationException) {
            $this->addToAssertionCount(1);
        }
    }
}
