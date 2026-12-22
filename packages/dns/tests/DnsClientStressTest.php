<?php

declare(strict_types=1);

namespace Renesans\Dns\Tests;

use PHPUnit\Framework\Attributes\Test;
use Renesans\Dns\DnsClient;
use Renesans\Dns\DnsClientOptions;
use Renesans\Dns\DnsCodec;
use Renesans\Dns\Message;
use Renesans\Dns\RecordClass;
use Renesans\Dns\RecordType;
use Renesans\Dns\ResourceRecord;
use Renesans\Dns\Tests\Support\LocalUdpDnsServer;

use function Renesans\Coroutine\async;

require_once __DIR__ . '/DnsTestCase.php';

final class DnsClientStressTest extends DnsTestCase
{
    #[Test]
    public function hundredSequentialQueriesCompleteAndLeaveLoopIdle(): void
    {
        $server = LocalUdpDnsServer::start($this->loop, function (string $packet): string {
            $query = DnsCodec::decode($packet);
            $response = Message::responseTo($query);

            foreach ($query->questions as $question) {
                if ($question->type === RecordType::A->value) {
                    $response->answers[] = new ResourceRecord(
                        $question->name,
                        RecordType::A,
                        60,
                        '192.0.2.1',
                    );
                }
            }

            return DnsCodec::encode($response);
        });
        $client = new DnsClient(
            '127.0.0.1:' . $server->port(),
            new DnsClientOptions(timeout: 1.0, retries: 0),
        );

        $future = async(static function () use ($client): int {
            $completed = 0;

            for ($i = 0; $i < 100; $i++) {
                $response = $client->query('example.com', RecordType::A);

                if ($response->answers[0]->data === '192.0.2.1') {
                    $completed++;
                }
            }

            return $completed;
        });

        $completed = $this->resolveFuture($future, 10.0);
        $this->assertSame(100, $completed);

        $server->close();
        $this->assertLoopIdle();
    }

    #[Test]
    public function twentyParallelCoroutinesQueryConcurrently(): void
    {
        $server = LocalUdpDnsServer::start($this->loop, function (string $packet): string {
            $query = DnsCodec::decode($packet);
            $response = Message::responseTo($query, aa: true, ra: true);

            foreach ($query->questions as $question) {
                $response->answers[] = new ResourceRecord(
                    $question->name,
                    $question->type,
                    60,
                    match ($question->type) {
                        RecordType::A->value => '192.0.2.10',
                        RecordType::AAAA->value => '2001:db8::10',
                        RecordType::TXT->value => 'parallel',
                        default => '192.0.2.10',
                    },
                    RecordClass::from($question->class),
                );
            }

            return DnsCodec::encode($response);
        });
        $client = new DnsClient(
            '127.0.0.1:' . $server->port(),
            new DnsClientOptions(timeout: 2.0, retries: 0),
        );

        $futures = [];

        for ($i = 0; $i < 20; $i++) {
            $type = match ($i % 3) {
                0 => RecordType::A,
                1 => RecordType::AAAA,
                default => RecordType::TXT,
            };
            $futures[] = async(static function () use ($client, $type, $i): string {
                $response = $client->query('host' . $i . '.example.com', $type);
                $data = $response->answers[0]->data;

                return \is_string($data) ? $data : $data->texts[0];
            });
        }

        $this->driveUntil(static function () use ($futures): bool {
            foreach ($futures as $future) {
                if ($future->isPending()) {
                    return false;
                }
            }

            return true;
        }, 10.0);

        $results = [];

        foreach ($futures as $future) {
            $results[] = $this->resolveFuture($future);
        }

        $this->assertCount(20, $results);

        foreach ($results as $index => $result) {
            $expected = match ($index % 3) {
                0 => '192.0.2.10',
                1 => '2001:db8::10',
                default => 'parallel',
            };
            $this->assertSame($expected, $result);
        }

        $server->close();
        $this->assertLoopIdle();
    }
}
