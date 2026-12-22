<?php

declare(strict_types=1);

namespace Renesans\Http\Tests;

use PHPUnit\Framework\TestCase;
use Renesans\Coroutine\Future;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Http\HttpServer;
use Renesans\Http\HttpServerOptions;
use Renesans\Server\ServerOptions;

use function Renesans\Coroutine\async;

require_once __DIR__ . '/TestResponse.php';
require_once __DIR__ . '/TestHttpClient.php';

abstract class HttpTestCase extends TestCase
{
    protected EventLoop $loop;

    /** @var list<HttpServer> */
    private array $servers = [];

    /** @var list<TestHttpClient> */
    private array $clients = [];

    protected function setUp(): void
    {
        $this->loop = new EventLoop();
        Loop::set($this->loop);
    }

    protected function tearDown(): void
    {
        foreach ($this->clients as $client) {
            $client->close();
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

    protected function createHttpServer(
        ?HttpServerOptions $options = null,
        string $address = '127.0.0.1:0',
        ?ServerOptions $serverOptions = null,
    ): HttpServer {
        $server = new HttpServer($address, $serverOptions, $this->loop, $options);
        $this->servers[] = $server;

        return $server;
    }

    protected function startHttpServer(
        ?HttpServerOptions $options = null,
        string $address = '127.0.0.1:0',
        ?ServerOptions $serverOptions = null,
    ): HttpServer {
        $server = $this->createHttpServer($options, $address, $serverOptions);
        $server->start();

        return $server;
    }

    protected function connect(string $address, float $timeout = 1.0): TestHttpClient
    {
        $errno = 0;
        $errstr = '';
        $stream = @\stream_socket_client(
            'tcp://' . $address,
            $errno,
            $errstr,
            $timeout,
            \STREAM_CLIENT_CONNECT,
        );

        $this->assertIsResource($stream, \sprintf('Failed to connect to %s: [%d] %s', $address, $errno, $errstr));
        $client = new TestHttpClient($stream);
        $this->clients[] = $client;

        return $client;
    }

    /**
     * @param Future<mixed> $future
     */
    protected function awaitFuture(Future $future, float $timeout = 4.0): mixed
    {
        $deadline = \hrtime(true) + (int) ($timeout * 1_000_000_000);

        while (!$future->isSettled()) {
            $now = \hrtime(true);

            if ($now >= $deadline) {
                $this->fail('Future was not settled in time');
            }

            $remaining = \min(20_000_000, $deadline - $now);
            $this->loop->runOnce(\Time\Duration::fromNanoseconds(\max(1, $remaining)));
        }

        return $future->await();
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    protected function inCoroutine(callable $callback, float $timeout = 4.0): mixed
    {
        return $this->awaitFuture(async($callback), $timeout);
    }

    protected function stopServer(HttpServer $server, float $timeout = 1.0): void
    {
        $this->inCoroutine(static function () use ($server, $timeout): void {
            $server->stop($timeout);
        });
    }

    protected function waitFor(callable $condition, float $timeout = 1.0): void
    {
        $deadline = \hrtime(true) + (int) ($timeout * 1_000_000_000);

        while (!$condition()) {
            $now = \hrtime(true);

            if ($now >= $deadline) {
                $this->fail('Condition was not satisfied in time');
            }

            $remaining = \min(10_000_000, $deadline - $now);
            $this->loop->runOnce(\Time\Duration::fromNanoseconds(\max(1, $remaining)));
        }
    }

    /**
     * @return array{TestHttpClient, TestResponse}
     */
    protected function sendRaw(
        HttpServer $server,
        string $rawRequest,
        bool $omitBody = false,
    ): array {
        $client = $this->connect($server->getAddress());
        $client->write($rawRequest);
        $response = $client->readResponse($omitBody);

        return [$client, $response];
    }

    /**
     * @param array<string, string|list<string>> $headers
     */
    protected function httpRequest(
        HttpServer $server,
        string $method,
        string $target,
        array $headers = [],
        string $body = '',
        string $protocol = 'HTTP/1.1',
    ): TestResponse {
        $host = $server->getHost() . ':' . $server->getPort();
        $lines = [$method . ' ' . $target . ' ' . $protocol];
        $hasHost = false;
        $hasContentLength = false;

        foreach ($headers as $name => $value) {
            if (\strtolower((string) $name) === 'host') {
                $hasHost = true;
            }

            if (\strtolower((string) $name) === 'content-length') {
                $hasContentLength = true;
            }

            foreach ((array) $value as $item) {
                $lines[] = $name . ': ' . $item;
            }
        }

        if (!$hasHost && $protocol === 'HTTP/1.1') {
            $lines[] = 'Host: ' . $host;
        }

        if ($body !== '' && !$hasContentLength) {
            $lines[] = 'Content-Length: ' . \strlen($body);
        }

        $raw = \implode("\r\n", $lines) . "\r\n\r\n" . $body;
        $client = $this->connect($server->getAddress());
        $client->write($raw);

        return $client->readResponse(\strtoupper($method) === 'HEAD');
    }

}
