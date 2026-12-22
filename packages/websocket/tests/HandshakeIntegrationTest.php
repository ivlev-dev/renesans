<?php

declare(strict_types=1);

namespace Renesans\WebSocket\Tests;

require_once __DIR__ . '/WebSocketTestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\Http\Message\Response;
use Renesans\Http\UpgradeContext;
use Renesans\WebSocket\Exception\HandshakeException;
use Renesans\WebSocket\Internal\Handshake;
use Renesans\WebSocket\Opcode;
use Renesans\WebSocket\WebSocketClient;
use Renesans\WebSocket\WebSocketConnection;
use Renesans\WebSocket\WebSocketOptions;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\await;
use function Renesans\Coroutine\awaitReadable;

final class HandshakeIntegrationTest extends WebSocketTestCase
{
    #[Test]
    public function validRawHandshakeReturnsExpected101Headers(): void
    {
        [$http, $ws] = $this->createServer();
        $ws->onConnection(static function (WebSocketConnection $connection): void {
            while ($connection->receive() !== null) {
            }
        });
        $http->start();

        $this->inCoroutine(function () use ($http): void {
            $raw = $this->connectRaw($http);
            $raw->sendHandshake(
                $http->getAddress(),
                '/ws',
                'dGhlIHNhbXBsZSBub25jZQ==',
                ['X-Custom' => 'value'],
            );
            $response = $raw->readHttpResponse(false);

            $this->assertSame(101, $response['status']);
            $this->assertSame('1.1', $response['version']);
            $this->assertSame(['websocket'], $response['headers']['upgrade'] ?? null);
            $this->assertSame(['Upgrade'], $response['headers']['connection'] ?? null);
            $this->assertSame(['s3pPLMBiTxaQ9kYGzzhZRbK+xOo='], $response['headers']['sec-websocket-accept'] ?? null);
            $this->assertArrayNotHasKey('content-length', $response['headers']);
            $raw->close();
        });
    }

    #[Test]
    public function serverSelectsSubprotocolAndOmitsHeaderWhenNoMatch(): void
    {
        [$http, $ws] = $this->createServer(new WebSocketOptions(subprotocols: ['chat', 'v2']));
        $ws->onConnection(static function (WebSocketConnection $connection): void {
            while ($connection->receive() !== null) {
            }
        });
        $http->start();

        $this->inCoroutine(function () use ($http): void {
            $raw = $this->connectRaw($http);
            $raw->sendHandshake(
                $http->getAddress(),
                '/ws',
                null,
                ['Sec-WebSocket-Protocol' => 'unknown, chat, v2'],
            );
            $response = $raw->readHttpResponse(false);
            $this->assertSame(101, $response['status']);
            $this->assertSame(['chat'], $response['headers']['sec-websocket-protocol'] ?? null);
            $raw->close();

            $raw2 = $this->connectRaw($http);
            $raw2->sendHandshake(
                $http->getAddress(),
                '/ws',
                null,
                ['Sec-WebSocket-Protocol' => 'another'],
            );
            $response2 = $raw2->readHttpResponse(false);
            $this->assertSame(101, $response2['status']);
            $this->assertArrayNotHasKey('sec-websocket-protocol', $response2['headers']);
            $raw2->close();
        });
    }

    #[Test]
    public function invalidHandshakesReturnAppropriateHttpErrors(): void
    {
        [$http, $ws] = $this->createServer();
        $ws->onConnection(static function (WebSocketConnection $connection): void {
            while ($connection->receive() !== null) {
            }
        });
        $http->start();

        $validKey = \base64_encode(\random_bytes(16));
        $cases = [
            'method' => [
                "POST /ws HTTP/1.1\r\nHost: h\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
                    . "Sec-WebSocket-Key: $validKey\r\nSec-WebSocket-Version: 13\r\n\r\n",
                405,
                'allow',
                'GET',
            ],
            'http10' => [
                "GET /ws HTTP/1.0\r\nHost: h\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
                    . "Sec-WebSocket-Key: $validKey\r\nSec-WebSocket-Version: 13\r\n\r\n",
                400,
                null,
                null,
            ],
            'missing-version' => [
                "GET /ws HTTP/1.1\r\nHost: h\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
                    . "Sec-WebSocket-Key: $validKey\r\n\r\n",
                426,
                'sec-websocket-version',
                '13',
            ],
            'wrong-version' => [
                "GET /ws HTTP/1.1\r\nHost: h\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
                    . "Sec-WebSocket-Key: $validKey\r\nSec-WebSocket-Version: 12\r\n\r\n",
                426,
                'sec-websocket-version',
                '13',
            ],
            'missing-key' => [
                "GET /ws HTTP/1.1\r\nHost: h\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
                    . "Sec-WebSocket-Version: 13\r\n\r\n",
                400,
                null,
                null,
            ],
            'invalid-key' => [
                "GET /ws HTTP/1.1\r\nHost: h\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
                    . "Sec-WebSocket-Key: abc\r\nSec-WebSocket-Version: 13\r\n\r\n",
                400,
                null,
                null,
            ],
            'short-key' => [
                "GET /ws HTTP/1.1\r\nHost: h\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
                    . 'Sec-WebSocket-Key: ' . \base64_encode(\random_bytes(15)) . "\r\nSec-WebSocket-Version: 13\r\n\r\n",
                400,
                null,
                null,
            ],
        ];

        $this->inCoroutine(function () use ($http, $cases): void {
            foreach ($cases as $name => [$request, $expectedStatus, $headerName, $headerValue]) {
                $raw = $this->connectRaw($http);
                $raw->write($request);
                $response = $raw->readHttpResponse(true);

                $this->assertSame($expectedStatus, $response['status'], 'Case: ' . $name);

                if ($headerName !== null) {
                    $this->assertSame([$headerValue], $response['headers'][$headerName] ?? null, 'Case: ' . $name);
                }

                $raw->close();
            }
        });
    }

    #[Test]
    public function missingUpgradeOrConnectionHeaderFallsBackToNormalHttpHandler(): void
    {
        $http = $this->createHttpServer();
        $http->setHandler(static fn () => new Response(
            426,
            ['Upgrade' => 'websocket', 'Content-Type' => 'text/plain'],
            'normal-http',
        ));
        $http->start();

        $key = \base64_encode(\random_bytes(16));
        $requests = [
            "GET /ws HTTP/1.1\r\nHost: h\r\nConnection: Upgrade\r\nSec-WebSocket-Key: $key\r\nSec-WebSocket-Version: 13\r\n\r\n",
            "GET /ws HTTP/1.1\r\nHost: h\r\nUpgrade: websocket\r\nSec-WebSocket-Key: $key\r\nSec-WebSocket-Version: 13\r\n\r\n",
            "GET /ws HTTP/1.1\r\nHost: h\r\n\r\n",
        ];

        $this->inCoroutine(function () use ($http, $requests): void {
            foreach ($requests as $request) {
                $raw = $this->connectRaw($http);
                $raw->write($request);
                $response = $raw->readHttpResponse(true);
                $this->assertSame(426, $response['status']);
                $this->assertSame('normal-http', $response['body']);
                $raw->close();
            }
        });
    }

    #[Test]
    public function serverWithoutConnectionHandlersCompletesHandshakeThenCloses(): void
    {
        [$http] = $this->createServer();
        $http->start();

        $this->inCoroutine(function () use ($http): void {
            $raw = $this->connectRaw($http);
            $raw->sendHandshake($http->getAddress());
            $response = $raw->readHttpResponse(false);
            $this->assertSame(101, $response['status']);

            $close = $raw->readFrame();
            $this->assertSame(Opcode::Close, $close->opcode);
            $this->assertSame(1000, self::closeCode($close->payload));
            $this->assertSame('', $raw->readEof());
        });
    }

    #[Test]
    public function clientSendsCustomHeadersAndNegotiatesSubprotocol(): void
    {
        [$http, $ws] = $this->createServer(new WebSocketOptions(subprotocols: ['chat']));
        $captured = [];
        $ws->onConnection(static function (WebSocketConnection $connection) use (&$captured): void {
            $request = $connection->getRequest();
            $captured['auth'] = $request?->getHeaderLine('Authorization');
            $captured['multi'] = $request?->getHeader('X-Multi');
            $captured['protocol'] = $connection->getSubprotocol();

            while (($message = $connection->receive()) !== null) {
                $connection->sendText($message->payload);
            }
        });
        $http->start();

        $this->inCoroutine(function () use ($http): void {
            $client = $this->connectWebSocket(
                $http,
                ['Authorization' => 'Bearer token', 'X-Multi' => ['a', 'b']],
                new WebSocketOptions(subprotocols: ['chat']),
                path: '/chat?room=1',
            );
            $this->assertSame('chat', $client->getSubprotocol());
            $client->sendText('hello');
            $this->assertSame('hello', $client->receive(1.0)?->payload);
            $client->close();
        });

        $this->waitFor(static function () use (&$captured): bool {
            return isset($captured['protocol']);
        });
        $this->assertSame('Bearer token', $captured['auth']);
        $this->assertSame(['a', 'b'], $captured['multi']);
        $this->assertSame('chat', $captured['protocol']);
    }

    #[Test]
    public function clientHandshakeRejectsInvalidUrlsAndHeaders(): void
    {
        $cases = [
            ['wss://127.0.0.1:1/ws', [], 'TLS'],
            ['http://127.0.0.1:1/ws', [], 'scheme'],
            ['not-a-url', [], 'Invalid'],
        ];

        foreach ($cases as [$url, $headers, $messagePart]) {
            $error = $this->assertThrows(HandshakeException::class, function () use ($url, $headers): void {
                $this->inCoroutine(static fn () => WebSocketClient::connect($url, $headers, null, 0.5));
            });
            $this->assertStringContainsString($messagePart, $error->getMessage());
        }

        $error = $this->assertThrows(HandshakeException::class, function (): void {
            $this->inCoroutine(static fn () => WebSocketClient::connect(
                'ws://127.0.0.1:1/ws',
                ['X-Bad' => "a\r\nInjected: 1"],
                null,
                0.5,
            ));
        });
        $this->assertStringContainsString('header', \strtolower($error->getMessage()));
    }

    #[Test]
    public function clientHandshakeFailsOnNon101Response(): void
    {
        $http = $this->createHttpServer();
        $http->setHandler(static fn () => new Response(200, ['Content-Type' => 'text/plain'], 'not websocket'));
        $http->start();

        $error = $this->assertThrows(HandshakeException::class, function () use ($http): void {
            $this->inCoroutine(fn () => WebSocketClient::connect('ws://' . $http->getAddress() . '/ws', [], null, 1.0));
        });
        $this->assertStringContainsString('200', $error->getMessage());
    }

    #[Test]
    public function clientHandshakeRejectsWrongAcceptAndUnrequestedSubprotocol(): void
    {
        [$http] = $this->createServer();
        $http->onUpgrade('websocket', static function (UpgradeContext $context): void {
            $context->accept(new Response(101, [
                'Upgrade' => 'websocket',
                'Connection' => 'Upgrade',
                'Sec-WebSocket-Accept' => 'wrong-accept',
            ]));
        });
        $http->start();

        $this->assertThrows(HandshakeException::class, function () use ($http): void {
            $this->inCoroutine(fn () => WebSocketClient::connect('ws://' . $http->getAddress() . '/ws', [], null, 1.0));
        });

        [$http2] = $this->createServer();
        $http2->onUpgrade('websocket', static function (UpgradeContext $context): void {
            $key = \trim($context->getRequest()->getHeaderLine('Sec-WebSocket-Key'));
            $context->accept(new Response(101, [
                'Upgrade' => 'websocket',
                'Connection' => 'Upgrade',
                'Sec-WebSocket-Accept' => Handshake::acceptKey($key),
                'Sec-WebSocket-Protocol' => 'evil',
            ]));
        });
        $http2->start();

        $this->assertThrows(HandshakeException::class, function () use ($http2): void {
            $this->inCoroutine(fn () => WebSocketClient::connect(
                'ws://' . $http2->getAddress() . '/ws',
                [],
                new WebSocketOptions(subprotocols: ['chat']),
                1.0,
            ));
        });
    }

    #[Test]
    public function clientConnectFailsQuicklyOnRefusedPort(): void
    {
        $temp = @\stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $this->assertIsResource($temp);
        $name = \stream_socket_get_name($temp, false);
        @\fclose($temp);
        $port = (int) \substr((string) $name, \strrpos((string) $name, ':') + 1);

        $started = \hrtime(true);
        $this->assertThrows(HandshakeException::class, function () use ($port): void {
            $this->inCoroutine(static fn () => WebSocketClient::connect('ws://127.0.0.1:' . $port . '/ws', [], null, 0.5));
        });
        $elapsed = (\hrtime(true) - $started) / 1_000_000_000;
        $this->assertLessThan(0.8, $elapsed);
    }

    #[Test]
    public function clientHandshakeTimesOutWhenServerDoesNotRespond(): void
    {
        $server = @\stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $this->assertIsResource($server);
        \stream_set_blocking($server, false);
        $address = (string) \stream_socket_get_name($server, false);

        try {
            $this->inCoroutine(function () use ($server, $address): void {
                $held = null;
                $acceptTask = async(function () use ($server, &$held): void {
                    awaitReadable($server);
                    $held = @\stream_socket_accept($server, 0.0);
                });

                $started = \hrtime(true);
                $error = $this->assertThrows(HandshakeException::class, function () use ($address): void {
                    $this->inCoroutine(static fn () => WebSocketClient::connect('ws://' . $address . '/ws', [], null, 0.15));
                });
                $elapsed = (\hrtime(true) - $started) / 1_000_000_000;

                $this->assertStringContainsString('timed out', \strtolower($error->getMessage()));
                $this->assertLessThan(0.7, $elapsed);

                if (\is_resource($held)) {
                    @\fclose($held);
                }

                await($acceptTask);
            });
        } finally {
            @\fclose($server);
        }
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

    private static function closeCode(string $payload): int
    {
        $unpacked = \unpack('ncode', \substr($payload, 0, 2));
        self::assertIsArray($unpacked);

        return $unpacked['code'];
    }
}
