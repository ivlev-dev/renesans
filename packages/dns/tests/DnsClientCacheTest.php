<?php

declare(strict_types=1);

namespace Renesans\Dns\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\Dns\DnsClient;
use Renesans\Dns\DnsClientOptions;
use Renesans\Dns\DnsCodec;
use Renesans\Dns\Message;
use Renesans\Dns\Rcode;
use Renesans\Dns\RecordType;
use Renesans\Dns\ResourceRecord;
use Renesans\Dns\SoaRecord;
use Renesans\Dns\Tests\Support\LocalUdpDnsServer;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\delay;

require_once __DIR__ . '/DnsTestCase.php';

final class DnsClientCacheTest extends DnsTestCase
{
    /** @var list<LocalUdpDnsServer> */
    private array $servers = [];

    protected function tearDown(): void
    {
        foreach ($this->servers as $server) {
            $server->close();
        }

        $this->servers = [];
        parent::tearDown();
    }

    /**
     * @param \Closure(string, string): ?string $handler
     */
    private function startUdp(\Closure $handler): LocalUdpDnsServer
    {
        $server = LocalUdpDnsServer::start($this->loop, $handler);
        $this->servers[] = $server;

        return $server;
    }

    #[Test]
    public function cachesPositiveResponseUntilCleared(): void
    {
        $packets = 0;
        $server = $this->startUdp(function (string $packet) use (&$packets): string {
            $packets++;
            $query = DnsCodec::decode($packet);
            $response = Message::responseTo($query);
            $response->answers[] = new ResourceRecord('example.com', RecordType::A, 60, '192.0.2.1');

            return DnsCodec::encode($response);
        });
        $client = new DnsClient(
            '127.0.0.1:' . $server->port(),
            new DnsClientOptions(timeout: 1.0, retries: 0),
        );

        $future = async(static function () use ($client): array {
            $first = $client->query('example.com', RecordType::A);
            $second = $client->query('EXAMPLE.com.', RecordType::A);
            $size = $client->getCacheSize();
            $client->clearCache();
            $sizeAfterClear = $client->getCacheSize();
            $third = $client->query('example.com', RecordType::A);

            return [$first, $second, $third, $size, $sizeAfterClear];
        });

        [$first, $second, $third, $size, $sizeAfterClear] = $this->resolveFuture($future);
        $this->assertSame(2, $packets);
        $this->assertSame('192.0.2.1', $first->answers[0]->data);
        $this->assertSame('192.0.2.1', $second->answers[0]->data);
        $this->assertSame('192.0.2.1', $third->answers[0]->data);
        $this->assertSame(1, $size);
        $this->assertSame(0, $sizeAfterClear);
    }

    #[Test]
    public function doesNotCacheZeroTtlOrTransientErrors(): void
    {
        $packets = 0;
        $server = $this->startUdp(function (string $packet) use (&$packets): string {
            $packets++;
            $query = DnsCodec::decode($packet);

            if ($query->questions[0]->type === RecordType::A->value) {
                $response = Message::responseTo($query);
                $response->answers[] = new ResourceRecord('zero.example', RecordType::A, 0, '192.0.2.2');

                return DnsCodec::encode($response);
            }

            return DnsCodec::encode(Message::responseTo($query, Rcode::SERVFAIL));
        });
        $client = new DnsClient(
            '127.0.0.1:' . $server->port(),
            new DnsClientOptions(timeout: 1.0, retries: 0),
        );

        $future = async(static function () use ($client): void {
            $client->query('zero.example', RecordType::A);
            $client->query('zero.example', RecordType::A);
            $client->query('fail.example', RecordType::AAAA);
            $client->query('fail.example', RecordType::AAAA);
        });

        $this->resolveFuture($future);
        $this->assertSame(4, $packets);
        $this->assertSame(0, $client->getCacheSize());
    }

    #[Test]
    public function expiresEntriesAfterConfiguredMaxTtl(): void
    {
        $packets = 0;
        $server = $this->startUdp(function (string $packet) use (&$packets): string {
            $packets++;
            $query = DnsCodec::decode($packet);
            $response = Message::responseTo($query);
            $response->answers[] = new ResourceRecord('example.com', RecordType::A, 60, '192.0.2.3');

            return DnsCodec::encode($response);
        });
        $client = new DnsClient(
            '127.0.0.1:' . $server->port(),
            new DnsClientOptions(timeout: 1.0, retries: 0, cacheMaxTtl: 0.02),
        );

        $future = async(static function () use ($client): void {
            $client->query('example.com', RecordType::A);
            $client->query('example.com', RecordType::A);
            delay(0.04);
            $client->query('example.com', RecordType::A);
        });

        $this->resolveFuture($future);
        $this->assertSame(2, $packets);
    }

    #[Test]
    public function cachesNegativeResponsesWithNegativeTtl(): void
    {
        $packets = 0;
        $server = $this->startUdp(function (string $packet) use (&$packets): string {
            $packets++;
            $query = DnsCodec::decode($packet);
            $response = Message::responseTo($query, Rcode::NXDOMAIN);

            if ($query->questions[0]->name->getName() === 'missing.example') {
                $response->authorities[] = new ResourceRecord(
                    'example.com',
                    RecordType::SOA,
                    60,
                    new SoaRecord('ns.example.com', 'hostmaster.example.com', 1, 60, 60, 60, 30),
                );
            }

            return DnsCodec::encode($response);
        });
        $client = new DnsClient(
            '127.0.0.1:' . $server->port(),
            new DnsClientOptions(timeout: 1.0, retries: 0),
        );

        $future = async(static function () use ($client): array {
            $first = $client->query('missing.example');
            $second = $client->query('missing.example');

            return [$first, $second];
        });

        [$first, $second] = $this->resolveFuture($future);
        $this->assertSame(1, $packets);
        $this->assertSame(Rcode::NXDOMAIN->value, $first->rcode);
        $this->assertSame(Rcode::NXDOMAIN->value, $second->rcode);
        $this->assertSame(1, $client->getCacheSize());

        $disabled = new DnsClient(
            '127.0.0.1:' . $server->port(),
            new DnsClientOptions(timeout: 1.0, retries: 0, negativeCacheTtl: 0.0),
        );
        $this->resolveFuture(async(static function () use ($disabled): void {
            $disabled->query('nosoa.example');
            $disabled->query('nosoa.example');
        }));
        $this->assertSame(3, $packets);
    }

    #[Test]
    public function coalescesConcurrentQueriesForSameNameAndRestoresIds(): void
    {
        $packets = 0;
        $server = null;
        $server = $this->startUdp(function (string $packet, string $peer) use (&$packets, &$server): ?string {
            $packets++;

            if ($server === null) {
                return null;
            }

            $query = DnsCodec::decode($packet);
            $response = Message::responseTo($query);
            $response->answers[] = new ResourceRecord('slow.example', RecordType::A, 60, '192.0.2.4');
            $encoded = DnsCodec::encode($response);
            $this->loop->delay(0.03, static function () use ($server, $encoded, $peer): void {
                $server->send($encoded, $peer);
            });

            return null;
        });
        $client = new DnsClient(
            '127.0.0.1:' . $server->port(),
            new DnsClientOptions(timeout: 1.0, retries: 0),
        );

        $futures = [];

        for ($i = 0; $i < 5; $i++) {
            $id = 1000 + $i;
            $futures[] = async(static fn (): Message => $client->query('slow.example', RecordType::A, $id));
        }

        $this->driveUntil(static function () use ($futures): bool {
            foreach ($futures as $future) {
                if ($future->isPending()) {
                    return false;
                }
            }

            return true;
        });

        $this->assertSame(1, $packets);

        foreach ($futures as $index => $future) {
            $response = $this->resolveFuture($future);
            $this->assertSame(1000 + $index, $response->id);
            $this->assertSame('192.0.2.4', $response->answers[0]->data);
        }
    }

    #[Test]
    public function cacheEvictsOldestEntryWhenFull(): void
    {
        $packetsByName = [];
        $server = $this->startUdp(function (string $packet) use (&$packetsByName): string {
            $query = DnsCodec::decode($packet);
            $name = $query->questions[0]->name->getName();
            $packetsByName[$name] = ($packetsByName[$name] ?? 0) + 1;
            $response = Message::responseTo($query);
            $response->answers[] = new ResourceRecord($name, RecordType::A, 60, '192.0.2.5');

            return DnsCodec::encode($response);
        });
        $client = new DnsClient(
            '127.0.0.1:' . $server->port(),
            new DnsClientOptions(timeout: 1.0, retries: 0, cacheMaxEntries: 2),
        );

        $future = async(static function () use ($client): void {
            $client->query('a.example');
            $client->query('b.example');
            $client->query('c.example');
            $client->query('a.example');
        });

        $this->resolveFuture($future);
        $this->assertSame(2, $client->getCacheSize());
        $this->assertSame(2, $packetsByName['a.example']);
        $this->assertSame(1, $packetsByName['b.example']);
        $this->assertSame(1, $packetsByName['c.example']);
    }

    #[Test]
    public function validatesCacheOptions(): void
    {
        $options = new DnsClientOptions();
        $this->assertTrue($options->cacheEnabled);
        $this->assertSame(256, $options->cacheMaxEntries);
        $this->assertSame(3600.0, $options->cacheMaxTtl);
        $this->assertSame(30.0, $options->negativeCacheTtl);
        $this->assertTrue($options->coalesceInFlight);

        $invalid = [
            static fn () => new DnsClientOptions(cacheMaxEntries: -1),
            static fn () => new DnsClientOptions(cacheMaxTtl: 0.0),
            static fn () => new DnsClientOptions(cacheMaxTtl: \INF),
            static fn () => new DnsClientOptions(negativeCacheTtl: -1.0),
            static fn () => new DnsClientOptions(negativeCacheTtl: \NAN),
        ];

        foreach ($invalid as $case) {
            try {
                $case();
                $this->fail('Invalid cache options were accepted');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
