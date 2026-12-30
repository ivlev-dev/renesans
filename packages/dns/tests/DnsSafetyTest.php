<?php

declare(strict_types=1);

namespace Renesans\Dns\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\Dns\DnsClient;
use Renesans\Dns\DnsClientOptions;
use Renesans\Dns\DnsCodec;
use Renesans\Dns\DnsName;
use Renesans\Dns\Exception\DnsException;
use Renesans\Dns\Exception\TransportException;
use Renesans\Dns\Message;
use Renesans\Dns\Question;
use Renesans\Dns\RecordClass;
use Renesans\Dns\RecordType;
use Renesans\Dns\ResourceRecord;
use Renesans\Dns\Tests\Support\LocalTcpDnsServer;
use Renesans\Dns\Tests\Support\LocalUdpDnsServer;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\delay;

require_once __DIR__ . '/DnsTestCase.php';

final class DnsSafetyTest extends DnsTestCase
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

    private function startUdp(\Closure $handler): LocalUdpDnsServer
    {
        $server = LocalUdpDnsServer::start($this->loop, $handler);
        $this->servers[] = $server;

        return $server;
    }

    private function startTcp(\Closure $handler, int $port = 0): LocalTcpDnsServer
    {
        $server = LocalTcpDnsServer::start($this->loop, $handler, '127.0.0.1', $port);
        $this->servers[] = $server;

        return $server;
    }

    #[Test]
    public function udpIgnoresMismatchedQuestionOpcodeAndCounts(): void
    {
        $server = null;
        $server = $this->startUdp(function (string $packet, string $peer) use (&$server): null {
            $query = DnsCodec::decode($packet);
            $correct = Message::responseTo($query);
            $correct->answers[] = new ResourceRecord('example.com', RecordType::A, 60, '192.0.2.10');

            $wrongQuestion = clone $correct;
            $wrongQuestion->questions = [new Question(new DnsName('other.example'), RecordType::A, RecordClass::IN)];
            $wrongOpcode = clone $correct;
            $wrongOpcode->opcode = 2;
            $emptyQuestions = clone $correct;
            $emptyQuestions->questions = [];

            foreach ([$wrongQuestion, $wrongOpcode, $emptyQuestions] as $wrong) {
                $encoded = DnsCodec::encode($wrong);
                $this->loop->delay(0.005, static function () use ($server, $encoded, $peer): void {
                    if ($server !== null) {
                        $server->send($encoded, $peer);
                    }
                });
            }

            $encodedCorrect = DnsCodec::encode($correct);
            $this->loop->delay(0.03, static function () use ($server, $encodedCorrect, $peer): void {
                if ($server !== null) {
                    $server->send($encodedCorrect, $peer);
                }
            });

            return null;
        });
        $client = new DnsClient(
            '127.0.0.1:' . $server->port(),
            new DnsClientOptions(timeout: 0.5, retries: 0),
        );
        $response = $this->resolveFuture(async(static fn (): Message => $client->query('example.com')));
        $this->assertSame('192.0.2.10', $response->answers[0]->data);
    }

    #[Test]
    public function temporaryUdpSocketIgnoresMalformedPackets(): void
    {
        $server = null;
        $server = $this->startUdp(function (string $packet, string $peer) use (&$server): null {
            $query = DnsCodec::decode($packet);
            $name = $query->questions[0]->name->getName();

            if (str_starts_with(strtolower($name), 'temp')) {
                if ($server !== null) {
                    $server->send("\x00\x01\x02", $peer);
                }
            }

            $response = Message::responseTo($query);
            $response->answers[] = new ResourceRecord('example.com', RecordType::A, 60, '192.0.2.11');
            $encoded = DnsCodec::encode($response);
            $delay = str_starts_with(strtolower($name), 'temp') ? 0.015 : 0.05;
            $this->loop->delay($delay, static function () use ($server, $encoded, $peer): void {
                if ($server !== null) {
                    $server->send($encoded, $peer);
                }
            });

            return null;
        });
        $client = new DnsClient(
            '127.0.0.1:' . $server->port(),
            new DnsClientOptions(timeout: 0.5, retries: 0),
        );
        $first = async(static fn (): Message => $client->query('slow.example', RecordType::A, 4242));
        $second = async(static fn (): Message => $client->query('temp.example', RecordType::A, 4242));

        $responses = $this->resolveFuture(async(static function () use ($first, $second): array {
            return [\Renesans\Coroutine\await($first), \Renesans\Coroutine\await($second)];
        }));

        $this->assertSame('192.0.2.11', $responses[0]->answers[0]->data);
        $this->assertSame('192.0.2.11', $responses[1]->answers[0]->data);
    }

    #[Test]
    public function tcpResponseWithWrongIdIsRetriedAndRejected(): void
    {
        $tcpCalls = 0;
        $udp = $this->startUdp(function (string $packet): string {
            $query = DnsCodec::decode($packet);

            return DnsCodec::encode(Message::responseTo($query, tc: true));
        });
        $this->startTcp(function (string $packet) use (&$tcpCalls): string {
            $tcpCalls++;
            $query = DnsCodec::decode($packet);

            if ($tcpCalls === 1) {
                $wrong = Message::responseTo($query);
                $wrong->id = ($query->id + 1) & 0xFFFF;

                return DnsCodec::encode($wrong);
            }

            if ($tcpCalls === 2) {
                return \str_repeat("\x00", 12);
            }

            $response = Message::responseTo($query);
            $response->answers[] = new ResourceRecord('example.com', RecordType::A, 60, '192.0.2.12');

            return DnsCodec::encode($response);
        }, $udp->port());
        $client = new DnsClient(
            '127.0.0.1:' . $udp->port(),
            new DnsClientOptions(timeout: 0.5, retries: 2),
        );
        $response = $this->resolveFuture(async(static fn (): Message => $client->query('example.com')));
        $this->assertSame('192.0.2.12', $response->answers[0]->data);
        $this->assertSame(3, $tcpCalls);
    }

    #[Test]
    public function closeCancelsActiveTcpExchangeAndPreventsCacheWrite(): void
    {
        $udp = $this->startUdp(function (string $packet): string {
            $query = DnsCodec::decode($packet);

            return DnsCodec::encode(Message::responseTo($query, tc: true));
        });
        $tcp = $this->startTcp(static fn (string $packet): ?string => null, $udp->port());
        $client = new DnsClient(
            '127.0.0.1:' . $udp->port(),
            new DnsClientOptions(timeout: 2.0, retries: 0),
        );
        $future = async(static fn (): Message => $client->query('example.com'));
        async(static function () use ($client): void {
            delay(0.03);
            $client->close();
        });
        $this->driveUntil(static fn (): bool => $future->isSettled());
        $this->assertTrue($future->isRejected());

        try {
            $future->await();
            $this->fail('Expected TransportException');
        } catch (TransportException) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame(0, $client->getCacheSize());
        $this->assertSame($udp->port(), $tcp->port());
        $udp->close();
        $tcp->close();
        $this->servers = [];
        $this->assertLoopIdle();
    }

    #[Test]
    public function cachedMessageCannotBeMutatedByCaller(): void
    {
        $packets = 0;
        $server = $this->startUdp(function (string $packet) use (&$packets): string {
            $packets++;
            $query = DnsCodec::decode($packet);
            $response = Message::responseTo($query);
            $response->answers[] = new ResourceRecord('example.com', RecordType::A, 60, '192.0.2.13');

            return DnsCodec::encode($response);
        });
        $client = new DnsClient(
            '127.0.0.1:' . $server->port(),
            new DnsClientOptions(timeout: 1.0, retries: 0),
        );
        $results = $this->resolveFuture(async(static function () use ($client): array {
            $first = $client->query('example.com');
            $first->rcode = 2;
            $first->answers = [];
            $second = $client->query('example.com');

            return [$first, $second];
        }));

        $this->assertSame(1, $packets);
        $this->assertSame(2, $results[0]->rcode);
        $this->assertSame([], $results[0]->answers);
        $this->assertSame(0, $results[1]->rcode);
        $this->assertSame('192.0.2.13', $results[1]->answers[0]->data);
    }

    #[Test]
    public function hostnameNameserverIsResolvedWithoutBlockingLoop(): void
    {
        $server = $this->startUdp(function (string $packet): string {
            $query = DnsCodec::decode($packet);
            $response = Message::responseTo($query);
            $response->answers[] = new ResourceRecord('example.com', RecordType::A, 60, '192.0.2.14');

            return DnsCodec::encode($response);
        });
        $client = new DnsClient(
            'localhost:' . $server->port(),
            new DnsClientOptions(timeout: 1.5, retries: 0),
        );
        $timerFired = false;
        async(static function () use (&$timerFired): void {
            delay(0.005);
            $timerFired = true;
        });
        $response = $this->resolveFuture(async(static function () use ($client, &$timerFired): array {
            $response = $client->query('example.com');

            return [$response, $timerFired];
        }));

        $this->assertSame('192.0.2.14', $response[0]->answers[0]->data);
        $this->assertTrue($response[1]);
    }

    #[Test]
    public function codecRejectsMessageLargerThan65535Bytes(): void
    {
        $message = new Message(id: 1, qr: true, questions: [new Question('example.com', RecordType::A, RecordClass::IN)]);
        $data = \str_repeat('x', 200);

        for ($i = 0; $i < 400; $i++) {
            $message->answers[] = new ResourceRecord('example.com', RecordType::TXT, 60, $data);
        }

        $this->expectException(DnsException::class);
        DnsCodec::encode($message);
    }

    #[Test]
    public function caseRandomizationStillValidatesResponse(): void
    {
        $seenCases = [];
        $server = $this->startUdp(function (string $packet) use (&$seenCases): string {
            $query = DnsCodec::decode($packet);
            $seenCases[] = $query->questions[0]->name->getLabels();
            $response = Message::responseTo($query);
            $response->answers[] = new ResourceRecord('example.com', RecordType::A, 60, '192.0.2.15');

            return DnsCodec::encode($response);
        });
        $client = new DnsClient(
            '127.0.0.1:' . $server->port(),
            new DnsClientOptions(timeout: 1.0, retries: 0, randomizeCase: true),
        );
        $response = $this->resolveFuture(async(static fn (): Message => $client->query('randomicase.example')));
        $this->assertSame('192.0.2.15', $response->answers[0]->data);
        $this->assertNotSame(['randomicase', 'example'], $seenCases[0]);
    }
}
