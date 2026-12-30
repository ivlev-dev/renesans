<?php

declare(strict_types=1);

namespace Renesans\Security\Tests;

use PHPUnit\Framework\TestCase;
use Renesans\Http\Message\ServerRequest;
use Renesans\RateLimit\CallableKeyResolver;
use Renesans\RateLimit\ClientIpKeyResolver;
use Renesans\RateLimit\RateLimitKeyResolverInterface;
use Renesans\RateLimit\UserOrIpKeyResolver;
use Renesans\RateLimit\ClientIpRateLimitKeyResolver;
use Renesans\Security\ClientIpResolver;
use Renesans\Security\TrustedProxies;

final class ClientIpResolverTest extends TestCase
{
    /**
     * @param array<string, mixed> $headers
     * @param array<string, mixed> $serverParams
     */
    private function request(
        ?string $remote = '203.0.113.5',
        array $headers = [],
        string $uri = '/dashboard',
        array $serverParams = [],
    ): ServerRequest {
        if ($remote !== null) {
            $serverParams['REMOTE_ADDR'] = $remote;
        }

        return new ServerRequest('GET', $uri, $headers, null, '1.1', $serverParams);
    }

    public function testUntrustedRemoteIgnoresAllForwardedHeaders(): void
    {
        $resolver = new ClientIpResolver(new TrustedProxies(['10.0.0.0/8']));
        $request = $this->request('203.0.113.5', [
            'Forwarded' => 'for=198.51.100.1;proto=https;host=evil.example:8443',
            'X-Forwarded-For' => '198.51.100.2',
            'X-Real-IP' => '198.51.100.3',
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-Host' => 'evil.example',
            'X-Forwarded-Port' => '8443',
            'Host' => 'example.com',
        ]);

        self::assertSame('203.0.113.5', $resolver->clientIp($request));
        self::assertSame('http', $resolver->scheme($request));
        self::assertFalse($resolver->isSecure($request));
        self::assertSame('example.com', $resolver->host($request));
        self::assertSame(80, $resolver->port($request));
    }

    public function testEmptyTrustedProxiesNeverTrustsHeaders(): void
    {
        $resolver = new ClientIpResolver();
        $request = $this->request('203.0.113.5', [
            'Forwarded' => 'for=198.51.100.1;proto=https',
            'X-Forwarded-For' => '198.51.100.2',
        ]);

        self::assertSame('203.0.113.5', $resolver->clientIp($request));
        self::assertSame('http', $resolver->scheme($request));
    }

    public function testMissingOrInvalidRemoteAddressReturnsUnknownAndIgnoresHeaders(): void
    {
        $resolver = new ClientIpResolver(new TrustedProxies(['0.0.0.0/0', '::/0']));

        self::assertSame('unknown', $resolver->clientIp($this->request(null, ['X-Forwarded-For' => '198.51.100.1'])));
        self::assertSame('unknown', $resolver->clientIp($this->request('not-an-ip', ['X-Forwarded-For' => '198.51.100.1'])));
        self::assertSame('unknown', $resolver->clientIp($this->request('', ['Forwarded' => 'for=198.51.100.1'])));
    }

    public function testXForwardedForWalkFromRightToLeftStopsAtFirstUntrustedHop(): void
    {
        $resolver = new ClientIpResolver(new TrustedProxies(['10.0.0.0/8']));
        $request = $this->request('10.0.0.2', [
            'X-Forwarded-For' => '198.51.100.7, 10.0.0.5, 203.0.113.9',
        ]);

        self::assertSame('203.0.113.9', $resolver->clientIp($request));

        $spoofed = $this->request('10.0.0.2', [
            'X-Forwarded-For' => '1.1.1.1, 203.0.113.9, 10.0.0.5',
        ]);
        self::assertSame('203.0.113.9', $resolver->clientIp($spoofed));

        $allTrusted = $this->request('10.0.0.2', [
            'X-Forwarded-For' => '10.0.0.4, 10.0.0.5',
        ]);
        self::assertSame('10.0.0.4', $resolver->clientIp($allTrusted));
    }

    public function testMultipleXForwardedForHeadersAndPorts(): void
    {
        $resolver = new ClientIpResolver(new TrustedProxies(['10.0.0.0/8']));
        $request = $this->request('10.0.0.2', [
            'X-Forwarded-For' => ['198.51.100.1, 10.0.0.5', '203.0.113.8:12345'],
        ]);

        self::assertSame('203.0.113.8', $resolver->clientIp($request));

        $ipv6 = $this->request('10.0.0.2', [
            'X-Forwarded-For' => '[2001:db8::3]:443, 10.0.0.5',
        ]);
        self::assertSame('2001:db8::3', $resolver->clientIp($ipv6));
    }

    public function testConflictingForwardedHeaderFamiliesAreRejectedUnlessConfigured(): void
    {
        $strict = new ClientIpResolver(new TrustedProxies(['10.0.0.0/8']));
        $request = $this->request('10.0.0.2', [
            'Forwarded' => 'for=203.0.113.20;proto=https;host="example.org:8443"',
            'X-Forwarded-For' => '198.51.100.1',
            'X-Forwarded-Proto' => 'http',
            'X-Forwarded-Host' => 'other.example',
            'X-Forwarded-Port' => '8080',
            'Host' => 'example.com',
        ]);

        self::assertSame('10.0.0.2', $strict->clientIp($request));
        self::assertSame('http', $strict->scheme($request));
        self::assertFalse($strict->isSecure($request));
        self::assertSame('example.com', $strict->host($request));
        self::assertSame(80, $strict->port($request));

        $configured = new ClientIpResolver(
            new TrustedProxies(['10.0.0.0/8']),
            ClientIpResolver::HEADER_FORWARDED,
        );

        self::assertSame('203.0.113.20', $configured->clientIp($request));
        self::assertSame('https', $configured->scheme($request));
        self::assertTrue($configured->isSecure($request));
        self::assertSame('example.org', $configured->host($request));
        self::assertSame(8443, $configured->port($request));
    }

    public function testForwardedIpv6PortsAndUnknownEntries(): void
    {
        $resolver = new ClientIpResolver(new TrustedProxies(['10.0.0.0/8']));
        $request = $this->request('10.0.0.2', [
            'Forwarded' => 'for=unknown, for="[2001:db8::1]:4711", for=10.0.0.5',
        ]);

        self::assertSame('2001:db8::1', $resolver->clientIp($request));
    }

    public function testMalformedHeadersAreIgnoredSafelyWithoutFallbacks(): void
    {
        $resolver = new ClientIpResolver(new TrustedProxies(['10.0.0.0/8']));

        $badXff = $this->request('10.0.0.2', ['X-Forwarded-For' => 'not-an-ip, 198.51.100.1']);
        self::assertSame('10.0.0.2', $resolver->clientIp($badXff));

        $badForwarded = $this->request('10.0.0.2', ['Forwarded' => 'for=not-an-ip']);
        self::assertSame('10.0.0.2', $resolver->clientIp($badForwarded));

        $badForwardedWithXff = $this->request('10.0.0.2', [
            'Forwarded' => 'for=not-an-ip',
            'X-Forwarded-For' => '203.0.113.7',
        ]);
        self::assertSame('10.0.0.2', $resolver->clientIp($badForwardedWithXff));

        $emptyXff = $this->request('10.0.0.2', ['X-Forwarded-For' => '']);
        self::assertSame('10.0.0.2', $resolver->clientIp($emptyXff));

        $emptyXffWithRealIp = $this->request('10.0.0.2', [
            'X-Forwarded-For' => '   ',
            'X-Real-IP' => '203.0.113.6',
        ]);
        self::assertSame('10.0.0.2', $resolver->clientIp($emptyXffWithRealIp));

        $malformedXffWithRealIp = $this->request('10.0.0.2', [
            'X-Forwarded-For' => 'not-an-ip',
            'X-Real-IP' => '203.0.113.6',
        ]);
        self::assertSame('10.0.0.2', $resolver->clientIp($malformedXffWithRealIp));

        $xRealIpOnly = new ClientIpResolver(new TrustedProxies(['10.0.0.0/8']), ClientIpResolver::HEADER_X_REAL_IP);
        self::assertSame('203.0.113.6', $xRealIpOnly->clientIp($emptyXffWithRealIp));
    }

    public function testForwardedHostAndProtoUseOnlyTrustedHopElement(): void
    {
        $resolver = new ClientIpResolver(
            new TrustedProxies(['10.0.0.0/8']),
            ClientIpResolver::HEADER_FORWARDED,
        );
        $request = $this->request('10.0.0.2', [
            'Host' => 'example.com',
            'Forwarded' => 'host=evil.example;proto=https, for=10.0.0.5',
        ]);

        self::assertSame('example.com', $resolver->host($request));
        self::assertSame('http', $resolver->scheme($request));
        self::assertFalse($resolver->isSecure($request));
        self::assertSame(80, $resolver->port($request));

        $withHost = $this->request('10.0.0.2', [
            'Forwarded' => 'for=203.0.113.1;proto=http, for=203.0.113.2;proto=https;host=public.example:8443',
        ]);
        self::assertSame('https', $resolver->scheme($withHost));
        self::assertSame('public.example', $resolver->host($withHost));
        self::assertSame(8443, $resolver->port($withHost));
    }

    public function testIpv4MappedRemoteIsNormalizedAndMatchesTrustedProxy(): void
    {
        $resolver = new ClientIpResolver(new TrustedProxies(['10.0.0.0/8']));
        $request = $this->request('::ffff:10.0.0.5', ['X-Forwarded-For' => '203.0.113.30']);

        self::assertSame('203.0.113.30', $resolver->clientIp($request));
    }

    public function testSchemeFromUriAndServerParams(): void
    {
        $resolver = new ClientIpResolver();

        self::assertSame('https', $resolver->scheme($this->request('203.0.113.5', [], 'https://example.com/')));
        self::assertSame('http', $resolver->scheme($this->request('203.0.113.5', [], 'http://example.com/')));
        self::assertSame('https', $resolver->scheme($this->request('203.0.113.5', [], '/', ['HTTPS' => 'on'])));
        self::assertSame('https', $resolver->scheme($this->request('203.0.113.5', [], '/', ['HTTPS' => '1'])));
        self::assertSame('https', $resolver->scheme($this->request('203.0.113.5', [], '/', ['REQUEST_SCHEME' => 'https'])));
        self::assertSame('http', $resolver->scheme($this->request('203.0.113.5', [], '/', ['HTTPS' => 'off'])));
    }

    public function testHttpsServerParamsTakePrecedenceOverUriScheme(): void
    {
        $resolver = new ClientIpResolver();

        $httpsParamOverHttpUri = $this->request('203.0.113.5', [], 'http://example.com/', ['HTTPS' => 'on']);
        self::assertSame('https', $resolver->scheme($httpsParamOverHttpUri));
        self::assertTrue($resolver->isSecure($httpsParamOverHttpUri));

        $httpParamOverHttpsUri = $this->request('203.0.113.5', [], 'https://example.com/', ['HTTPS' => 'off']);
        self::assertSame('http', $resolver->scheme($httpParamOverHttpsUri));
        self::assertFalse($resolver->isSecure($httpParamOverHttpsUri));

        $requestSchemeOverUri = $this->request('203.0.113.5', [], 'http://example.com/', ['REQUEST_SCHEME' => 'https']);
        self::assertSame('https', $resolver->scheme($requestSchemeOverUri));
        self::assertTrue($resolver->isSecure($requestSchemeOverUri));
    }

    public function testForwardedAndXFPSchemeChainUsesRightmostTrustedValue(): void
    {
        $resolver = new ClientIpResolver(new TrustedProxies(['10.0.0.0/8']));

        $forwarded = $this->request('10.0.0.2', [
            'Forwarded' => 'for=203.0.113.1;proto=http, for=203.0.113.2;proto=https',
        ]);
        self::assertSame('https', $resolver->scheme($forwarded));

        $invalidForwardedProto = $this->request('10.0.0.2', [
            'Forwarded' => 'for=203.0.113.1;proto=ftp',
            'X-Forwarded-Proto' => 'https',
        ]);
        self::assertSame('http', $resolver->scheme($invalidForwardedProto));

        $xfpLast = $this->request('10.0.0.2', ['X-Forwarded-Proto' => 'https, http']);
        self::assertSame('http', $resolver->scheme($xfpLast));

        $xfpSecure = $this->request('10.0.0.2', ['X-Forwarded-Proto' => 'http, https']);
        self::assertSame('https', $resolver->scheme($xfpSecure));
        self::assertTrue($resolver->isSecure($xfpSecure));

        $forwardedWithoutProto = $this->request('10.0.0.2', [
            'Forwarded' => 'for=203.0.113.1',
            'X-Forwarded-Proto' => 'https',
        ]);
        self::assertSame('http', $resolver->scheme($forwardedWithoutProto));

        $invalidXfp = $this->request('10.0.0.2', ['X-Forwarded-Proto' => 'ftp']);
        self::assertSame('http', $resolver->scheme($invalidXfp));
    }

    public function testHostAndPortFromUriHostHeaderAndForwardedHeaders(): void
    {
        $resolver = new ClientIpResolver(new TrustedProxies(['10.0.0.0/8']));

        $uriHttps = $this->request('203.0.113.5', [], 'https://Example.COM/path');
        self::assertSame('example.com', $resolver->host($uriHttps));
        self::assertSame(443, $resolver->port($uriHttps));

        $uriPort = $this->request('203.0.113.5', [], 'http://example.com:8080/');
        self::assertSame('example.com', $resolver->host($uriPort));
        self::assertSame(8080, $resolver->port($uriPort));

        $hostHeader = $this->request('203.0.113.5', ['Host' => 'Example.ORG:8443']);
        self::assertSame('example.org', $resolver->host($hostHeader));
        self::assertSame(8443, $resolver->port($hostHeader));

        $xForwardedHost = $this->request('10.0.0.2', [
            'X-Forwarded-Host' => 'a.example, b.example:9443',
            'X-Forwarded-Port' => '443, 9443',
        ]);
        self::assertSame('b.example', $resolver->host($xForwardedHost));
        self::assertSame(9443, $resolver->port($xForwardedHost));

        $xForwardedPortOnly = $this->request('10.0.0.2', [
            'X-Forwarded-Host' => 'public.example',
            'X-Forwarded-Port' => '8443',
        ]);
        self::assertSame('public.example', $resolver->host($xForwardedPortOnly));
        self::assertSame(8443, $resolver->port($xForwardedPortOnly));
    }

    public function testInvalidForwardedHostAndPortAreIgnored(): void
    {
        $resolver = new ClientIpResolver(new TrustedProxies(['10.0.0.0/8']));
        $request = $this->request('10.0.0.2', [
            'Host' => 'example.com',
            'X-Forwarded-Host' => 'bad host',
            'X-Forwarded-Port' => '99999',
        ]);

        self::assertSame('example.com', $resolver->host($request));
        self::assertSame(80, $resolver->port($request));
    }

    public function testIpsv6HostUriAndTrustedProxyList(): void
    {
        $resolver = new ClientIpResolver(new TrustedProxies(['10.0.0.0/8']));
        $request = $this->request('10.0.0.2', [
            'X-Forwarded-Host' => '[2001:db8::1]:8443',
        ]);

        self::assertSame('[2001:db8::1]', $resolver->host($request));
        self::assertSame(8443, $resolver->port($request));

        $uriIpv6 = $this->request('203.0.113.5', [], 'http://[2001:db8::2]:8080/');
        self::assertSame('[2001:db8::2]', $resolver->host($uriIpv6));
        self::assertSame(8080, $resolver->port($uriIpv6));
    }

    public function testRateLimitIntegrationHelpers(): void
    {
        $resolver = new ClientIpResolver(new TrustedProxies(['10.0.0.0/8']));
        $request = $this->request('10.0.0.2', ['X-Forwarded-For' => '203.0.113.77']);

        $keyResolver = new ClientIpRateLimitKeyResolver($resolver);
        self::assertInstanceOf(RateLimitKeyResolverInterface::class, $keyResolver);
        self::assertSame('203.0.113.77', $keyResolver->resolve($request));

        $callable = new CallableKeyResolver(static fn ($req): string => $resolver->clientIp($req));
        self::assertSame('203.0.113.77', $callable->resolve($request));

        $userOrIp = new UserOrIpKeyResolver(null, $keyResolver);
        self::assertSame('203.0.113.77', $userOrIp->resolve($request));

        $legacy = new ClientIpKeyResolver(['10.0.0.2']);
        self::assertSame('203.0.113.77', $legacy->resolve($request));
    }
}
