<?php

declare(strict_types=1);

namespace Renesans\Dns\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\Coroutine\Exception\TimeoutException;
use Renesans\Dns\CaaRecord;
use Renesans\Dns\DnsClient;
use Renesans\Dns\DnsClientOptions;
use Renesans\Dns\DnsCodec;
use Renesans\Dns\DnsName;
use Renesans\Dns\Exception\TransportException;
use Renesans\Dns\Message;
use Renesans\Dns\MxRecord;
use Renesans\Dns\Rcode;
use Renesans\Dns\RecordClass;
use Renesans\Dns\RecordType;
use Renesans\Dns\ResourceRecord;
use Renesans\Dns\SrvRecord;
use Renesans\Dns\Tests\Support\LocalTcpDnsServer;
use Renesans\Dns\Tests\Support\LocalUdpDnsServer;
use Renesans\Dns\TxtRecord;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\await;

require_once __DIR__ . '/DnsTestCase.php';

final class DnsClientTest extends DnsTestCase
{
    /** @var list<LocalUdpDnsServer|LocalTcpDnsServer> */
    private array $servers = [];

    protected function tearDown(): void
    {
        foreach ($this->servers as $server) {
            $server->close();
        }

        $this->servers = [];
        parent::tearDown();
    }

    private function startUdp(\Closure $handler, string $host = '127.0.0.1', int $port = 0): LocalUdpDnsServer
    {
        $server = LocalUdpDnsServer::start($this->loop, $handler, $host, $port);
        $this->servers[] = $server;

        return $server;
    }

    private function startTcp(\Closure $handler, string $host = '127.0.0.1', int $port = 0): LocalTcpDnsServer
    {
        $server = LocalTcpDnsServer::start($this->loop, $handler, $host, $port);
        $this->servers[] = $server;

        return $server;
    }

    #[Test]
    public function udpQueryReturnsResponseAndClosesSocket(): void
    {
        $queryId = null;
        $server = $this->startUdp(function (string $packet) use (&$queryId): string {
            $query = DnsCodec::decode($packet);
            $queryId = $query->id;
            $response = Message::responseTo($query, Rcode::NOERROR, aa: true, ra: true);
            $response->answers[] = new ResourceRecord('example.com', RecordType::A, 300, '192.0.2.1');

            return DnsCodec::encode($response);
        });
        $client = new DnsClient('127.0.0.1:' . $server->port(), new DnsClientOptions(timeout: 1.0, retries: 0));
        $future = async(static fn (): Message => $client->query('example.com', RecordType::A));

        $response = $this->resolveFuture($future);
        $this->assertSame($queryId, $response->id);
        $this->assertTrue($response->qr);
        $this->assertSame(Rcode::NOERROR->value, $response->rcode);
        $this->assertCount(1, $response->answers);
        $this->assertSame('192.0.2.1', $response->answers[0]->data);

        $server->close();
        $this->servers = [];
        $this->assertLoopIdle();
    }

    #[Test]
    public function udpQuerySendsEdnsOptRecord(): void
    {
        $captured = [];
        $server = $this->startUdp(function (string $packet) use (&$captured): string {
            $query = DnsCodec::decode($packet);
            $captured[] = $query;
            $response = Message::responseTo($query);
            $response->answers[] = new ResourceRecord('example.com', RecordType::A, 60, '192.0.2.2');

            return DnsCodec::encode($response);
        });
        $client = new DnsClient('127.0.0.1:' . $server->port(), new DnsClientOptions());

        $response = $this->resolveFuture(async(static fn (): Message => $client->query('example.com')));
        $this->assertSame('192.0.2.2', $response->answers[0]->data);
        $this->assertCount(1, $captured);
        $this->assertCount(1, $captured[0]->additionals);

        $opt = $captured[0]->additionals[0];
        $this->assertSame(RecordType::OPT->value, $opt->type);
        $this->assertTrue($opt->name->isRoot());
        $this->assertSame(1232, $opt->class);
        $this->assertSame(0, $opt->ttl);
        $this->assertSame('', $opt->data);
    }

    #[Test]
    public function udpQueryOmitsEdnsWhenDisabledOrPayloadTooSmall(): void
    {
        $captured = [];
        $handler = function (string $packet) use (&$captured): string {
            $query = DnsCodec::decode($packet);
            $captured[] = $query;

            return DnsCodec::encode(Message::responseTo($query));
        };
        $server = $this->startUdp($handler);
        $nameserver = '127.0.0.1:' . $server->port();

        $noEdns = new DnsClient($nameserver, new DnsClientOptions(useEdns: false, retries: 0));
        $this->resolveFuture(async(static fn (): Message => $noEdns->query('a.example')));
        $this->assertCount(0, $captured[0]->additionals);

        $smallPayload = new DnsClient($nameserver, new DnsClientOptions(udpPayloadSize: 512, retries: 0));
        $this->resolveFuture(async(static fn (): Message => $smallPayload->query('b.example')));
        $this->assertCount(0, $captured[1]->additionals);

        $customPayload = new DnsClient($nameserver, new DnsClientOptions(udpPayloadSize: 4096, retries: 0));
        $this->resolveFuture(async(static fn (): Message => $customPayload->query('c.example')));
        $this->assertSame(4096, $captured[2]->additionals[0]->class);
    }

    #[Test]
    public function udpQuerySupportsVariousRecordTypes(): void
    {
        $server = $this->startUdp(function (string $packet): string {
            $query = DnsCodec::decode($packet);
            $type = $query->questions[0]->type;
            $response = Message::responseTo($query);
            $response->answers[] = match ($type) {
                RecordType::A->value => new ResourceRecord('example.com', RecordType::A, 60, '192.0.2.3'),
                RecordType::AAAA->value => new ResourceRecord('example.com', RecordType::AAAA, 60, '2001:db8::1'),
                RecordType::MX->value => new ResourceRecord('example.com', RecordType::MX, 60, new MxRecord(10, 'mail.example.com')),
                RecordType::TXT->value => new ResourceRecord('example.com', RecordType::TXT, 60, new TxtRecord(['v=spf1 -all'])),
                RecordType::CAA->value => new ResourceRecord('example.com', RecordType::CAA, 60, new CaaRecord(0, 'issue', 'ca.example')),
                RecordType::SRV->value => new ResourceRecord('example.com', RecordType::SRV, 60, ['priority' => 1, 'weight' => 2, 'port' => 3, 'target' => 't.example']),
                default => new ResourceRecord('example.com', 999, 60, "\x01\x02"),
            };

            return DnsCodec::encode($response);
        });
        $client = new DnsClient('127.0.0.1:' . $server->port(), new DnsClientOptions(retries: 0));

        $types = [
            RecordType::A->value,
            RecordType::AAAA->value,
            RecordType::MX->value,
            RecordType::TXT->value,
            RecordType::CAA->value,
            RecordType::SRV->value,
            999,
        ];

        $future = async(static function () use ($client, $types): array {
            $results = [];

            foreach ($types as $type) {
                $response = $client->query('example.com', $type);
                $data = $response->answers[0]->data;
                $results[] = match (true) {
                    \is_string($data) => $data,
                    $data instanceof DnsName => $data->getName(),
                    $data instanceof MxRecord => $data->exchange->getName(),
                    $data instanceof TxtRecord => $data->texts[0],
                    $data instanceof CaaRecord => $data->value,
                    $data instanceof SrvRecord => $data->target->getName(),
                    default => 'unexpected',
                };
            }

            return $results;
        });

        $results = $this->resolveFuture($future);

        $this->assertSame(
            [
                '192.0.2.3',
                '2001:db8::1',
                'mail.example.com',
                'v=spf1 -all',
                'ca.example',
                't.example',
                "\x01\x02",
            ],
            $results,
        );
    }

    #[Test]
    public function udpQueryReturnsErrorResponsesWithoutThrowing(): void
    {
        $server = $this->startUdp(function (string $packet): string {
            $query = DnsCodec::decode($packet);
            $rcode = $query->questions[0]->name->equals('servfail.example') ? Rcode::SERVFAIL : Rcode::NXDOMAIN;

            return DnsCodec::encode(Message::responseTo($query, $rcode));
        });
        $client = new DnsClient('127.0.0.1:' . $server->port(), new DnsClientOptions(retries: 0));
        $future = async(static function () use ($client): array {
            return [
                $client->query('missing.example'),
                $client->query('servfail.example'),
            ];
        });

        [$nxdomain, $servfail] = $this->resolveFuture($future);
        $this->assertSame(Rcode::NXDOMAIN->value, $nxdomain->rcode);
        $this->assertSame(Rcode::SERVFAIL->value, $servfail->rcode);
        $this->assertTrue($nxdomain->isResponse());
    }

    #[Test]
    public function resolveReturnsAddressesFromAnswers(): void
    {
        $server = $this->startUdp(function (string $packet): string {
            $query = DnsCodec::decode($packet);
            $response = Message::responseTo($query);
            $response->answers[] = new ResourceRecord('example.com', RecordType::A, 60, '192.0.2.4');
            $response->answers[] = new ResourceRecord('example.com', RecordType::A, 60, '192.0.2.5');
            $response->answers[] = new ResourceRecord('example.com', RecordType::CNAME, 60, 'alias.example.com');

            return DnsCodec::encode($response);
        });
        $client = new DnsClient('127.0.0.1:' . $server->port(), new DnsClientOptions(retries: 0));

        $addresses = $this->resolveFuture(async(static fn (): array => $client->resolve('example.com')));
        $this->assertSame(['192.0.2.4', '192.0.2.5'], $addresses);
    }

    #[Test]
    public function udpIgnoresMismatchedIdAndNonResponsePackets(): void
    {
        $packets = 0;
        $server = null;
        $server = $this->startUdp(function (string $packet, string $peer) use (&$packets, &$server): string {
            $packets++;
            $query = DnsCodec::decode($packet);
            $correct = Message::responseTo($query);
            $correct->answers[] = new ResourceRecord('example.com', RecordType::A, 60, '192.0.2.6');

            if ($packets === 1) {
                $wrongId = Message::responseTo($query);
                $wrongId->id = ($query->id + 1) & 0xFFFF;
                $notResponse = Message::responseTo($query);
                $notResponse->qr = false;
                $encodedCorrect = DnsCodec::encode($correct);
                $this->loop->delay(0.02, static function () use ($server, $encodedCorrect, $peer): void {
                    if ($server !== null) {
                        $server->send($encodedCorrect, $peer);
                    }
                });

                if ($server !== null) {
                    $server->send(DnsCodec::encode($notResponse), $peer);
                }

                return DnsCodec::encode($wrongId);
            }

            return DnsCodec::encode($correct);
        });
        $client = new DnsClient('127.0.0.1:' . $server->port(), new DnsClientOptions(timeout: 0.5, retries: 0));

        $response = $this->resolveFuture(async(static fn (): Message => $client->query('example.com')));
        $this->assertSame('192.0.2.6', $response->answers[0]->data);
        $this->assertSame(1, $packets);
    }

    #[Test]
    public function udpIgnoresWrongIdUntilTimeoutThenFails(): void
    {
        $packets = 0;
        $server = $this->startUdp(function (string $packet) use (&$packets): string {
            $packets++;
            $query = DnsCodec::decode($packet);
            $wrong = Message::responseTo($query);
            $wrong->id = ($query->id + 1) & 0xFFFF;

            return DnsCodec::encode($wrong);
        });
        $client = new DnsClient(
            '127.0.0.1:' . $server->port(),
            new DnsClientOptions(timeout: 0.05, retries: 0),
        );
        $future = async(static fn (): Message => $client->query('example.com'));

        try {
            $this->resolveFuture($future);
            $this->fail('Expected TransportException');
        } catch (TransportException $error) {
            $this->assertInstanceOf(TimeoutException::class, $error->getPrevious());
        }

        $this->assertGreaterThanOrEqual(1, $packets);
    }

    #[Test]
    public function udpRetriesAfterDroppedPacket(): void
    {
        $packets = 0;
        $server = $this->startUdp(function (string $packet) use (&$packets): ?string {
            $packets++;

            if ($packets === 1) {
                return null;
            }

            $query = DnsCodec::decode($packet);
            $response = Message::responseTo($query);
            $response->answers[] = new ResourceRecord('example.com', RecordType::A, 60, '192.0.2.7');

            return DnsCodec::encode($response);
        });
        $client = new DnsClient(
            '127.0.0.1:' . $server->port(),
            new DnsClientOptions(timeout: 0.05, retries: 1),
        );

        $response = $this->resolveFuture(async(static fn (): Message => $client->query('example.com')));
        $this->assertSame(2, $packets);
        $this->assertSame('192.0.2.7', $response->answers[0]->data);
    }

    #[Test]
    public function udpExhaustsRetriesAndThrowsTransportException(): void
    {
        $packets = 0;
        $server = $this->startUdp(function (string $packet) use (&$packets): ?string {
            $packets++;

            return null;
        });
        $client = new DnsClient(
            '127.0.0.1:' . $server->port(),
            new DnsClientOptions(timeout: 0.03, retries: 2),
        );
        $future = async(static fn (): Message => $client->query('example.com'));

        $started = \hrtime(true);

        try {
            $this->resolveFuture($future);
            $this->fail('Expected TransportException');
        } catch (TransportException) {
            $this->addToAssertionCount(1);
        }

        $elapsed = (\hrtime(true) - $started) / 1_000_000_000;
        $this->assertSame(3, $packets);
        $this->assertLessThan(1.5, $elapsed);
    }

    #[Test]
    public function udpFallsBackToTcpWhenTruncated(): void
    {
        $udpPackets = 0;
        $tcpPackets = 0;
        $udp = $this->startUdp(function (string $packet) use (&$udpPackets): string {
            $udpPackets++;
            $query = DnsCodec::decode($packet);

            return DnsCodec::encode(Message::responseTo($query, tc: true));
        });
        $tcp = $this->startTcp(function (string $packet) use (&$tcpPackets): string {
            $tcpPackets++;
            $query = DnsCodec::decode($packet);
            $response = Message::responseTo($query);
            $response->answers[] = new ResourceRecord('example.com', RecordType::A, 60, '192.0.2.8');

            return DnsCodec::encode($response);
        }, port: $udp->port());
        $client = new DnsClient('127.0.0.1:' . $udp->port(), new DnsClientOptions(timeout: 1.0, retries: 0));

        $response = $this->resolveFuture(async(static fn (): Message => $client->query('example.com')));
        $this->assertSame(1, $udpPackets);
        $this->assertSame(1, $tcpPackets);
        $this->assertSame('192.0.2.8', $response->answers[0]->data);
        $this->assertSame($udp->port(), $tcp->port());
    }

    #[Test]
    public function udpTruncatedResponseReturnedWhenTcpFallbackDisabled(): void
    {
        $tcpPackets = 0;
        $udp = $this->startUdp(function (string $packet): string {
            $query = DnsCodec::decode($packet);

            return DnsCodec::encode(Message::responseTo($query, tc: true));
        });
        $this->startTcp(function (string $packet) use (&$tcpPackets): string {
            $tcpPackets++;
            $query = DnsCodec::decode($packet);

            return DnsCodec::encode(Message::responseTo($query));
        }, port: $udp->port());
        $client = new DnsClient(
            '127.0.0.1:' . $udp->port(),
            new DnsClientOptions(timeout: 1.0, retries: 0, tcpFallbackOnTruncated: false),
        );

        $response = $this->resolveFuture(async(static fn (): Message => $client->query('example.com')));
        $this->assertTrue($response->tc);
        $this->assertSame(0, $tcpPackets);
    }

    #[Test]
    public function tcpFallbackThrowsTransportExceptionOnTimeout(): void
    {
        $udp = $this->startUdp(function (string $packet): string {
            $query = DnsCodec::decode($packet);

            return DnsCodec::encode(Message::responseTo($query, tc: true));
        });
        $tcp = $this->startTcp(function (string $packet): ?string {
            return null;
        }, port: $udp->port());
        $client = new DnsClient('127.0.0.1:' . $udp->port(), new DnsClientOptions(timeout: 0.05, retries: 0));
        $future = async(static fn (): Message => $client->query('example.com'));

        $this->expectException(TransportException::class);

        try {
            $this->resolveFuture($future);
        } finally {
            $this->assertSame($udp->port(), $tcp->port());
        }
    }

    #[Test]
    public function queryOutsideCoroutineThrowsLogicException(): void
    {
        $client = new DnsClient('127.0.0.1:53');

        $this->expectException(\LogicException::class);
        $client->query('example.com');
    }

    #[Test]
    public function parsesIpv4AndIpv6Nameservers(): void
    {
        $this->assertSame('127.0.0.1:5353', (new DnsClient('127.0.0.1:5353'))->getNameserver());
        $this->assertSame('127.0.0.1:53', (new DnsClient('127.0.0.1'))->getNameserver());
        $this->assertSame('127.0.0.1:5353', (new DnsClient('127.0.0.1', new DnsClientOptions(port: 5353)))->getNameserver());
        $this->assertSame('[::1]:5353', (new DnsClient('[::1]:5353'))->getNameserver());
        $this->assertSame('[2001:db8::1]:53', (new DnsClient('2001:db8::1'))->getNameserver());
        $this->assertSame('[2001:db8::1]:53', (new DnsClient('2001:db8::1', new DnsClientOptions(port: 53)))->getNameserver());
        $this->assertSame('dns.example.com:5353', (new DnsClient('dns.example.com:5353'))->getNameserver());
        $this->assertSame('localhost:53', (new DnsClient('localhost'))->getNameserver());
    }

    #[Test]
    public function rejectsInvalidNameservers(): void
    {
        $invalid = [
            '',
            '   ',
            'not a host',
            '[::1',
            '[::1]:0',
            '[::1]:65536',
            '[192.0.2.1]:53',
            '127.0.0.1:0',
            '127.0.0.1:65536',
            '127.0.0.1:abc',
            '999.999.999.999',
            'bad/host',
        ];

        foreach ($invalid as $nameserver) {
            try {
                new DnsClient($nameserver);
                $this->fail('Nameserver "' . $nameserver . '" was accepted');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function validatesClientOptions(): void
    {
        $valid = new DnsClientOptions();
        $this->assertSame(2.0, $valid->timeout);
        $this->assertSame(1, $valid->retries);
        $this->assertSame(1232, $valid->udpPayloadSize);
        $this->assertTrue($valid->useEdns);
        $this->assertTrue($valid->tcpFallbackOnTruncated);
        $this->assertSame(53, $valid->port);

        $invalid = [
            static fn () => new DnsClientOptions(timeout: 0.0),
            static fn () => new DnsClientOptions(timeout: -1.0),
            static fn () => new DnsClientOptions(timeout: \INF),
            static fn () => new DnsClientOptions(timeout: \NAN),
            static fn () => new DnsClientOptions(retries: -1),
            static fn () => new DnsClientOptions(udpPayloadSize: -1),
            static fn () => new DnsClientOptions(udpPayloadSize: 65536),
            static fn () => new DnsClientOptions(port: 0),
            static fn () => new DnsClientOptions(port: 65536),
        ];

        foreach ($invalid as $case) {
            try {
                $case();
                $this->fail('Invalid options were accepted');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function udpQueryWorksOverIpv6Loopback(): void
    {
        try {
            $server = $this->startUdp(function (string $packet): string {
                $query = DnsCodec::decode($packet);
                $response = Message::responseTo($query);
                $response->answers[] = new ResourceRecord('example.com', RecordType::AAAA, 60, '2001:db8::1');
                $response->additionals[] = new ResourceRecord('', RecordType::OPT, 0, '', 1232);

                return DnsCodec::encode($response);
            }, '::1');
        } catch (\RuntimeException $error) {
            $this->markTestSkipped('IPv6 loopback is not available: ' . $error->getMessage());
        }

        $client = new DnsClient('[::1]:' . $server->port(), new DnsClientOptions(timeout: 1.0, retries: 0));
        $response = $this->resolveFuture(async(static fn (): Message => $client->query('example.com', RecordType::AAAA)));
        $this->assertSame('2001:db8::1', $response->answers[0]->data);
        $this->assertSame(1232, $response->additionals[0]->class);
    }
}
