<?php

declare(strict_types=1);

namespace Renesans\NetworkPolicy\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\NetworkPolicy\IpAddressPolicy;

final class IpAddressPolicyTest extends TestCase
{
    /**
     * @return list<array{0: string, 1: string}>
     */
    public static function blockedIpProvider(): array
    {
        return [
            ['::', 'unspecified'],
            ['::1', 'loopback'],
            ['::ffff:127.0.0.1', 'IPv4-mapped loopback'],
            ['::ffff:169.254.169.254', 'IPv4-mapped metadata'],
            ['::ffff:8.8.8.8', 'IPv4-mapped public is still special-purpose'],
            ['::ffff:0:127.0.0.1', 'IPv4-translated loopback'],
            ['::ffff:0:169.254.169.254', 'IPv4-translated metadata'],
            ['64:ff9b::127.0.0.1', 'well-known NAT64'],
            ['64:ff9b:1::a9fe:a9fe', 'local-use NAT64'],
            ['100::1', 'discard-only'],
            ['2001::1', 'Teredo'],
            ['2001:2::1', 'benchmarking'],
            ['2001:10::1', 'ORCHID'],
            ['2001:20::1', 'ORCHIDv2'],
            ['2001:db8::1', 'documentation'],
            ['2002:7f00:1::', '6to4 loopback'],
            ['2620:4f:8000::1', 'AS112'],
            ['3fff::1', 'documentation (RFC 9637)'],
            ['5f00::1', 'SRv6 SIDs'],
            ['fc00::1', 'unique local'],
            ['fd00:ec2::254', 'cloud metadata ULA'],
            ['fe80::1', 'link-local'],
            ['fec0::1', 'site-local'],
            ['ff02::1', 'multicast'],
            ['127.0.0.1', 'IPv4 loopback'],
            ['10.0.0.1', 'IPv4 private'],
            ['172.16.0.1', 'IPv4 private'],
            ['192.168.1.1', 'IPv4 private'],
            ['169.254.169.254', 'IPv4 metadata'],
            ['100.64.0.1', 'IPv4 CGNAT'],
            ['192.0.0.1', 'IPv4 IETF protocol assignments'],
            ['192.0.2.1', 'IPv4 documentation'],
            ['192.31.196.1', 'IPv4 AS112'],
            ['192.88.99.1', 'IPv4 6to4 relay anycast'],
            ['192.175.48.1', 'IPv4 direct delegation AS112'],
            ['198.18.0.1', 'IPv4 benchmarking'],
            ['198.51.100.1', 'IPv4 documentation'],
            ['203.0.113.1', 'IPv4 documentation'],
            ['224.0.0.1', 'IPv4 multicast'],
            ['240.0.0.1', 'IPv4 reserved'],
            ['255.255.255.255', 'IPv4 broadcast'],
            ['not-an-ip', 'malformed'],
            ['', 'empty'],
        ];
    }

    /**
     * @return list<string>
     */
    public static function publicIpProvider(): array
    {
        return [
            '93.184.216.34',
            '8.8.8.8',
            '1.1.1.1',
            '2606:4700::',
            '2606:4700:4700::1111',
            '2001:4860::',
            '2001:4860:4860::8888',
            '2a00:1450:4001:828::200e',
            '2606:2800:220:1:248:1893:25c8:1946',
        ];
    }

    #[Test]
    public function blocksSpecialPurposeIpv4AndIpv6Ranges(): void
    {
        foreach (self::blockedIpProvider() as [$ip, $reason]) {
            self::assertTrue(IpAddressPolicy::isBlocked($ip), sprintf('Expected %s (%s) to be blocked', $ip, $reason));
            self::assertFalse(IpAddressPolicy::isPublicUnicast($ip), sprintf('Expected %s (%s) not to be public', $ip, $reason));
            self::assertNotNull(IpAddressPolicy::blockedRange($ip), sprintf('Expected %s (%s) to report a blocked range', $ip, $reason));
        }
    }

    #[Test]
    public function allowsPublicUnicastIpv4AndIpv6Literals(): void
    {
        foreach (self::publicIpProvider() as $ip) {
            self::assertFalse(IpAddressPolicy::isBlocked($ip), sprintf('Expected %s to be allowed', $ip));
            self::assertTrue(IpAddressPolicy::isPublicUnicast($ip), sprintf('Expected %s to be public', $ip));
            self::assertNull(IpAddressPolicy::blockedRange($ip), sprintf('Expected %s to have no blocked range', $ip));
        }
    }

    #[Test]
    public function identifiesOnlyLoopbackAddressesAsLoopback(): void
    {
        self::assertTrue(IpAddressPolicy::isLoopback('127.0.0.1'));
        self::assertTrue(IpAddressPolicy::isLoopback('127.255.255.254'));
        self::assertTrue(IpAddressPolicy::isLoopback('::1'));
        self::assertFalse(IpAddressPolicy::isLoopback('10.0.0.1'));
        self::assertFalse(IpAddressPolicy::isLoopback('::ffff:127.0.0.1'));
        self::assertFalse(IpAddressPolicy::isLoopback('not-an-ip'));
    }
}
