<?php

declare(strict_types=1);

namespace Renesans\WebSocket\Tests;

use PHPUnit\Framework\TestCase;
use Renesans\Coroutine\Future;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Http\HttpServer;
use Renesans\WebSocket\Tests\Support\RawClient;
use Renesans\WebSocket\WebSocketClient;
use Renesans\WebSocket\WebSocketConnection;
use Renesans\WebSocket\WebSocketOptions;
use Renesans\WebSocket\WebSocketServer;
use Time\Duration;

use function Renesans\Coroutine\async;

require_once __DIR__ . '/Support/RawClient.php';
require_once __DIR__ . '/Support/ScriptedTransport.php';

abstract class WebSocketTestCase extends TestCase
{
    protected EventLoop $loop;

    /** @var list<HttpServer> */
    private array $servers = [];

    /** @var list<WebSocketConnection> */
    private array $connections = [];

    /** @var list<RawClient> */
    private array $rawClients = [];

    protected function setUp(): void
    {
        $this->loop = new EventLoop();
        Loop::set($this->loop);
    }

    protected function tearDown(): void
    {
        foreach ($this->connections as $connection) {
            try {
                if (!$connection->isClosed()) {
                    $connection->close(1000);
                }
            } catch (\Throwable) {
            }
        }

        $this->connections = [];

        foreach ($this->rawClients as $client) {
            try {
                $client->close();
            } catch (\Throwable) {
            }
        }

        $this->rawClients = [];

        foreach ($this->servers as $server) {
            try {
                $server->stop(0.0);
            } catch (\Throwable) {
            }
        }

        $this->servers = [];

        $deadline = \hrtime(true) + 2_000_000_000;

        while (!$this->loop->isIdle()) {
            $now = \hrtime(true);

            if ($now >= $deadline) {
                break;
            }

            $remaining = \min(20_000_000, $deadline - $now);
            $this->loop->runOnce(Duration::fromNanoseconds(\max(1, $remaining)));
        }

        $idle = $this->loop->isIdle();
        Loop::reset();
        $this->assertTrue($idle, 'Event loop must be idle after test cleanup');
    }

    protected function createHttpServer(): HttpServer
    {
        $http = new HttpServer('127.0.0.1:0', null, $this->loop);
        $this->servers[] = $http;

        return $http;
    }

    /**
     * @return array{HttpServer, WebSocketServer}
     */
    protected function createServer(WebSocketOptions $wsOptions = new WebSocketOptions()): array
    {
        $http = $this->createHttpServer();
        $ws = new WebSocketServer($wsOptions);
        $ws->attach($http);

        return [$http, $ws];
    }

    /**
     * @return array{HttpServer, WebSocketServer}
     */
    protected function startEchoServer(?WebSocketOptions $options = null): array
    {
        [$http, $ws] = $this->createServer($options ?? new WebSocketOptions());
        $ws->onConnection(static function (WebSocketConnection $connection): void {
            while (($message = $connection->receive()) !== null) {
                if ($message->isText()) {
                    $connection->sendText($message->payload);
                } else {
                    $connection->sendBinary($message->payload);
                }
            }
        });
        $http->start();

        return [$http, $ws];
    }

    protected function trackConnection(WebSocketConnection $connection): WebSocketConnection
    {
        $this->connections[] = $connection;

        return $connection;
    }

    /**
     * @param array<string, string|list<string>> $headers
     */
    protected function connectWebSocket(
        HttpServer $http,
        array $headers = [],
        ?WebSocketOptions $options = null,
        ?float $timeout = 2.0,
        string $path = '/ws',
    ): WebSocketConnection {
        $url = 'ws://' . $http->getAddress() . $path;
        $connection = WebSocketClient::connect($url, $headers, $options, $timeout);
        $this->trackConnection($connection);

        return $connection;
    }

    protected function connectRaw(HttpServer $http): RawClient
    {
        $errno = 0;
        $errstr = '';
        $stream = @\stream_socket_client(
            'tcp://' . $http->getAddress(),
            $errno,
            $errstr,
            1.0,
            \STREAM_CLIENT_CONNECT,
        );

        $this->assertIsResource($stream, \sprintf('Failed to connect raw client: [%d] %s', $errno, $errstr));
        $client = new RawClient($stream);
        $this->rawClients[] = $client;

        return $client;
    }

    /**
     * @param Future<mixed> $future
     */
    protected function awaitFuture(Future $future, float $timeout = 5.0): mixed
    {
        $deadline = \hrtime(true) + (int) ($timeout * 1_000_000_000);

        while (!$future->isSettled()) {
            $now = \hrtime(true);

            if ($now >= $deadline) {
                $this->fail('Future was not settled in time');
            }

            $remaining = \min(20_000_000, $deadline - $now);
            $this->loop->runOnce(Duration::fromNanoseconds(\max(1, $remaining)));
        }

        return $future->await();
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    protected function inCoroutine(callable $callback, float $timeout = 5.0): mixed
    {
        return $this->awaitFuture(async($callback), $timeout);
    }

    protected function waitFor(callable $condition, float $timeout = 2.0): void
    {
        $deadline = \hrtime(true) + (int) ($timeout * 1_000_000_000);

        while (!$condition()) {
            $now = \hrtime(true);

            if ($now >= $deadline) {
                $this->fail('Condition was not satisfied in time');
            }

            $remaining = \min(10_000_000, $deadline - $now);
            $this->loop->runOnce(Duration::fromNanoseconds(\max(1, $remaining)));
        }
    }

    protected function drainLoop(float $timeout = 2.0): void
    {
        $deadline = \hrtime(true) + (int) ($timeout * 1_000_000_000);

        while (!$this->loop->isIdle()) {
            $now = \hrtime(true);

            if ($now >= $deadline) {
                $this->fail('Event loop did not become idle in time');
            }

            $remaining = \min(20_000_000, $deadline - $now);
            $this->loop->runOnce(Duration::fromNanoseconds(\max(1, $remaining)));
        }
    }
}
