<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Tests;

use PHPUnit\Framework\TestCase;
use Renesans\Coroutine\Future;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Http\Client\HttpClient;
use Renesans\Http\Client\HttpClientOptions;
use Renesans\Http\Client\Tests\Support\Http2TestConnection;
use Renesans\Http\HttpServer;
use Renesans\Http\HttpServerOptions;
use Renesans\Server\Connection;
use Renesans\Http2\Settings;
use Renesans\Server\ServerOptions;
use Renesans\Server\TcpServer;
use Time\Duration;

use function Renesans\Coroutine\async;

require_once __DIR__ . '/Support/Http2TestConnection.php';
require_once __DIR__ . '/Support/StreamingTestBody.php';

abstract class HttpClientTestCase extends TestCase
{
    protected EventLoop $loop;

    /** @var list<HttpClient> */
    protected array $clients = [];

    /** @var list<HttpServer|TcpServer> */
    protected array $servers = [];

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

    protected function createClient(?HttpClientOptions $options = null, ?EventLoop $loop = null): HttpClient
    {
        $client = new HttpClient($options, $loop ?? $this->loop);
        $this->clients[] = $client;

        return $client;
    }

    protected function startHttpServer(
        ?HttpServerOptions $options = null,
        ?ServerOptions $serverOptions = null,
        string $address = '127.0.0.1:0',
    ): HttpServer {
        $server = new HttpServer($address, $serverOptions, $this->loop, $options);
        $server->start();
        $this->servers[] = $server;

        return $server;
    }

    protected function startRawServer(callable $handler): TcpServer
    {
        $server = new TcpServer(
            '127.0.0.1:0',
            new ServerOptions(readTimeout: 5.0, writeTimeout: 5.0),
            $this->loop,
        );
        $server->onConnection(static function (Connection $connection) use ($handler): void {
            try {
                $handler($connection);
            } catch (\Throwable) {
            }
        });
        $server->start();
        $this->servers[] = $server;

        return $server;
    }

    protected function startHttp2Server(callable $handler, ?Settings $settings = null): TcpServer
    {
        return $this->startRawServer(function (Connection $connection) use ($handler, $settings): void {
            $h2 = new Http2TestConnection($connection, $this->loop);
            $h2->readClientPreface();
            $h2->sendSettings($settings ?? new Settings(enablePush: false));
            $handler($h2);
        });
    }

    /**
     * @return array{method: string, target: string, headers: array<string, list<string>>, body: string}|null
     */
    protected function readServerRequest(Connection $connection, float $timeout = 2.0): ?array
    {
        $requestLine = $connection->readLine(8192, $timeout);

        if ($requestLine === null) {
            return null;
        }

        $requestLine = rtrim($requestLine, "\r\n");

        if ($requestLine === '') {
            return null;
        }

        $parts = explode(' ', $requestLine, 3);
        $headers = [];

        while (true) {
            $line = $connection->readLine(8192, $timeout);

            if ($line === null) {
                break;
            }

            $line = rtrim($line, "\r\n");

            if ($line === '') {
                break;
            }

            $colon = strpos($line, ':');

            if ($colon === false) {
                continue;
            }

            $name = strtolower(substr($line, 0, $colon));
            $headers[$name][] = trim(substr($line, $colon + 1));
        }

        $body = '';
        $contentLength = isset($headers['content-length'][0]) ? (int) $headers['content-length'][0] : 0;

        if ($contentLength > 0) {
            $body = $connection->readExactly($contentLength, $timeout);
        }

        return [
            'method' => $parts[0],
            'target' => $parts[1],
            'headers' => $headers,
            'body' => $body,
        ];
    }

    /**
     * @param Future<mixed> $future
     */
    protected function awaitFuture(Future $future, float $timeout = 5.0): mixed
    {
        $deadline = hrtime(true) + (int) ($timeout * 1_000_000_000);

        while (!$future->isSettled()) {
            $now = hrtime(true);

            if ($now >= $deadline) {
                $this->fail('Future was not settled in time');
            }

            $remaining = min(20_000_000, $deadline - $now);
            $this->loop->runOnce(Duration::fromNanoseconds(max(1, $remaining)));
        }

        return $future->await();
    }

    protected function inCoroutine(callable $callback, float $timeout = 5.0): mixed
    {
        return $this->awaitFuture(async($callback), $timeout);
    }

    protected function serverUrl(HttpServer|TcpServer $server, string $scheme = 'http'): string
    {
        return $scheme . '://' . $server->getHost() . ':' . $server->getPort();
    }
}
