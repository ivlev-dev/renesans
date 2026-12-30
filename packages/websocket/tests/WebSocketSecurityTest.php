<?php

declare(strict_types=1);

namespace Renesans\WebSocket\Tests;

require_once __DIR__ . '/WebSocketTestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Http\Message\Response;
use Renesans\WebSocket\Exception\HandshakeException;
use Renesans\WebSocket\WebSocketConnection;
use Renesans\WebSocket\WebSocketOptions;

final class WebSocketSecurityTest extends WebSocketTestCase
{
    #[Test]
    public function rejectsCrossOriginHandshakeAndAllowsSameOriginOrNoOrigin(): void
    {
        [$http, $ws] = $this->createServer();
        $ws->onConnection(static function (WebSocketConnection $connection): void {
            while ($connection->receive() !== null) {
            }
        });
        $http->start();
        $address = $http->getAddress();

        $this->inCoroutine(function () use ($http, $address): void {
            $raw = $this->connectRaw($http);
            $raw->sendHandshake($address, '/ws', null, ['Origin' => 'http://evil.example']);
            $rejected = $raw->readHttpResponse(true);
            $this->assertSame(403, $rejected['status']);
            $this->assertSame('close', strtolower(implode(',', $rejected['headers']['connection'] ?? [])));
            $raw->close();

            $raw = $this->connectRaw($http);
            $raw->sendHandshake($address, '/ws', null, ['Origin' => 'http://' . $address]);
            $this->assertSame(101, $raw->readHttpResponse(false)['status']);
            $raw->close();

            foreach (['https://' . $address, 'wss://' . $address, 'ws://' . $address] as $origin) {
                $raw = $this->connectRaw($http);
                $raw->sendHandshake($address, '/ws', null, ['Origin' => $origin]);
                $this->assertSame(403, $raw->readHttpResponse(true)['status'], 'Origin: ' . $origin);
                $raw->close();
            }

            $raw = $this->connectRaw($http);
            $raw->sendHandshake($address);
            $this->assertSame(101, $raw->readHttpResponse(false)['status']);
            $raw->close();
        });
    }

    #[Test]
    public function enforcesConfiguredOriginAllowlist(): void
    {
        [$http, $ws] = $this->createServer(new WebSocketOptions(
            allowedOrigins: ['https://app.example.com', 'https://admin.example.com:8443'],
        ));
        $ws->onConnection(static function (WebSocketConnection $connection): void {
            while ($connection->receive() !== null) {
            }
        });
        $http->start();
        $address = $http->getAddress();

        $this->inCoroutine(function () use ($http, $address): void {
            foreach ([
                ['https://app.example.com', 101],
                ['https://app.example.com:443', 101],
                ['https://admin.example.com:8443', 101],
                ['http://app.example.com', 403],
                ['https://app.example.com:8443', 403],
                ['https://evil.example', 403],
                ['null', 403],
            ] as [$origin, $expectedStatus]) {
                $raw = $this->connectRaw($http);
                $raw->sendHandshake($address, '/ws', null, ['Origin' => $origin]);
                $response = $raw->readHttpResponse(true);
                $this->assertSame($expectedStatus, $response['status'], 'Origin: ' . $origin);
                $raw->close();
            }
        });
    }

    #[Test]
    public function rejectsNullAndMalformedOriginsByDefault(): void
    {
        [$http, $ws] = $this->createServer();
        $ws->onConnection(static function (WebSocketConnection $connection): void {
            while ($connection->receive() !== null) {
            }
        });
        $http->start();
        $address = $http->getAddress();

        $this->inCoroutine(function () use ($http, $address): void {
            foreach (['null', 'not-an-origin', 'http://evil.example/path'] as $origin) {
                $raw = $this->connectRaw($http);
                $raw->sendHandshake($address, '/ws', null, ['Origin' => $origin]);
                $this->assertSame(403, $raw->readHttpResponse(true)['status'], 'Origin: ' . $origin);
                $raw->close();
            }
        });
    }

    #[Test]
    public function preUpgradeHookCanRejectBeforeUpgradeAndAllowsAuthorized(): void
    {
        [$http, $ws] = $this->createServer();
        $connected = 0;
        $ws->onHandshake(static function ($request): ?Response {
            if ($request->getHeaderLine('Authorization') !== 'Bearer good-token') {
                return new Response(401, ['Content-Type' => 'text/plain'], 'Unauthorized');
            }

            return null;
        });
        $ws->onConnection(static function (WebSocketConnection $connection) use (&$connected): void {
            $connected++;
            while ($connection->receive() !== null) {
            }
        });
        $http->start();
        $address = $http->getAddress();

        $this->inCoroutine(function () use ($http, $address): void {
            $raw = $this->connectRaw($http);
            $raw->sendHandshake($address);
            $rejected = $raw->readHttpResponse(true);
            $this->assertSame(401, $rejected['status']);
            $this->assertSame('Unauthorized', $rejected['body']);
            $this->assertSame('close', strtolower(implode(',', $rejected['headers']['connection'] ?? [])));
            $raw->close();

            $authorized = $this->connectRaw($http);
            $authorized->sendHandshake($address, '/ws', null, ['Authorization' => 'Bearer good-token']);
            $this->assertSame(101, $authorized->readHttpResponse(false)['status']);
            $authorized->close();
        });

        $this->waitFor(static function () use (&$connected): bool {
            return $connected === 1;
        });
    }

    #[Test]
    public function clientReceivesHandshakeExceptionWhenOriginRejected(): void
    {
        [$http, $ws] = $this->createServer();
        $ws->onConnection(static function (WebSocketConnection $connection): void {
            while ($connection->receive() !== null) {
            }
        });
        $http->start();

        $error = $this->assertThrows(HandshakeException::class, function () use ($http): void {
            $this->inCoroutine(fn () => $this->connectWebSocket(
                $http,
                ['Origin' => 'https://evil.example'],
            ));
        });
        $this->assertStringContainsString('403', $error->getMessage());
    }

    /**
     * @template T of \Throwable
     * @param class-string<T> $exceptionClass
     * @return T
     */
    private function assertThrows(string $exceptionClass, callable $callback): \Throwable
    {
        try {
            $callback();
        } catch (\Throwable $error) {
            $this->assertInstanceOf($exceptionClass, $error);

            return $error;
        }

        $this->fail('Expected ' . $exceptionClass);
    }
}
