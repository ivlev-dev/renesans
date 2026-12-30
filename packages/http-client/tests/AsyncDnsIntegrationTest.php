<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Tests;

require_once __DIR__ . '/HttpClientTestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Dns\DnsCodec;
use Renesans\Dns\Message;
use Renesans\Dns\Rcode;
use Renesans\Dns\RecordType;
use Renesans\Dns\ResourceRecord;
use Renesans\EventLoop\StreamWatcher;
use Renesans\Http\Client\Exception\NetworkException;
use Renesans\Http\Client\Exception\TimeoutException;
use Renesans\Http\Client\HttpClientOptions;
use Renesans\Http\Message\Request;
use Renesans\Http\Message\Response;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\await;

final class AsyncDnsIntegrationTest extends HttpClientTestCase
{
    /** @var resource|null */
    private mixed $dnsSocket = null;

    private ?StreamWatcher $dnsWatcher = null;

    /** @var list<string> */
    private array $dnsQuestions = [];

    protected function tearDown(): void
    {
        if ($this->dnsWatcher !== null) {
            $this->dnsWatcher->cancel();
            $this->dnsWatcher = null;
        }

        if (is_resource($this->dnsSocket)) {
            fclose($this->dnsSocket);
        }

        $this->dnsSocket = null;
        $this->dnsQuestions = [];
        parent::tearDown();
    }

    /**
     * @param (callable(Message): Message)|null $responder
     */
    private function startDnsServer(?callable $responder = null, bool $silent = false): int
    {
        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_server('udp://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND);

        if (!is_resource($socket)) {
            self::fail('Unable to bind UDP DNS server: ' . $errstr);
        }

        stream_set_blocking($socket, false);
        $this->dnsSocket = $socket;
        $this->dnsWatcher = $this->loop->onReadable($socket, function () use ($responder, $silent, $socket): void {
            $peer = '';
            $packet = @stream_socket_recvfrom($socket, 65535, 0, $peer);

            if (!is_string($packet) || $packet === '' || !is_string($peer) || $peer === '') {
                return;
            }

            try {
                $query = DnsCodec::decode($packet);
            } catch (\Throwable) {
                return;
            }

            $name = $query->questions[0]->name->getName();
            $this->dnsQuestions[] = $name;

            if ($silent) {
                return;
            }

            $response = $responder !== null
                ? $responder($query)
                : Message::responseTo($query);
            $response->id = $query->id;
            $response->qr = true;

            if ($responder === null) {
                foreach ($query->questions as $question) {
                    if ($question->type === RecordType::A->value) {
                        $response->answers[] = new ResourceRecord($question->name, RecordType::A, 60, '127.0.0.1');
                    }
                }
            }

            @stream_socket_sendto($socket, DnsCodec::encode($response), 0, $peer);
        });

        $address = stream_socket_get_name($socket, false);

        if (!is_string($address)) {
            self::fail('Unable to determine DNS server address');
        }

        $colon = strrpos($address, ':');

        if ($colon === false) {
            self::fail('Unexpected DNS server address: ' . $address);
        }

        return (int) substr($address, $colon + 1);
    }

    #[Test]
    public function resolvesHostnameViaAsyncDnsAndPreservesHostHeader(): void
    {
        $dnsPort = $this->startDnsServer();
        $server = $this->startHttpServer();
        $seen = [];
        $server->setHandler(static function (ServerRequestInterface $request) use (&$seen): ResponseInterface {
            $seen[] = [
                'host' => $request->getHeaderLine('Host'),
                'path' => $request->getUri()->getPath(),
            ];

            return new Response(200, [], 'ok:' . $request->getUri()->getPath());
        });

        $httpPort = $server->getPort();
        $client = $this->createClient($this->httpClientOptions($dnsPort));
        $response = $client->sendRequest(new Request('GET', 'http://renesans.test:' . $httpPort . '/via-dns'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('ok:/via-dns', (string) $response->getBody());
        self::assertSame(['renesans.test', 'renesans.test'], $this->dnsQuestions);
        self::assertSame([
            ['host' => 'renesans.test:' . $httpPort, 'path' => '/via-dns'],
        ], $seen);

        $ipResponse = $client->sendRequest(new Request('GET', 'http://127.0.0.1:' . $httpPort . '/ip'));
        self::assertSame('ok:/ip', (string) $ipResponse->getBody());
        self::assertSame(['renesans.test', 'renesans.test'], $this->dnsQuestions);
    }

    #[Test]
    public function resolvesHostnameInsideConcurrentCoroutines(): void
    {
        $dnsPort = $this->startDnsServer();
        $server = $this->startHttpServer();
        $server->setHandler(static fn (ServerRequestInterface $request): ResponseInterface => new Response(
            200,
            [],
            $request->getUri()->getPath(),
        ));

        $httpPort = $server->getPort();
        $client = $this->createClient($this->httpClientOptions($dnsPort));
        $future = async(static function () use ($client, $httpPort): array {
            $first = async(static fn (): string => (string) $client->sendRequest(
                new Request('GET', 'http://renesans.test:' . $httpPort . '/one'),
            )->getBody());
            $second = async(static fn (): string => (string) $client->sendRequest(
                new Request('GET', 'http://renesans.test:' . $httpPort . '/two'),
            )->getBody());

            return await(\Renesans\Coroutine\Future::all([$first, $second]));
        });

        $result = $this->awaitFuture($future);
        self::assertSame(['/one', '/two'], $result);
        self::assertSame(['renesans.test', 'renesans.test'], $this->dnsQuestions);
    }

    #[Test]
    public function nxdomainRaisesNetworkException(): void
    {
        $dnsPort = $this->startDnsServer(static fn (Message $query): Message => Message::responseTo(
            $query,
            Rcode::NXDOMAIN,
        ));
        $client = $this->createClient($this->httpClientOptions($dnsPort));

        $this->expectException(NetworkException::class);

        try {
            $client->sendRequest(new Request('GET', 'http://missing.test/'));
        } catch (NetworkException $error) {
            self::assertStringContainsString('missing.test', $error->getMessage());
            self::assertSame(['missing.test'], $this->dnsQuestions);

            throw $error;
        }
    }

    #[Test]
    public function localhostDoesNotUseAsyncDns(): void
    {
        $dnsPort = $this->startDnsServer();
        $server = $this->startHttpServer();
        $server->setHandler(static fn (): ResponseInterface => new Response(200, [], 'direct'));

        $client = $this->createClient($this->httpClientOptions($dnsPort));
        $response = $client->sendRequest(new Request('GET', 'http://localhost:' . $server->getPort() . '/'));

        self::assertSame('direct', (string) $response->getBody());
        self::assertSame([], $this->dnsQuestions);
    }

    #[Test]
    public function dnsResolutionRespectsConnectDeadline(): void
    {
        $dnsPort = $this->startDnsServer(null, true);
        $client = $this->createClient(new HttpClientOptions(
            http2: false,
            connectTimeout: 0.05,
            requestTimeout: 2.0,
            dnsNameserver: '127.0.0.1:' . $dnsPort,
            dnsTimeout: 2.0,
        ));
        $started = hrtime(true);

        try {
            $client->sendRequest(new Request('GET', 'http://slow.test/'));
            self::fail('Expected TimeoutException');
        } catch (TimeoutException $error) {
            $elapsed = (hrtime(true) - $started) / 1_000_000_000;
            self::assertLessThan(0.5, $elapsed);
            self::assertSame(['slow.test'], $this->dnsQuestions);
            self::assertNotSame('', $error->getMessage());
        }
    }

    #[Test]
    public function addressFilterValidatesDnsAnswerAndPinsItForConnect(): void
    {
        $dnsPort = $this->startDnsServer();
        $server = $this->startHttpServer();
        $server->setHandler(static fn (): ResponseInterface => new Response(200, [], 'ok'));

        $port = $server->getPort();
        $base = [
            'http2' => false,
            'connectTimeout' => 2.0,
            'requestTimeout' => 3.0,
            'dnsNameserver' => '127.0.0.1:' . $dnsPort,
            'dnsTimeout' => 1.0,
        ];

        $blockedClient = $this->createClient(new HttpClientOptions(
            ...array_merge($base, [
                'addressFilter' => static fn (string $ip): bool => $ip !== '127.0.0.1',
            ]),
        ));

        try {
            $blockedClient->sendRequest(new Request('GET', 'http://pinned.test:' . $port . '/blocked'));
            self::fail('Expected private DNS answer rejection');
        } catch (NetworkException $error) {
            self::assertStringContainsString('blocked', $error->getMessage());
            self::assertStringContainsString('127.0.0.1', $error->getMessage());
        }

        $seen = [];
        $allowedClient = $this->createClient(new HttpClientOptions(
            ...array_merge($base, [
                'addressFilter' => static function (string $ip) use (&$seen): bool {
                    $seen[] = $ip;

                    return $ip === '127.0.0.1';
                },
            ]),
        ));

        $response = $allowedClient->sendRequest(new Request('GET', 'http://pinned.test:' . $port . '/allowed'));
        self::assertSame('ok', (string) $response->getBody());
        self::assertSame(['127.0.0.1'], $seen);
    }

    #[Test]
    public function validatesCanonicalAnswersForAllRecordTypes(): void
    {
        $dnsPort = $this->startDnsServer(static function (Message $query): Message {
            $response = Message::responseTo($query);

            foreach ($query->questions as $question) {
                if ($question->type === RecordType::A->value) {
                    $response->answers[] = new ResourceRecord($question->name, RecordType::A, 60, '127.0.0.1');
                } elseif ($question->type === RecordType::AAAA->value) {
                    $response->answers[] = new ResourceRecord($question->name, RecordType::AAAA, 60, '0:0:0:0:0:0:0:1');
                }
            }

            return $response;
        });
        $server = $this->startHttpServer();
        $seen = [];
        $client = $this->createClient(new HttpClientOptions(
            http2: false,
            connectTimeout: 2.0,
            requestTimeout: 2.0,
            dnsNameserver: '127.0.0.1:' . $dnsPort,
            addressFilter: static function (string $ip) use (&$seen): bool {
                $seen[] = $ip;

                return $ip === '127.0.0.1';
            },
        ));

        try {
            $client->sendRequest(new Request('GET', 'http://mixed.test:' . $server->getPort() . '/'));
            self::fail('Expected blocked IPv6 answer');
        } catch (NetworkException $error) {
            self::assertStringContainsString('blocked', $error->getMessage());
            self::assertStringContainsString('::1', $error->getMessage());
        }

        self::assertSame(['127.0.0.1', '::1'], $seen);
        self::assertSame(0, $server->getConnectionCount());
    }

    #[Test]
    public function failsOverAcrossMultipleResolvedAddresses(): void
    {
        $dnsPort = $this->startDnsServer(static function (Message $query): Message {
            $response = Message::responseTo($query);

            foreach ($query->questions as $question) {
                if ($question->type === RecordType::A->value) {
                    $response->answers[] = new ResourceRecord($question->name, RecordType::A, 60, '127.0.0.2');
                    $response->answers[] = new ResourceRecord($question->name, RecordType::A, 60, '127.0.0.1');
                }
            }

            return $response;
        });
        $server = $this->startHttpServer();
        $server->setHandler(static fn (): ResponseInterface => new Response(200, [], 'ok'));
        $seen = [];
        $client = $this->createClient(new HttpClientOptions(
            http2: false,
            connectTimeout: 2.0,
            requestTimeout: 3.0,
            dnsNameserver: '127.0.0.1:' . $dnsPort,
            addressFilter: static function (string $ip) use (&$seen): bool {
                $seen[] = $ip;

                return true;
            },
        ));
        $response = $client->sendRequest(new Request('GET', 'http://multi.test:' . $server->getPort() . '/ok'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['127.0.0.2', '127.0.0.1'], $seen);
    }

    private function httpClientOptions(int $dnsPort): HttpClientOptions
    {
        return new HttpClientOptions(
            http2: false,
            connectTimeout: 2.0,
            requestTimeout: 3.0,
            dnsNameserver: '127.0.0.1:' . $dnsPort,
            dnsTimeout: 1.0,
        );
    }
}
