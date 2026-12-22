<?php

declare(strict_types=1);

namespace Renesans\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\Coroutine\Future;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Http\Client\HttpClient;
use Renesans\Http\Client\HttpClientOptions;
use Renesans\Http\HttpServer;
use Renesans\Http\HttpServerOptions;
use Renesans\Http\Message\Request;
use Renesans\Http\Message\Response;
use Renesans\Http\StreamingBody;
use Time\Duration;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\delay;

final class Http2ClientServerIntegrationTest extends TestCase
{
    private EventLoop $loop;

    /** @var list<HttpServer> */
    private array $servers = [];

    /** @var list<HttpClient> */
    private array $clients = [];

    protected function setUp(): void
    {
        $this->loop = new EventLoop();
        Loop::set($this->loop);
    }

    protected function tearDown(): void
    {
        foreach ($this->clients as $client) {
            try {
                $client->close();
            } catch (\Throwable) {
            }
        }

        $this->clients = [];

        foreach ($this->servers as $server) {
            try {
                $server->stop(0.0);
            } catch (\Throwable) {
            }
        }

        $this->servers = [];
        Loop::reset();
    }

    private function startServer(?HttpServerOptions $options = null): HttpServer
    {
        $server = new HttpServer('127.0.0.1:0', null, $this->loop, $options);
        $server->start();
        $this->servers[] = $server;

        return $server;
    }

    private function createClient(?HttpClientOptions $options = null): HttpClient
    {
        $client = new HttpClient($options, $this->loop);
        $this->clients[] = $client;

        return $client;
    }

    private function runCoroutine(callable $callback, float $timeout = 10.0): mixed
    {
        $future = async($callback);
        $deadline = hrtime(true) + (int) ($timeout * 1_000_000_000);

        while (!$future->isSettled()) {
            $now = hrtime(true);

            if ($now >= $deadline) {
                $this->fail('Coroutine did not complete in time');
            }

            $remaining = min(20_000_000, $deadline - $now);
            $this->loop->runOnce(Duration::fromNanoseconds(max(1, $remaining)));
        }

        return $future->await();
    }

    private function serverUrl(HttpServer $server): string
    {
        return 'http://' . $server->getHost() . ':' . $server->getPort();
    }

    #[Test]
    public function clientAndRealServerCommunicateOverH2c(): void
    {
        $server = $this->startServer();
        $server->setHandler(static function (ServerRequestInterface $request): ResponseInterface {
            $payload = [
                'method' => $request->getMethod(),
                'path' => $request->getUri()->getPath(),
                'protocol' => $request->getProtocolVersion(),
                'body' => (string) $request->getBody(),
            ];

            return new Response(
                200,
                ['Content-Type' => 'application/json', 'X-Server' => 'renesans'],
                json_encode($payload, JSON_THROW_ON_ERROR),
            );
        });

        $client = $this->createClient(new HttpClientOptions(h2c: true));
        $base = $this->serverUrl($server);

        $result = $this->runCoroutine(static function () use ($client, $base): array {
            $get = $client->sendRequest(new Request('GET', $base . '/hello?x=1'));
            $post = $client->sendRequest(new Request('POST', $base . '/echo', [], 'payload'));

            return [
                'getProtocol' => $get->getProtocolVersion(),
                'getHeader' => $get->getHeaderLine('X-Server'),
                'getBody' => json_decode((string) $get->getBody(), true, 512, JSON_THROW_ON_ERROR),
                'postProtocol' => $post->getProtocolVersion(),
                'postBody' => json_decode((string) $post->getBody(), true, 512, JSON_THROW_ON_ERROR),
            ];
        });

        self::assertSame('2.0', $result['getProtocol']);
        self::assertSame('renesans', $result['getHeader']);
        self::assertSame('GET', $result['getBody']['method']);
        self::assertSame('/hello', $result['getBody']['path']);
        self::assertSame('2.0', $result['getBody']['protocol']);
        self::assertSame('2.0', $result['postProtocol']);
        self::assertSame('POST', $result['postBody']['method']);
        self::assertSame('payload', $result['postBody']['body']);
    }

    #[Test]
    public function parallelRequestsAreMultiplexedOverSingleConnection(): void
    {
        $server = $this->startServer();
        $active = 0;
        $maxActive = 0;

        $server->setHandler(static function (ServerRequestInterface $request) use (&$active, &$maxActive): ResponseInterface {
            $active++;
            $maxActive = max($maxActive, $active);
            delay(0.03);
            $active--;

            return new Response(200, ['Content-Type' => 'text/plain'], $request->getUri()->getPath());
        });

        $client = $this->createClient(new HttpClientOptions(h2c: true));
        $base = $this->serverUrl($server);

        $results = $this->runCoroutine(static function () use ($client, $base, $server): array {
            $futures = [];

            foreach (['/a', '/b', '/c'] as $path) {
                $futures[$path] = async(static function () use ($client, $base, $path): array {
                    $response = $client->sendRequest(new Request('GET', $base . $path));

                    return [
                        'body' => (string) $response->getBody(),
                        'protocol' => $response->getProtocolVersion(),
                    ];
                });
            }

            $bodies = [];
            $protocols = [];
            $maxConnections = 0;

            foreach ($futures as $path => $future) {
                $result = $future->await();
                $bodies[$path] = $result['body'];
                $protocols[$path] = $result['protocol'];
                $maxConnections = max($maxConnections, $server->getConnectionCount());
            }

            return [
                'bodies' => $bodies,
                'protocols' => $protocols,
                'maxConnections' => $maxConnections,
            ];
        });

        self::assertGreaterThanOrEqual(2, $maxActive);
        self::assertSame(['/a' => '/a', '/b' => '/b', '/c' => '/c'], $results['bodies']);
        self::assertSame(['/a' => '2.0', '/b' => '2.0', '/c' => '2.0'], $results['protocols']);
        self::assertSame(1, $results['maxConnections']);
    }

    #[Test]
    public function h2cStreamsRequestAndResponseBodies(): void
    {
        $server = $this->startServer();
        $received = [];

        $server->setHandler(static function (ServerRequestInterface $request) use (&$received): ResponseInterface {
            $body = $request->getBody();
            $content = '';

            while (true) {
                $chunk = $body->read(8192);

                if ($chunk === '') {
                    break;
                }

                $content .= $chunk;
            }

            $received['length'] = strlen($content);
            $received['protocol'] = $request->getProtocolVersion();

            return new Response(
                200,
                ['Content-Type' => 'application/octet-stream'],
                new StreamingBody(static function () use ($content): \Generator {
                    for ($offset = 0, $length = strlen($content); $offset < $length; $offset += 4096) {
                        yield substr($content, $offset, 4096);
                    }
                }),
            );
        });

        $chunks = 30;
        $payload = str_repeat('a', 4096);
        $expectedLength = $chunks * 4096;
        $client = $this->createClient(new HttpClientOptions(h2c: true, responseBufferThreshold: 0));
        $base = $this->serverUrl($server);

        $result = $this->runCoroutine(static function () use ($client, $base, $payload, $chunks): array {
            $requestBody = new StreamingBody(static function () use ($payload, $chunks): \Generator {
                for ($i = 0; $i < $chunks; $i++) {
                    yield $payload;
                }
            });

            $response = $client->sendRequest(new Request('POST', $base . '/stream', [], $requestBody));
            $stream = $response->getBody();
            $received = '';

            while (true) {
                $chunk = $stream->read(8192);

                if ($chunk === '') {
                    break;
                }

                $received .= $chunk;
            }

            return [
                'body' => $received,
                'protocol' => $response->getProtocolVersion(),
            ];
        });

        self::assertSame('2.0', $result['protocol']);
        self::assertSame('2.0', $received['protocol']);
        self::assertSame($expectedLength, $received['length']);
        self::assertSame($expectedLength, strlen($result['body']));
        self::assertSame(str_repeat('a', $expectedLength), $result['body']);
    }

    #[Test]
    public function http1ServerStreamsRequestAndResponseBodiesToClient(): void
    {
        $server = $this->startServer(new HttpServerOptions(http2Enabled: false));
        $received = [];

        $server->setHandler(static function (ServerRequestInterface $request) use (&$received): ResponseInterface {
            $body = $request->getBody();
            $content = '';

            while (true) {
                $chunk = $body->read(4096);

                if ($chunk === '') {
                    break;
                }

                $content .= $chunk;
            }

            $received['length'] = strlen($content);

            return new Response(
                200,
                ['Content-Type' => 'text/plain'],
                new StreamingBody(static function () use ($content): \Generator {
                    foreach (str_split($content, 2048) as $chunk) {
                        yield $chunk;
                    }
                }),
            );
        });

        $expected = str_repeat('b', 20000);
        $client = $this->createClient(new HttpClientOptions(http2: false, responseBufferThreshold: 0));
        $base = $this->serverUrl($server);

        $result = $this->runCoroutine(static function () use ($client, $base, $expected): array {
            $requestBody = new StreamingBody(static function () use ($expected): \Generator {
                foreach (str_split($expected, 2000) as $chunk) {
                    yield $chunk;
                }
            });
            $response = $client->sendRequest(new Request('POST', $base . '/stream', [], $requestBody));
            $stream = $response->getBody();
            $received = '';

            while (true) {
                $chunk = $stream->read(4096);

                if ($chunk === '') {
                    break;
                }

                $received .= $chunk;
            }

            return [
                'body' => $received,
                'protocol' => $response->getProtocolVersion(),
            ];
        });

        self::assertSame('1.1', $result['protocol']);
        self::assertSame(strlen($expected), $received['length']);
        self::assertSame($expected, $result['body']);
    }
}
