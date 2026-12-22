<?php

declare(strict_types=1);

namespace Renesans\Security\Tests;

use PHPUnit\Framework\TestCase;
use Renesans\Security\InvalidProxyException;
use Renesans\Security\RemoteAddress;
use Renesans\Security\TrustedProxies;
use Renesans\Security\TrustedProxy;

final class TrustedProxyTest extends TestCase
{
    public function testSingleIpv4AndCidrContainment(): void
    {
        $single = TrustedProxy::fromString('192.0.2.5');

        self::assertSame('192.0.2.5', $single->address);
        self::assertSame(32, $single->prefixLength);
        self::assertSame(4, $single->family);
        self::assertFalse($single->isCidr);
        self::assertTrue($single->contains('192.0.2.5'));
        self::assertFalse($single->contains('192.0.2.6'));
        self::assertSame('192.0.2.5/32', (string) $single);

        $cidr = TrustedProxy::fromString('10.0.0.0/8');

        self::assertTrue($cidr->contains('10.0.0.1'));
        self::assertTrue($cidr->contains('10.255.255.255'));
        self::assertFalse($cidr->contains('11.0.0.1'));
        self::assertFalse($cidr->contains('2001:db8::1'));
        self::assertSame('10.0.0.0/8', (string) $cidr);

        $normalized = TrustedProxy::fromString('10.1.2.3/8');
        self::assertSame('10.0.0.0', $normalized->address);
        self::assertSame(8, $normalized->prefixLength);
    }

    public function testIpv4PrefixEdges(): void
    {
        $all = TrustedProxy::fromString('0.0.0.0/0');
        self::assertTrue($all->contains('0.0.0.0'));
        self::assertTrue($all->contains('255.255.255.255'));

        $pair = TrustedProxy::fromString('192.0.2.0/31');
        self::assertTrue($pair->contains('192.0.2.0'));
        self::assertTrue($pair->contains('192.0.2.1'));
        self::assertFalse($pair->contains('192.0.2.2'));

        $odd = TrustedProxy::fromString('192.0.2.1/25');
        self::assertTrue($odd->contains('192.0.2.1'));
        self::assertTrue($odd->contains('192.0.2.127'));
        self::assertFalse($odd->contains('192.0.2.128'));
        self::assertSame('192.0.2.0', $odd->address);
    }

    public function testIpv6AndMappedAddresses(): void
    {
        $ipv6 = TrustedProxy::fromString('::1');
        self::assertSame(6, $ipv6->family);
        self::assertSame(128, $ipv6->prefixLength);
        self::assertTrue($ipv6->contains('::1'));
        self::assertFalse($ipv6->contains('::2'));
        self::assertSame('::1/128', (string) $ipv6);

        $network = TrustedProxy::fromString('2001:0db8:0000:0000::/32');
        self::assertSame('2001:db8::/32', (string) $network);
        self::assertTrue($network->contains('2001:db8:ffff::1'));
        self::assertFalse($network->contains('2001:db9::1'));

        $mappedProxy = TrustedProxy::fromString('192.0.2.0/24');
        self::assertTrue($mappedProxy->contains('::ffff:192.0.2.55'));
        self::assertFalse($mappedProxy->contains('::ffff:192.0.3.55'));

        $mappedCidr = TrustedProxy::fromString('::ffff:192.0.2.0/120');
        self::assertSame(4, $mappedCidr->family);
        self::assertSame('192.0.2.0', $mappedCidr->address);
        self::assertSame(24, $mappedCidr->prefixLength);
        self::assertTrue($mappedCidr->contains('192.0.2.99'));

        $mappedSingle = TrustedProxy::fromString('::ffff:192.0.2.7');
        self::assertSame(4, $mappedSingle->family);
        self::assertSame('192.0.2.7', $mappedSingle->address);
        self::assertTrue($mappedSingle->contains('::ffff:192.0.2.7'));
    }

    public function testRejectsInvalidProxyDefinitions(): void
    {
        $invalid = [
            '',
            'not-an-ip',
            '192.0.2.1/33',
            '::1/129',
            '192.0.2.1/abc',
            '192.0.2.1/1/2',
            '999.1.1.1',
            '192.0.2.1%eth0',
            '192.0.2.1 /8',
            '[::1]',
        ];

        foreach ($invalid as $value) {
            try {
                TrustedProxy::fromString($value);
                self::fail('Expected exception for ' . $value);
            } catch (InvalidProxyException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testTrustedProxiesWithExclusions(): void
    {
        $proxies = new TrustedProxies(['10.0.1.0/24', '192.0.51.7'], ['10.0.1.9']);
        self::assertFalse($proxies->isEmpty());
        self::assertTrue($proxies->isTrusted('10.0.1.1'));
        self::assertFalse($proxies->isTrusted('10.0.1.9'));
        self::assertTrue($proxies->isTrusted('192.0.51.7'));
        self::assertFalse($proxies->isTrusted('192.0.51.8'));
        self::assertFalse($proxies->isTrusted('invalid'));
        self::assertFalse($proxies->isTrusted(''));
        self::assertCount(2, $proxies->all());
        self::assertCount(1, $proxies->excluded());
        self::assertTrue((new TrustedProxies())->isEmpty());

        $mixed = new TrustedProxies([TrustedProxy::fromString('::1'), '127.0.0.1']);
        self::assertTrue($mixed->isTrusted('::1'));
        self::assertTrue($mixed->isTrusted('127.0.0.1'));
    }

    public function testTrustedProxiesRejectsInvalidEntries(): void
    {
        foreach ([[123], [''], ['bad']] as $entries) {
            try {
                new TrustedProxies($entries);
                self::fail('Expected exception for invalid entry');
            } catch (InvalidProxyException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testRemoteAddressNormalization(): void
    {
        $mapped = RemoteAddress::fromServerParams(['REMOTE_ADDR' => '::ffff:203.0.113.9']);
        self::assertTrue($mapped->isValid());
        self::assertSame('203.0.113.9', $mapped->ip);
        self::assertSame('203.0.113.9', $mapped->value());
        self::assertSame('203.0.113.9', (string) $mapped);

        $missing = RemoteAddress::fromServerParams([]);
        self::assertFalse($missing->isValid());
        self::assertNull($missing->ip);
        self::assertSame('unknown', $missing->value());
        self::assertSame('unknown', (string) $missing);

        $invalid = RemoteAddress::fromString('not-an-ip');
        self::assertFalse($invalid->isValid());
        self::assertNull($invalid->ip);

        $nonString = RemoteAddress::fromServerParams(['REMOTE_ADDR' => 12345]);
        self::assertFalse($nonString->isValid());

        $ipv6 = RemoteAddress::fromString('2001:0db8::0001');
        self::assertSame('2001:db8::1', $ipv6->ip);
    }
}
