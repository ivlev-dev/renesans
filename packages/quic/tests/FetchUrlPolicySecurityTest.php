<?php

declare(strict_types=1);

namespace Renesans\Quic\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Quic\Tls\Internal\FetchUrlPolicy;

final class FetchUrlPolicySecurityTest extends TestCase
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
            ['3fff::1', 'documentation (RFC 9637)'],
            ['5f00::1', 'SRv6 SIDs'],
            ['fc00::1', 'unique local'],
            ['fd00::1', 'unique local'],
            ['fe80::1', 'link-local'],
            ['fec0::1', 'site-local'],
            ['ff02::1', 'multicast'],
            ['127.0.0.1', 'IPv4 loopback'],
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
            ['not-an-ip', 'malformed'],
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
            self::assertTrue(FetchUrlPolicy::isBlockedIp($ip), sprintf('Expected %s (%s) to be blocked', $ip, $reason));
            self::assertNull(
                FetchUrlPolicy::validateNetworkTarget('https://[' . $ip . ']/ca.crl'),
                sprintf('Expected URL with %s (%s) to be rejected', $ip, $reason),
            );
        }

        foreach (['127.0.0.1', '10.0.0.1', '172.16.0.1', '192.168.1.1'] as $ip) {
            self::assertNull(FetchUrlPolicy::validateNetworkTarget('https://' . $ip . '/ca.crl'));
        }
    }

    #[Test]
    public function allowsPublicUnicastIpv4AndIpv6Literals(): void
    {
        foreach (self::publicIpProvider() as $ip) {
            self::assertFalse(FetchUrlPolicy::isBlockedIp($ip), sprintf('Expected %s to be allowed', $ip));

            $target = FetchUrlPolicy::validateNetworkTarget('https://[' . $ip . ']/ca.crl');

            if (!\str_contains($ip, ':')) {
                $target = FetchUrlPolicy::validateNetworkTarget('https://' . $ip . '/ca.crl');
            }

            self::assertIsArray($target, sprintf('Expected URL with %s to be accepted', $ip));
            self::assertSame($ip, $target['ip']);
        }
    }

    #[Test]
    public function validatesEveryResolvedAddressAndRejectsMixedDnsAnswers(): void
    {
        $publicIpv6 = FetchUrlPolicy::validateNetworkTarget(
            'https://public.example.test/ca.crl',
            false,
            false,
            static fn (string $host): array => ['93.184.216.34', '2606:4700::', '2001:4860::'],
        );
        self::assertIsArray($publicIpv6);
        self::assertSame('93.184.216.34', $publicIpv6['ip']);

        foreach ([
            ['93.184.216.34', '127.0.0.1'],
            ['93.184.216.34', '::1'],
            ['93.184.216.34', '::ffff:0:127.0.0.1'],
            ['93.184.216.34', '64:ff9b:1::a9fe:a9fe'],
            ['93.184.216.34', '2002:7f00:1::'],
            ['93.184.216.34', 'fec0::1'],
            ['93.184.216.34', 'not-an-ip'],
        ] as $answer) {
            self::assertNull(FetchUrlPolicy::validateNetworkTarget(
                'https://mixed.example.test/ca.crl',
                false,
                false,
                static function (string $host) use ($answer): array {
                    return $answer;
                },
            ));
        }
    }

    #[Test]
    public function pocBypassUrlsAreRejected(): void
    {
        foreach ([
            'https://[::ffff:0:127.0.0.1]/x',
            'https://[::ffff:0:169.254.169.254]/x',
            'https://[64:ff9b:1::7f00:1]/x',
            'https://[2002:7f00:1::]/x',
            'https://[fec0::1]/x',
            'https://[2001::1]/x',
            'https://[2001:db8::1]/x',
            'https://[ff02::1]/x',
        ] as $url) {
            self::assertNull(FetchUrlPolicy::validateNetworkTarget($url), 'Must reject ' . $url);
        }
    }
}
