<?php

declare(strict_types=1);

namespace Renesans\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Http\Cache\ResponseCacheMiddleware;
use Renesans\Http\Cache\ResponseCacheOptions;
use Renesans\Http\Client\HttpClient;
use Renesans\Http\Client\HttpClientOptions;
use Renesans\Http\HttpServer;
use Renesans\Http\HttpServerOptions;
use Renesans\Http\Message\Request;
use Renesans\Http\Message\Response;
use Time\Duration;

use function Renesans\Coroutine\async;

final class HttpCompressionCacheIntegrationTest extends TestCase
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

    #[Test]
    public function http1CompressionNegotiatesBrotliAndZstdWithClient(): void
    {
        $server = $this->startServer();
        $expected = str_repeat('compressible response body ', 100);
        $server->setHandler(static fn (): ResponseInterface => new Response(
            200,
            ['Content-Type' => 'text/plain'],
            $expected,
        ));

        $base = 'http://' . $server->getHost() . ':' . $server->getPort();

        $raw = $this->runCoroutine(function () use ($base): array {
            $brClient = $this->createClient(new HttpClientOptions(
                decompress: false,
                acceptEncoding: 'br',
            ));
            $br = $brClient->sendRequest(new Request('GET', $base . '/body'));

            $zstdClient = $this->createClient(new HttpClientOptions(
                decompress: false,
                acceptEncoding: 'zstd',
            ));
            $zstd = $zstdClient->sendRequest(new Request('GET', $base . '/body'));

            $decodedClient = $this->createClient();
            $decoded = $decodedClient->sendRequest(new Request('GET', $base . '/body'));

            return [
                'brEncoding' => $br->getHeaderLine('Content-Encoding'),
                'brBody' => brotli_uncompress((string) $br->getBody()),
                'zstdEncoding' => $zstd->getHeaderLine('Content-Encoding'),
                'zstdBody' => zstd_uncompress((string) $zstd->getBody()),
                'decodedEncoding' => $decoded->getHeaderLine('Content-Encoding'),
                'decodedBody' => (string) $decoded->getBody(),
            ];
        });

        self::assertSame('br', $raw['brEncoding']);
        self::assertSame($expected, $raw['brBody']);
        self::assertSame('zstd', $raw['zstdEncoding']);
        self::assertSame($expected, $raw['zstdBody']);
        self::assertSame('', $raw['decodedEncoding']);
        self::assertSame($expected, $raw['decodedBody']);
    }

    #[Test]
    public function http2CompressionAndResponseCacheWorkTogether(): void
    {
        $server = $this->startServer();
        $calls = 0;
        $expected = json_encode(['items' => array_fill(0, 120, 'renesans-cache-compression')], JSON_THROW_ON_ERROR);
        $server->use(new ResponseCacheMiddleware(new ResponseCacheOptions(defaultTtl: 60)));
        $server->setHandler(static function (ServerRequestInterface $request) use (&$calls, $expected): ResponseInterface {
            $calls++;

            return new Response(
                200,
                ['Content-Type' => 'application/json', 'Cache-Control' => 'public, max-age=60', 'X-Handler-Calls' => (string) $calls],
                $expected,
            );
        });

        $base = 'http://' . $server->getHost() . ':' . $server->getPort();

        $result = $this->runCoroutine(function () use ($base): array {
            $decodedClient = $this->createClient(new HttpClientOptions(h2c: true));
            $first = $decodedClient->sendRequest(new Request('GET', $base . '/data'));

            $rawClient = $this->createClient(new HttpClientOptions(
                h2c: true,
                decompress: false,
                acceptEncoding: 'zstd',
            ));
            $second = $rawClient->sendRequest(new Request('GET', $base . '/data'));

            return [
                'firstProtocol' => $first->getProtocolVersion(),
                'firstCache' => $first->getHeaderLine('X-Cache'),
                'firstBody' => (string) $first->getBody(),
                'firstCalls' => $first->getHeaderLine('X-Handler-Calls'),
                'secondProtocol' => $second->getProtocolVersion(),
                'secondCache' => $second->getHeaderLine('X-Cache'),
                'secondEncoding' => $second->getHeaderLine('Content-Encoding'),
                'secondBody' => zstd_uncompress((string) $second->getBody()),
                'secondCalls' => $second->getHeaderLine('X-Handler-Calls'),
            ];
        });

        self::assertSame('2.0', $result['firstProtocol']);
        self::assertSame('MISS', $result['firstCache']);
        self::assertSame($expected, $result['firstBody']);
        self::assertSame('1', $result['firstCalls']);
        self::assertSame('2.0', $result['secondProtocol']);
        self::assertSame('HIT', $result['secondCache']);
        self::assertSame('zstd', $result['secondEncoding']);
        self::assertSame($expected, $result['secondBody']);
        self::assertSame('1', $result['secondCalls']);
        self::assertSame(1, $calls);
    }
}
