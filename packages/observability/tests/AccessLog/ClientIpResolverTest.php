<?php

declare(strict_types=1);

namespace Renesans\Observability\Tests\AccessLog;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Http\Message\ServerRequest;
use Renesans\Observability\AccessLog\ClientIpResolver;

final class ClientIpResolverTest extends TestCase
{
    /**
     * @param array<string, mixed> $serverParams
     * @param array<string, mixed> $headers
     */
    private function request(array $serverParams, array $headers = []): ServerRequest
    {
        return new ServerRequest('GET', '/', $headers, null, '1.1', $serverParams);
    }

    #[Test]
    public function returnsRemoteAddressForUntrustedPeer(): void
    {
        $resolver = new ClientIpResolver(['10.1.0.0/16', '10.0.0.0/8']);

        self::assertSame('203.0.113.5', $resolver->resolve($this->request(
            ['REMOTE_ADDR' => '203.0.113.5'],
            ['X-Forwarded-For' => '198.51.100.1'],
        )));
    }

    #[Test]
    public function matchesExactIpv4AndCidrRanges(): void
    {
        $resolver = new ClientIpResolver(['192.0.2.10', '10.0.0.0/8']);

        self::assertSame('198.51.100.8', $resolver->resolve($this->request(
            ['REMOTE_ADDR' => '192.0.2.10'],
            ['X-Forwarded-For' => '198.51.100.8'],
        )));

        self::assertSame('198.51.100.9', $resolver->resolve($this->request(
            ['REMOTE_ADDR' => '10.255.255.254'],
            ['X-Forwarded-For' => '198.51.100.9'],
        )));

        self::assertSame('11.0.0.1', $resolver->resolve($this->request(
            ['REMOTE_ADDR' => '11.0.0.1'],
            ['X-Forwarded-For' => '198.51.100.9'],
        )));
    }

    #[Test]
    public function matchesIpv6CidrAndExactAddress(): void
    {
        $resolver = new ClientIpResolver(['2001:db8::/32', '::1']);

        self::assertSame('198.51.100.9', $resolver->resolve($this->request(
            ['REMOTE_ADDR' => '2001:db8:abcd::1'],
            ['X-Forwarded-For' => '198.51.100.9'],
        )));

        self::assertSame('198.51.100.10', $resolver->resolve($this->request(
            ['REMOTE_ADDR' => '::1'],
            ['X-Forwarded-For' => '198.51.100.10'],
        )));
    }

    #[Test]
    public function walksForwardedChainRightToLeftSkippingTrustedProxies(): void
    {
        $resolver = new ClientIpResolver(['10.0.0.0/8']);
        $request = $this->request(
            ['REMOTE_ADDR' => '10.0.0.1'],
            ['X-Forwarded-For' => '198.51.100.7, 10.1.1.1, 10.2.2.2'],
        );

        self::assertSame('198.51.100.7', $resolver->resolve($request));
    }

    #[Test]
    public function ignoresInvalidForwardedEntriesAndFallsBackWhenAllTrusted(): void
    {
        $resolver = new ClientIpResolver(['10.0.0.0/8']);

        self::assertSame('198.51.100.11', $resolver->resolve($this->request(
            ['REMOTE_ADDR' => '10.0.0.1'],
            ['X-Forwarded-For' => 'garbage, 198.51.100.11'],
        )));

        self::assertSame('10.0.0.2', $resolver->resolve($this->request(
            ['REMOTE_ADDR' => '10.0.0.1'],
            ['X-Forwarded-For' => '10.0.0.2, 10.0.0.3'],
        )));

        self::assertSame('10.0.0.1', $resolver->resolve($this->request(
            ['REMOTE_ADDR' => '10.0.0.1'],
            ['X-Forwarded-For' => 'garbage'],
        )));

        self::assertSame('10.0.0.1', $resolver->resolve($this->request(['REMOTE_ADDR' => '10.0.0.1'])));
    }

    #[Test]
    public function zeroPrefixTrustsAllAddresses(): void
    {
        $resolver = new ClientIpResolver(['0.0.0.0/0']);

        self::assertSame('198.51.100.1', $resolver->resolve($this->request(
            ['REMOTE_ADDR' => '203.0.113.5'],
            ['X-Forwarded-For' => '198.51.100.1'],
        )));
    }

    #[Test]
    public function handlesMissingAndInvalidRemoteAddress(): void
    {
        $resolver = new ClientIpResolver();

        self::assertSame('', $resolver->resolve($this->request([])));
        self::assertSame('not-an-ip', $resolver->resolve($this->request(['REMOTE_ADDR' => 'not-an-ip'])));
    }

    #[Test]
    public function rejectsInvalidTrustedProxyDefinitions(): void
    {
        foreach (['not-an-ip', '10.0.0.0/33', '10.0.0.0/abc', '10.0.0.0/8/9', '2001:db8::/129', ''] as $proxy) {
            try {
                new ClientIpResolver([$proxy]);
                self::fail("Proxy '$proxy' must be rejected");
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
