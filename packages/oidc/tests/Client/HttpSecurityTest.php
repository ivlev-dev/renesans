<?php

declare(strict_types=1);

namespace Renesans\Oidc\Tests\Client;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Renesans\Http\Client\HttpClient;
use Renesans\Http\Client\HttpClientOptions;
use Renesans\Http\Message\Response;
use Renesans\Oidc\Client\AddressFilteringHttpClientInterface;
use Renesans\Oidc\Client\DiscoveryClient;
use Renesans\Oidc\Client\Internal\OidcHttpTransport;
use Renesans\Oidc\Client\JwksFetcher;
use Renesans\Oidc\Client\NonRedirectingHttpClientInterface;
use Renesans\Oidc\Client\OidcClient;
use Renesans\Oidc\Client\OidcOptions;
use Renesans\Oidc\Client\ProviderMetadata;
use Renesans\Oidc\Client\TokenClient;
use Renesans\Oidc\Exception\DiscoveryException;
use Renesans\Oidc\Exception\InvalidConfigurationException;
use Renesans\Oidc\Exception\JwksException;
use Renesans\Oidc\Exception\OidcProviderException;
use Renesans\Oidc\Exception\UserInfoException;
use Renesans\Oidc\Support\EndpointAddressPolicy;
use Renesans\Oidc\Tests\Support\FakeHttpClient;
use Renesans\Oidc\Tests\Support\OidcTestCase;

final class HttpSecurityTest extends OidcTestCase
{
    #[Test]
    public function plainPsr18ClientIsRejectedUnlessUnsafeRedirectingOptInIsExplicit(): void
    {
        $plain = new class () implements ClientInterface {
            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                return new Response(200, ['Content-Type' => 'application/json'], '{}');
            }
        };

        $factories = [
            'discovery' => fn () => new DiscoveryClient($plain, null, $this->clock()),
            'token' => fn () => new TokenClient($this->oidcOptions(), $plain),
            'jwks' => fn () => new JwksFetcher($plain, $this->clock()),
            'oidc' => fn () => new OidcClient($this->oidcOptions(), $plain),
        ];

        foreach ($factories as $name => $factory) {
            try {
                $factory();
                self::fail('Expected unsafe client rejection for ' . $name);
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString('non-redirecting', $exception->getMessage());
            }
        }

        $document = json_encode($this->providerMetadata()->toArray(), JSON_THROW_ON_ERROR);
        $unsafeStatic = new class ($document) implements ClientInterface {
            public function __construct(private readonly string $body)
            {
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                return new Response(200, ['Content-Type' => 'application/json'], $this->body);
            }
        };
        $discovery = new DiscoveryClient(
            $unsafeStatic,
            null,
            $this->clock(),
            allowUnsafeRedirectingClient: true,
        );
        self::assertSame('https://op.example.com', $discovery->discover('https://op.example.com')->issuer);

        $marker = new class () implements ClientInterface, NonRedirectingHttpClientInterface {
            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                return new Response(200, ['Content-Type' => 'application/json'], '{}');
            }
        };

        try {
            OidcHttpTransport::wrap($marker, false);
            self::fail('Expected marker-only client rejection');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('address-filtering', $exception->getMessage());
            self::assertStringContainsString(AddressFilteringHttpClientInterface::class, $exception->getMessage());
        }

        self::assertSame($marker, OidcHttpTransport::wrap($marker, false, true));

        $holder = new \stdClass();
        $holder->filter = null;
        $filtering = new class ($holder) implements ClientInterface, NonRedirectingHttpClientInterface, AddressFilteringHttpClientInterface {
            public function __construct(private readonly \stdClass $holder)
            {
            }

            public function withAddressFilter(\Closure $addressFilter): ClientInterface
            {
                $this->holder->filter = $addressFilter;

                return $this;
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                return new Response(200, ['Content-Type' => 'application/json'], '{}');
            }
        };

        $wrapped = OidcHttpTransport::wrap($filtering, false);
        self::assertInstanceOf(OidcHttpTransport::class, $wrapped);
        self::assertSame($filtering, $wrapped->getEffectiveClient());
        self::assertInstanceOf(\Closure::class, $holder->filter);
        $filter = $holder->filter;
        self::assertTrue($filter('93.184.216.34'));
        self::assertFalse($filter('127.0.0.1'));
        self::assertFalse($filter('10.0.0.1'));
        self::assertFalse($filter('::ffff:0:127.0.0.1'));
        self::assertFalse($filter('2002:7f00:1::'));

        $devWrapped = OidcHttpTransport::wrap($filtering, true);
        self::assertInstanceOf(OidcHttpTransport::class, $devWrapped);
        $devFilter = $holder->filter;
        self::assertInstanceOf(\Closure::class, $devFilter);
        self::assertTrue($devFilter('127.0.0.1'));
        self::assertFalse($devFilter('10.0.0.1'));

        $returnsRedirecting = new class () implements ClientInterface, NonRedirectingHttpClientInterface, AddressFilteringHttpClientInterface {
            public function withAddressFilter(\Closure $addressFilter): ClientInterface
            {
                return new class () implements ClientInterface {
                    public function sendRequest(RequestInterface $request): ResponseInterface
                    {
                        return new Response(200, [], '');
                    }
                };
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                return new Response(200, [], '');
            }
        };

        try {
            OidcHttpTransport::wrap($returnsRedirecting, false);
            self::fail('Expected redirecting filtered client rejection');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('withAddressFilter', $exception->getMessage());
        }
    }

    #[Test]
    public function httpClientIsWrappedWithRedirectsDisabledAndAddressFilter(): void
    {
        $base = new HttpClient(new HttpClientOptions(followRedirects: true, maxRedirects: 10));
        $transport = OidcHttpTransport::wrap($base, false);
        self::assertInstanceOf(OidcHttpTransport::class, $transport);
        $effective = $transport->getEffectiveClient();
        self::assertInstanceOf(HttpClient::class, $effective);
        $options = $effective->getOptions();

        self::assertFalse($options->followRedirects);
        self::assertSame(0, $options->maxRedirects);
        self::assertNotNull($options->addressFilter);
        $filter = $options->addressFilter;

        foreach ([
            '93.184.216.34',
            '8.8.8.8',
            '2606:4700::',
            '2001:4860::',
            '2a00:1450:4001:828::200e',
        ] as $public) {
            self::assertTrue($filter($public), 'Expected public address allowed: ' . $public);
        }

        foreach ([
            '127.0.0.1',
            '10.0.0.1',
            '169.254.169.254',
            '192.168.1.1',
            '100.64.0.1',
            '::1',
            '::ffff:127.0.0.1',
            '::ffff:0:127.0.0.1',
            '64:ff9b::7f00:1',
            '64:ff9b:1::a9fe:a9fe',
            '2002:7f00:1::',
            'fec0::1',
            'fc00::1',
            'fe80::1',
            'ff02::1',
        ] as $blocked) {
            self::assertFalse($filter($blocked), 'Expected address blocked: ' . $blocked);
        }

        $loopbackDev = OidcHttpTransport::wrap(new HttpClient(new HttpClientOptions()), true);
        self::assertInstanceOf(OidcHttpTransport::class, $loopbackDev);
        $devClient = $loopbackDev->getEffectiveClient();
        self::assertInstanceOf(HttpClient::class, $devClient);
        $devFilter = $devClient->getOptions()->addressFilter;
        self::assertNotNull($devFilter);
        self::assertTrue($devFilter('127.0.0.1'));
        self::assertTrue($devFilter('::1'));
        self::assertFalse($devFilter('10.0.0.1'));
        self::assertFalse($devFilter('::ffff:0:127.0.0.1'));
        self::assertFalse($devFilter('fec0::1'));
        self::assertTrue($devFilter('2606:4700::'));

        $customFilter = static fn (string $ip): bool => $ip !== '203.0.113.7';
        $withCustom = OidcHttpTransport::wrap(
            new HttpClient(new HttpClientOptions(addressFilter: $customFilter)),
            false,
        );
        self::assertInstanceOf(OidcHttpTransport::class, $withCustom);
        $combined = $withCustom->getEffectiveClient();
        self::assertInstanceOf(HttpClient::class, $combined);
        $combinedFilter = $combined->getOptions()->addressFilter;
        self::assertNotNull($combinedFilter);
        self::assertFalse($combinedFilter('203.0.113.7'));
        self::assertFalse($combinedFilter('127.0.0.1'));
        self::assertTrue($combinedFilter('93.184.216.34'));
    }

    #[Test]
    public function rewrappingTransportNeverWidensAddressPolicy(): void
    {
        $strict = OidcHttpTransport::wrap(new HttpClient(new HttpClientOptions()), false);
        self::assertInstanceOf(OidcHttpTransport::class, $strict);
        self::assertSame($strict, OidcHttpTransport::wrap($strict, true));
        $strictEffective = $strict->getEffectiveClient();
        self::assertInstanceOf(HttpClient::class, $strictEffective);
        $strictFilter = $strictEffective->getOptions()->addressFilter;
        self::assertNotNull($strictFilter);
        self::assertFalse($strictFilter('127.0.0.1'));
        self::assertFalse($strictFilter('::1'));
        self::assertTrue($strictFilter('93.184.216.34'));

        $dev = OidcHttpTransport::wrap(new HttpClient(new HttpClientOptions()), true);
        self::assertInstanceOf(OidcHttpTransport::class, $dev);
        $devEffective = $dev->getEffectiveClient();
        self::assertInstanceOf(HttpClient::class, $devEffective);
        $devFilter = $devEffective->getOptions()->addressFilter;
        self::assertNotNull($devFilter);
        self::assertTrue($devFilter('127.0.0.1'));

        $strictened = OidcHttpTransport::wrap($dev, false);
        self::assertInstanceOf(OidcHttpTransport::class, $strictened);
        self::assertNotSame($dev, $strictened);
        $effective = $strictened->getEffectiveClient();
        self::assertInstanceOf(HttpClient::class, $effective);
        $options = $effective->getOptions();
        self::assertFalse($options->followRedirects);
        self::assertSame(0, $options->maxRedirects);
        $filter = $options->addressFilter;
        self::assertNotNull($filter);
        self::assertFalse($filter('127.0.0.1'));
        self::assertFalse($filter('::1'));
        self::assertFalse($filter('10.0.0.1'));
        self::assertFalse($filter('::ffff:0:127.0.0.1'));
        self::assertTrue($filter('93.184.216.34'));
        self::assertTrue($filter('2606:4700::'));

        $makeFiltering = static function (\stdClass $holder): ClientInterface {
            return new class ($holder) implements ClientInterface, NonRedirectingHttpClientInterface, AddressFilteringHttpClientInterface {
                public function __construct(private readonly \stdClass $holder)
                {
                }

                public function withAddressFilter(\Closure $addressFilter): ClientInterface
                {
                    $this->holder->filter = $addressFilter;

                    return $this;
                }

                public function sendRequest(RequestInterface $request): ResponseInterface
                {
                    return new Response(200, ['Content-Type' => 'application/json'], '{}');
                }
            };
        };

        $strictHolder = new \stdClass();
        $strictHolder->filter = null;
        $strictCustom = OidcHttpTransport::wrap($makeFiltering($strictHolder), false);
        self::assertInstanceOf(OidcHttpTransport::class, $strictCustom);
        self::assertSame($strictCustom, OidcHttpTransport::wrap($strictCustom, true));
        $strictCustomFilter = $strictHolder->filter;
        self::assertInstanceOf(\Closure::class, $strictCustomFilter);
        self::assertFalse($strictCustomFilter('127.0.0.1'));
        self::assertTrue($strictCustomFilter('93.184.216.34'));

        $devHolder = new \stdClass();
        $devHolder->filter = null;
        $devCustom = OidcHttpTransport::wrap($makeFiltering($devHolder), true);
        self::assertInstanceOf(OidcHttpTransport::class, $devCustom);
        $devCustomFilter = $devHolder->filter;
        self::assertInstanceOf(\Closure::class, $devCustomFilter);
        self::assertTrue($devCustomFilter('127.0.0.1'));
        self::assertTrue($devCustomFilter('::1'));

        $strictenedCustom = OidcHttpTransport::wrap($devCustom, false);
        self::assertInstanceOf(OidcHttpTransport::class, $strictenedCustom);
        self::assertNotSame($devCustom, $strictenedCustom);
        $strictenedFilter = $devHolder->filter;
        self::assertInstanceOf(\Closure::class, $strictenedFilter);
        self::assertFalse($strictenedFilter('127.0.0.1'));
        self::assertFalse($strictenedFilter('::1'));
        self::assertFalse($strictenedFilter('10.0.0.1'));
        self::assertTrue($strictenedFilter('93.184.216.34'));
    }

    #[Test]
    public function redirectResponsesAreRejectedWithoutFollowingLocation(): void
    {
        $options = $this->oidcOptions();
        $redirect = new Response(307, ['Location' => 'https://evil.example/steal'], '');

        $tokenHttp = new FakeHttpClient();
        $tokenHttp->enqueue($redirect);
        $tokenClient = new TokenClient($options, $tokenHttp);

        try {
            $tokenClient->request('https://op.example.com/token', [
                'grant_type' => 'authorization_code',
                'code' => 'secret-code',
            ]);
            self::fail('Expected token redirect rejection');
        } catch (OidcProviderException $exception) {
            self::assertStringContainsString('redirect', $exception->getMessage());
            self::assertSame(307, $exception->getHttpStatus());
        }

        self::assertSame(1, $tokenHttp->requestCount());
        self::assertSame('https://op.example.com/token', (string) $tokenHttp->lastRequest()->getUri());
        self::assertNotSame('https://evil.example/steal', (string) $tokenHttp->lastRequest()->getUri());

        $discoveryHttp = new FakeHttpClient();
        $discoveryHttp->enqueue($redirect);
        $discovery = new DiscoveryClient($discoveryHttp, null, $this->clock());

        try {
            $discovery->discover('https://op.example.com');
            self::fail('Expected discovery redirect rejection');
        } catch (DiscoveryException $exception) {
            self::assertStringContainsString('redirect', $exception->getMessage());
        }

        self::assertSame(1, $discoveryHttp->requestCount());
        self::assertSame(
            'https://op.example.com/.well-known/openid-configuration',
            (string) $discoveryHttp->lastRequest()->getUri(),
        );

        $jwksHttp = new FakeHttpClient();
        $jwksHttp->enqueue($redirect);
        $jwks = new JwksFetcher($jwksHttp, $this->clock());

        try {
            $jwks->getKeys('https://op.example.com/jwks');
            self::fail('Expected JWKS redirect rejection');
        } catch (JwksException $exception) {
            self::assertStringContainsString('redirect', $exception->getMessage());
        }

        self::assertSame(1, $jwksHttp->requestCount());
        self::assertSame('https://op.example.com/jwks', (string) $jwksHttp->lastRequest()->getUri());

        $userInfoHttp = new FakeHttpClient();
        $userInfoHttp->enqueue($redirect);
        $client = new OidcClient(
            $options,
            $userInfoHttp,
            null,
            new DiscoveryClient($userInfoHttp, null, $this->clock(), $this->providerMetadata()),
        );

        try {
            $client->fetchUserInfo('access-token');
            self::fail('Expected UserInfo redirect rejection');
        } catch (UserInfoException $exception) {
            self::assertStringContainsString('redirect', $exception->getMessage());
            self::assertSame(307, $exception->getHttpStatus());
        }

        self::assertSame(1, $userInfoHttp->requestCount());
        self::assertSame('https://op.example.com/userinfo', (string) $userInfoHttp->lastRequest()->getUri());
    }

    #[Test]
    public function privateLiteralEndpointsAreRejectedByUrlPolicy(): void
    {
        foreach ([
            'https://127.0.0.1',
            'https://10.0.0.1',
            'https://169.254.169.254',
            'https://[::1]',
            'https://[::ffff:127.0.0.1]',
            'https://[::ffff:0:127.0.0.1]',
            'https://[64:ff9b:1::a9fe:a9fe]',
            'https://[2002:7f00:1::]',
            'https://[fec0::1]',
            'https://[fc00::1]',
            'https://[fe80::1]',
            'https://[ff02::1]',
            'https://2130706433',
            'https://0x7f000001',
        ] as $issuer) {
            try {
                $this->oidcOptions(['issuer' => $issuer]);
                self::fail('Expected issuer rejection: ' . $issuer);
            } catch (InvalidConfigurationException) {
                self::addToAssertionCount(1);
            }
        }

        $metadata = $this->providerMetadata()->toArray();

        foreach ([
            'https://127.0.0.1/token',
            'https://[::1]/token',
            'https://[::ffff:0:127.0.0.1]/token',
            'https://[64:ff9b:1::a9fe:a9fe]/token',
            'https://[2002:7f00:1::]/token',
            'https://[fec0::1]/token',
        ] as $endpoint) {
            try {
                ProviderMetadata::fromArray(
                    ['token_endpoint' => $endpoint] + $metadata,
                    'https://op.example.com',
                    ['127.0.0.1', '::1', '::ffff:0:127.0.0.1', '64:ff9b:1::a9fe:a9fe', '2002:7f00:1::', 'fec0::1'],
                );
                self::fail('Expected endpoint rejection: ' . $endpoint);
            } catch (DiscoveryException) {
                self::addToAssertionCount(1);
            }
        }

        $public = new OidcOptions(
            'https://[2606:4700::]',
            'client-1',
            null,
            'https://client.example/callback',
        );
        self::assertSame('https://[2606:4700::]', $public->issuer);

        self::assertTrue(EndpointAddressPolicy::isAllowedHost('2001:4860::', false));
        self::assertFalse(EndpointAddressPolicy::isAllowedHost('fec0::1', false));
        self::assertFalse(EndpointAddressPolicy::isAllowedHost('::ffff:0:127.0.0.1', false));
        self::assertFalse(EndpointAddressPolicy::isAllowedHost('127.0.0.1', false));
        self::assertTrue(EndpointAddressPolicy::isAllowedHost('127.0.0.1', true));
    }
}
