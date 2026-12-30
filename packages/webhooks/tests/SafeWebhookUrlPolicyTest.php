<?php

declare(strict_types=1);

namespace Renesans\Webhooks\Tests;

require_once __DIR__ . '/Support/LocalUdpDnsServer.php';

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Coroutine\Coroutine;
use Renesans\Dns\DnsCodec;
use Renesans\Dns\Message;
use Renesans\Dns\Rcode;
use Renesans\Dns\RecordType;
use Renesans\Dns\ResourceRecord;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Webhooks\Exception\WebhookUrlBlockedException;
use Renesans\Webhooks\SafeWebhookUrlPolicy;
use Renesans\Webhooks\Tests\Support\LocalUdpDnsServer;
use Time\Duration;

final class SafeWebhookUrlPolicyTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function blockedUrls(): iterable
    {
        yield 'localhost' => ['http://localhost/hook'];
        yield 'localhost subdomain' => ['https://api.localhost/hook'];
        yield 'loopback v4' => ['http://127.0.0.1/hook'];
        yield 'loopback range' => ['http://127.1.2.3/hook'];
        yield 'loopback shorthand' => ['http://127.1/hook'];
        yield 'decimal ip' => ['http://2130706433/hook'];
        yield 'unspecified v4' => ['http://0.0.0.0/hook'];
        yield 'private 10' => ['http://10.0.0.5/hook'];
        yield 'private 172' => ['http://172.16.0.1/hook'];
        yield 'private 192' => ['http://192.168.1.1/hook'];
        yield 'link local / metadata' => ['http://169.254.169.254/latest/meta-data'];
        yield 'CGNAT / alibaba metadata' => ['http://100.100.100.200/latest/meta-data'];
        yield 'documentation range' => ['http://192.0.2.10/hook'];
        yield 'benchmark range' => ['http://198.18.0.1/hook'];
        yield 'multicast' => ['http://224.0.0.1/hook'];
        yield 'reserved' => ['http://240.0.0.1/hook'];
        yield 'ipv6 loopback' => ['http://[::1]/hook'];
        yield 'ipv6 unspecified' => ['http://[::]/hook'];
        yield 'ipv6 link local' => ['http://[fe80::1]/hook'];
        yield 'ipv6 unique local' => ['http://[fc00::1]/hook'];
        yield 'ipv6 metadata' => ['http://[fd00:ec2::254]/latest/meta-data'];
        yield 'ipv6 mapped loopback' => ['http://[::ffff:127.0.0.1]/hook'];
        yield 'ipv6 mapped metadata' => ['http://[::ffff:169.254.169.254]/hook'];
        yield 'ipv6 documentation' => ['http://[2001:db8::1]/hook'];
        yield 'ipv6 multicast' => ['http://[ff02::1]/hook'];
        yield 'metadata hostname' => ['http://metadata.google.internal/computeMetadata/v1/'];
        yield 'local tld' => ['http://printer.local/hook'];
        yield 'ftp' => ['ftp://93.184.216.34/hook'];
        yield 'userinfo' => ['http://user:pass@93.184.216.34/hook'];
        yield 'empty' => [''];
    }

    #[Test]
    #[DataProvider('blockedUrls')]
    public function blocksNonPublicUrls(string $url): void
    {
        $policy = new SafeWebhookUrlPolicy(resolveDns: false);

        self::assertFalse($policy->isAllowed($url));

        $this->expectException(WebhookUrlBlockedException::class);
        $policy->assertAllowed($url);
    }

    #[Test]
    public function allowsPublicIpLiteralsAndHttps(): void
    {
        $policy = new SafeWebhookUrlPolicy();

        self::assertTrue($policy->isAllowed('https://93.184.216.34/hook'));
        self::assertTrue($policy->isAllowed('http://8.8.8.8/hook'));
        self::assertTrue($policy->isAllowed('https://[2606:4700:4700::1111]/hook'));
        $policy->assertAllowed('https://93.184.216.34/hook');
    }

    #[Test]
    public function resolvesHostnamesAndBlocksPrivateAnswers(): void
    {
        $publicResolver = static fn (string $host): array => ['93.184.216.34', '2606:4700:4700::1111'];
        $policy = new SafeWebhookUrlPolicy(dnsResolver: $publicResolver);
        self::assertTrue($policy->isAllowed('https://hooks.example.com/path'));

        $mixedResolver = static fn (string $host): array => ['93.184.216.34', '10.1.2.3'];
        $mixedPolicy = new SafeWebhookUrlPolicy(dnsResolver: $mixedResolver);
        self::assertFalse($mixedPolicy->isAllowed('https://hooks.example.com/path'));

        $privateResolver = static fn (string $host): array => ['127.0.0.1'];
        $privatePolicy = new SafeWebhookUrlPolicy(dnsResolver: $privateResolver);
        self::assertFalse($privatePolicy->isAllowed('https://rebind.example.com/path'));

        $emptyResolver = static fn (string $host): array => [];
        $emptyPolicy = new SafeWebhookUrlPolicy(dnsResolver: $emptyResolver);
        self::assertFalse($emptyPolicy->isAllowed('https://nxdomain.example.com/path'));

        $invalidResolver = static fn (string $host): array => ['not-an-ip'];
        $invalidPolicy = new SafeWebhookUrlPolicy(dnsResolver: $invalidResolver);
        self::assertFalse($invalidPolicy->isAllowed('https://invalid.example.com/path'));

        $throwingResolver = static function (string $host): array {
            throw new \RuntimeException('DNS down');
        };
        $throwingPolicy = new SafeWebhookUrlPolicy(dnsResolver: $throwingResolver);
        self::assertFalse($throwingPolicy->isAllowed('https://down.example.com/path'));
    }

    #[Test]
    public function addressPolicyBlocksPrivateIpLiteralsAndAllowsPublicOnes(): void
    {
        $policy = new SafeWebhookUrlPolicy();

        self::assertTrue($policy->isAddressAllowed('93.184.216.34'));
        self::assertTrue($policy->isAddressAllowed('2606:4700:4700::1111'));
        self::assertFalse($policy->isAddressAllowed('127.0.0.1'));
        self::assertFalse($policy->isAddressAllowed('10.0.0.5'));
        self::assertFalse($policy->isAddressAllowed('169.254.169.254'));
        self::assertFalse($policy->isAddressAllowed('::1'));
        self::assertFalse($policy->isAddressAllowed('::ffff:169.254.169.254'));
        self::assertFalse($policy->isAddressAllowed('not-an-ip'));

        $allowPrivate = new SafeWebhookUrlPolicy(allowPrivate: true);
        self::assertTrue($allowPrivate->isAddressAllowed('127.0.0.1'));
        self::assertFalse($allowPrivate->isAddressAllowed('not-an-ip'));
    }

    #[Test]
    public function dnsCheckCanBeDisabledButLiteralIpsStayBlocked(): void
    {
        $policy = new SafeWebhookUrlPolicy(resolveDns: false);

        self::assertTrue($policy->isAllowed('https://internal-name.example.com/hook'));
        self::assertFalse($policy->isAllowed('http://127.0.0.1/hook'));
        self::assertFalse($policy->isAllowed('http://localhost/hook'));
    }

    #[Test]
    public function allowPrivatePermitsLocalDevelopmentButKeepsAllowlist(): void
    {
        $policy = new SafeWebhookUrlPolicy(allowPrivate: true, resolveDns: false);

        self::assertTrue($policy->isAllowed('http://localhost:8080/hook'));
        self::assertTrue($policy->isAllowed('http://127.0.0.1/hook'));
        self::assertTrue($policy->isAllowed('http://10.0.0.5/hook'));
        self::assertTrue($policy->isAllowed('http://172.16.0.1/hook'));
        self::assertTrue($policy->isAllowed('http://192.168.1.1/hook'));
        self::assertTrue($policy->isAllowed('http://api.local/hook'));
        self::assertTrue($policy->isAllowed('http://[::1]:9000/hook'));
        self::assertTrue($policy->isAllowed('http://[fc00::1]/hook'));
        self::assertTrue($policy->isAllowed('http://[fd12::1]/hook'));

        $allowlisted = new SafeWebhookUrlPolicy(
            allowPrivate: true,
            allowedHosts: ['localhost', '*.local'],
            resolveDns: false,
        );
        self::assertTrue($allowlisted->isAllowed('http://localhost:8080/hook'));
        self::assertTrue($allowlisted->isAllowed('http://api.local/hook'));
        self::assertFalse($allowlisted->isAllowed('http://127.0.0.1/hook'));
        self::assertFalse($allowlisted->isAllowed('http://example.com/hook'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function allowPrivateBlockedUrls(): iterable
    {
        yield 'metadata v4' => ['http://169.254.169.254/latest/meta-data'];
        yield 'link local v4' => ['http://169.254.10.20/hook'];
        yield 'alibaba metadata' => ['http://100.100.100.200/latest/meta-data'];
        yield 'cgnat' => ['http://100.64.0.1/hook'];
        yield 'unspecified v4' => ['http://0.0.0.0/hook'];
        yield 'multicast v4' => ['http://224.0.0.1/hook'];
        yield 'reserved v4' => ['http://240.0.0.1/hook'];
        yield 'numeric ipv4' => ['http://2130706433/hook'];
        yield 'short numeric ipv4' => ['http://127.1/hook'];
        yield 'metadata hostname' => ['http://metadata.google.internal/computeMetadata/v1/'];
        yield 'metadata subdomain' => ['http://a.metadata.google.internal/'];
        yield 'short metadata hostname' => ['http://metadata/'];
        yield 'instance data hostname' => ['http://instance-data/'];
        yield 'ipv6 link local' => ['http://[fe80::1]/hook'];
        yield 'ipv6 metadata' => ['http://[fd00:ec2::254]/latest/meta-data'];
        yield 'ipv6 unspecified' => ['http://[::]/hook'];
        yield 'ipv6 multicast' => ['http://[ff02::1]/hook'];
        yield 'ipv6 mapped link local' => ['http://[::ffff:169.254.169.254]/hook'];
        yield 'ipv6 compatible link local' => ['http://[::169.254.169.254]/hook'];
        yield 'ipv6 nat64 metadata' => ['http://[64:ff9b::a9fe:a9fe]/hook'];
        yield 'ipv6 documentation' => ['http://[2001:db8::1]/hook'];
    }

    #[Test]
    #[DataProvider('allowPrivateBlockedUrls')]
    public function allowPrivateStillBlocksMetadataAndSpecialRanges(string $url): void
    {
        $policy = new SafeWebhookUrlPolicy(allowPrivate: true, resolveDns: false);

        self::assertFalse($policy->isAllowed($url));

        $this->expectException(WebhookUrlBlockedException::class);
        $policy->assertAllowed($url);
    }

    #[Test]
    public function allowPrivateRejectsDnsAnswersAndAddressChecksForBlockedRanges(): void
    {
        foreach ([
            ['169.254.169.254'],
            ['100.100.100.200'],
            ['fe80::1'],
            ['fd00:ec2::254'],
            ['::ffff:169.254.169.254'],
            ['::169.254.169.254'],
            ['64:ff9b::a9fe:a9fe'],
        ] as $answer) {
            $policy = new SafeWebhookUrlPolicy(
                allowPrivate: true,
                dnsResolver: static fn (string $host): array => $answer,
            );
            self::assertFalse($policy->isAllowed('https://hooks.example.com/path'));
        }

        $policy = new SafeWebhookUrlPolicy(allowPrivate: true, resolveDns: false);
        self::assertFalse($policy->isAddressAllowed('169.254.169.254'));
        self::assertFalse($policy->isAddressAllowed('100.100.100.200'));
        self::assertFalse($policy->isAddressAllowed('fe80::1'));
        self::assertFalse($policy->isAddressAllowed('fd00:ec2::254'));
        self::assertFalse($policy->isAddressAllowed('::ffff:169.254.169.254'));
        self::assertFalse($policy->isAddressAllowed('::169.254.169.254'));
        self::assertFalse($policy->isAddressAllowed('64:ff9b::a9fe:a9fe'));
        self::assertTrue($policy->isAddressAllowed('127.0.0.1'));
        self::assertTrue($policy->isAddressAllowed('10.0.0.5'));
        self::assertTrue($policy->isAddressAllowed('::1'));
        self::assertTrue($policy->isAddressAllowed('fc00::1'));
    }

    #[Test]
    public function allowPrivateDnsCheckBlocksMetadataRebinding(): void
    {
        $calls = 0;
        $policy = new SafeWebhookUrlPolicy(
            allowPrivate: true,
            dnsResolver: static function (string $_host) use (&$calls): array {
                $calls++;

                return $calls === 1 ? ['127.0.0.1'] : ['169.254.169.254'];
            },
        );

        self::assertTrue($policy->isAllowed('http://rebind.example.com/hook'));
        self::assertFalse($policy->isAllowed('http://rebind.example.com/hook'));
        self::assertSame(2, $calls);
    }

    #[Test]
    public function enforcesHostAllowlistForResolvedHosts(): void
    {
        $publicResolver = static fn (string $host): array => ['93.184.216.34'];
        $policy = new SafeWebhookUrlPolicy(
            allowedHosts: ['hooks.example.com', '*.events.example.com'],
            dnsResolver: $publicResolver,
        );

        self::assertTrue($policy->isAllowed('https://hooks.example.com/path'));
        self::assertTrue($policy->isAllowed('https://a.events.example.com/path'));
        self::assertTrue($policy->isAllowed('https://a.b.events.example.com/path'));
        self::assertFalse($policy->isAllowed('https://events.example.com/path'));
        self::assertFalse($policy->isAllowed('https://evil-example.com/path'));
        self::assertFalse($policy->isAllowed('https://hooks.example.com.evil.test/path'));
    }

    #[Test]
    public function rejectsInvalidAllowlistConfiguration(): void
    {
        foreach ([[''], ['*.bad..host'], ['bad host'], [123]] as $hosts) {
            try {
                new SafeWebhookUrlPolicy(allowedHosts: $hosts);
                self::fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $policy = new SafeWebhookUrlPolicy(allowedHosts: ['[::1]'], allowPrivate: true);
        self::assertTrue($policy->isAllowed('http://[::1]/hook'));
    }

    #[Test]
    public function coroutineResolutionUsesAsyncDnsWithoutBlockingEventLoop(): void
    {
        $loop = new EventLoop();
        Loop::set($loop);
        $queryCount = 0;
        $timerFired = false;
        $server = null;
        $server = LocalUdpDnsServer::start($loop, static function (string $packet, string $peer) use ($loop, &$server, &$queryCount): ?string {
            $query = DnsCodec::decode($packet);
            $queryCount++;
            $type = $query->questions[0]->type ?? RecordType::A->value;
            $response = Message::responseTo($query, Rcode::NOERROR, aa: true, ra: true);

            if ($type === RecordType::A->value) {
                $response->answers[] = new ResourceRecord('async.example.test', RecordType::A, 60, '93.184.216.34');
            } elseif ($type === RecordType::AAAA->value) {
                $response->answers[] = new ResourceRecord('async.example.test', RecordType::AAAA, 60, '2606:4700:4700::1111');
            }

            $wire = DnsCodec::encode($response);
            $loop->delay(0.05, static function () use (&$server, $wire, $peer): void {
                $server?->send($wire, $peer);
            });

            return null;
        });
        $policy = new SafeWebhookUrlPolicy(dnsNameserver: '127.0.0.1:' . $server->port());
        $loop->delay(0.01, static function () use (&$timerFired): void {
            $timerFired = true;
        });

        try {
            $future = Coroutine::createOn($loop, static function () use ($policy): bool {
                $policy->assertAllowed('https://async.example.test/hook');

                return true;
            })->getFuture();
            $deadline = hrtime(true) + 2_000_000_000;

            while ($future->isPending()) {
                if (hrtime(true) >= $deadline) {
                    self::fail('Async DNS coroutine did not finish in time');
                }

                $loop->runOnce(Duration::fromMilliseconds(5));
            }

            self::assertSame(true, $future->await());
            self::assertTrue($timerFired);
            self::assertSame(2, $queryCount);
        } finally {
            $server->close();
            Loop::reset();
        }
    }
}
