<?php

declare(strict_types=1);

namespace Renesans\WebSocket\Tests;

require_once __DIR__ . '/WebSocketTestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ServerRequestInterface;
use Renesans\WebSocket\Exception\ConnectionClosedException;
use Renesans\WebSocket\Exception\TimeoutException;
use Renesans\WebSocket\Internal\FrameCodec;
use Renesans\WebSocket\Opcode;
use Renesans\WebSocket\WebSocketConnection;
use Renesans\WebSocket\WebSocketOptions;

use function Renesans\Coroutine\delay;

final class ServerClientIntegrationTest extends WebSocketTestCase
{
    #[Test]
    public function echoTextBinaryEmptyAndLargeMessages(): void
    {
        [$http, $ws] = $this->createServer();
        $captured = [];
        $ws->onConnection(static function (WebSocketConnection $connection) use (&$captured): void {
            $captured['request'] = $connection->getRequest();
            $captured['remoteAddress'] = $connection->getRemoteAddress();
            $captured['subprotocol'] = $connection->getSubprotocol();

            while (($message = $connection->receive()) !== null) {
                if ($message->isText()) {
                    $connection->sendText($message->payload);
                } else {
                    $connection->sendBinary($message->payload);
                }
            }
        });
        $http->start();

        $this->inCoroutine(function () use ($http): void {
            $client = $this->connectWebSocket($http, path: '/echo?x=1');
            $this->assertStringContainsString('127.0.0.1', (string) $client->getRemoteAddress());
            $this->assertNull($client->getRequest());
            $this->assertNull($client->getSubprotocol());

            $client->sendText('hello');
            $response = $client->receive(1.0);
            $this->assertNotNull($response);
            $this->assertTrue($response->isText());
            $this->assertSame('hello', $response->payload);

            $binary = "\x00\x01\xFF\xFEbinary";
            $client->sendBinary($binary);
            $response = $client->receive(1.0);
            $this->assertNotNull($response);
            $this->assertTrue($response->isBinary());
            $this->assertSame($binary, $response->payload);

            $client->sendText('');
            $response = $client->receive(1.0);
            $this->assertNotNull($response);
            $this->assertSame('', $response->payload);

            $client->sendBinary('');
            $response = $client->receive(1.0);
            $this->assertNotNull($response);
            $this->assertTrue($response->isBinary());
            $this->assertSame('', $response->payload);

            $largeText = \str_repeat('Large message payload. ', 10_000);
            $this->assertGreaterThan(200_000, \strlen($largeText));
            $client->sendText($largeText);
            $response = $client->receive(2.0);
            $this->assertNotNull($response);
            $this->assertTrue($response->isText());
            $this->assertSame($largeText, $response->payload);

            $largeBinary = \str_repeat("\x00\xFF\xAA\x55", 50_000);
            $client->sendBinary($largeBinary);
            $response = $client->receive(2.0);
            $this->assertNotNull($response);
            $this->assertTrue($response->isBinary());
            $this->assertSame($largeBinary, $response->payload);

            $client->close(1000, 'done');
        });

        $this->assertInstanceOf(ServerRequestInterface::class, $captured['request']);
        $this->assertSame('/echo', $captured['request']->getUri()->getPath());
        $this->assertSame('x=1', $captured['request']->getUri()->getQuery());
        $this->assertNotNull($captured['remoteAddress']);
        $this->assertNull($captured['subprotocol']);
    }

    #[Test]
    public function echoesMessageLargerThanOneMebibyteWithDefaultOptions(): void
    {
        [$http] = $this->startEchoServer();

        $this->inCoroutine(function () use ($http): void {
            $client = $this->connectWebSocket($http);
            $payload = \str_repeat('Large payload with fragmentation. ', 40_000);
            $this->assertGreaterThan(1_048_576, \strlen($payload));

            $client->sendText($payload);
            $response = $client->receive(3.0);
            $this->assertNotNull($response);
            $this->assertTrue($response->isText());
            $this->assertSame($payload, $response->payload);

            $binary = \str_repeat("\x00\xFF\xAA\x55", 300_000);
            $client->sendBinary($binary);
            $response = $client->receive(3.0);
            $this->assertNotNull($response);
            $this->assertTrue($response->isBinary());
            $this->assertSame($binary, $response->payload);
            $client->close();
        });
    }

    #[Test]
    public function negotiatesSubprotocolAndFallsBackToNullWhenNoMatch(): void
    {
        [$http, $ws] = $this->createServer(new WebSocketOptions(subprotocols: ['chat', 'v2']));
        $serverProtocols = [];
        $ws->onConnection(static function (WebSocketConnection $connection) use (&$serverProtocols): void {
            $serverProtocols[] = $connection->getSubprotocol();

            while (($message = $connection->receive()) !== null) {
                $connection->sendText($message->payload);
            }
        });
        $http->start();

        $this->inCoroutine(function () use ($http): void {
            $client = $this->connectWebSocket($http, options: new WebSocketOptions(subprotocols: ['v2', 'other']));
            $this->assertSame('v2', $client->getSubprotocol());
            $client->sendText('ping');
            $this->assertSame('ping', $client->receive(1.0)?->payload);
            $client->close();

            $client2 = $this->connectWebSocket($http, options: new WebSocketOptions(subprotocols: ['unknown']));
            $this->assertNull($client2->getSubprotocol());
            $client2->sendText('second');
            $this->assertSame('second', $client2->receive(1.0)?->payload);
            $client2->close();

            $client3 = $this->connectWebSocket($http, path: '/ws');
            $this->assertNull($client3->getSubprotocol());
            $client3->close();
        });

        $this->waitFor(static function () use (&$serverProtocols): bool {
            return \count($serverProtocols) >= 3;
        });
        $this->assertSame(['v2', null, null], $serverProtocols);
    }

    #[Test]
    public function serverAutoPongsPingFromRawClient(): void
    {
        [$http] = $this->startEchoServer();

        $this->inCoroutine(function () use ($http): void {
            $raw = $this->connectRaw($http);
            $raw->sendHandshake($http->getAddress());
            $response = $raw->readHttpResponse(false);
            $this->assertSame(101, $response['status']);

            $raw->writeFrame(Opcode::Ping, 'abc', true, true);
            $pong = $raw->readFrame();
            $this->assertSame(Opcode::Pong, $pong->opcode);
            $this->assertSame('abc', $pong->payload);

            $raw->writeFrame(Opcode::Text, 'ok', true, true);
            $echo = $raw->readFrame();
            $this->assertSame(Opcode::Text, $echo->opcode);
            $this->assertSame('ok', $echo->payload);

            $raw->writeFrame(Opcode::Close, \pack('n', 1000), true, true);
            $close = $raw->readFrame();
            $this->assertSame(Opcode::Close, $close->opcode);
            $this->assertSame(1000, self::closeCode($close->payload));
        });
    }

    #[Test]
    public function serverReceiveTimeoutThrowsWebSocketTimeoutAndKeepsConnection(): void
    {
        [$http, $ws] = $this->createServer();
        $timedOut = false;
        $ws->onConnection(static function (WebSocketConnection $connection) use (&$timedOut): void {
            try {
                $connection->receive(0.05);
            } catch (TimeoutException) {
                $timedOut = true;
            }

            while (($message = $connection->receive()) !== null) {
                $connection->sendText($message->payload);
            }
        });
        $http->start();

        $this->inCoroutine(function () use ($http): void {
            $client = $this->connectWebSocket($http);
            delay(0.12);
            $client->sendText('after-timeout');
            $response = $client->receive(1.0);
            $this->assertNotNull($response);
            $this->assertSame('after-timeout', $response->payload);
            $client->close();
        });

        $this->assertTrue($timedOut);
    }

    #[Test]
    public function rawClientReceivesFragmentedMessageWithInterleavedPing(): void
    {
        [$http] = $this->startEchoServer();

        $this->inCoroutine(function () use ($http): void {
            $raw = $this->connectRaw($http);
            $raw->sendHandshake($http->getAddress());
            $this->assertSame(101, $raw->readHttpResponse(false)['status']);

            $raw->writeFrame(Opcode::Text, 'Hel', false, true);
            $raw->writeFrame(Opcode::Ping, 'between', true, true);
            $raw->writeFrame(Opcode::Continuation, 'lo', true, true);

            $pong = $raw->readFrame();
            $this->assertSame(Opcode::Pong, $pong->opcode);
            $this->assertSame('between', $pong->payload);

            $echo = $raw->readFrame();
            $this->assertSame(Opcode::Text, $echo->opcode);
            $this->assertSame('Hello', $echo->payload);

            $raw->writeFrame(Opcode::Close, \pack('n', 1000), true, true);
            $close = $raw->readFrame();
            $this->assertSame(Opcode::Close, $close->opcode);
        });
    }

    #[Test]
    public function initialBufferedDataAfterHandshakeIsNotLost(): void
    {
        [$http] = $this->startEchoServer();

        $this->inCoroutine(function () use ($http): void {
            $raw = $this->connectRaw($http);
            $key = \base64_encode(\random_bytes(16));
            $request = "GET /ws HTTP/1.1\r\n"
                . 'Host: ' . $http->getAddress() . "\r\n"
                . "Upgrade: websocket\r\n"
                . "Connection: Upgrade\r\n"
                . 'Sec-WebSocket-Key: ' . $key . "\r\n"
                . "Sec-WebSocket-Version: 13\r\n\r\n"
                . FrameCodec::encode(Opcode::Text, 'early', true, true);
            $raw->write($request);

            $response = $raw->readHttpResponse(false);
            $this->assertSame(101, $response['status']);

            $echo = $raw->readFrame();
            $this->assertSame(Opcode::Text, $echo->opcode);
            $this->assertSame('early', $echo->payload);

            $raw->writeFrame(Opcode::Close, \pack('n', 1000), true, true);
            $this->assertSame(Opcode::Close, $raw->readFrame()->opcode);
        });
    }

    #[Test]
    public function rawCloseHandshakeEchoesStatusAndReason(): void
    {
        [$http] = $this->startEchoServer();

        $this->inCoroutine(function () use ($http): void {
            $raw = $this->connectRaw($http);
            $raw->sendHandshake($http->getAddress());
            $this->assertSame(101, $raw->readHttpResponse(false)['status']);

            $payload = \pack('n', 1000) . 'bye';
            $raw->writeFrame(Opcode::Close, $payload, true, true);
            $close = $raw->readFrame();
            $this->assertSame(Opcode::Close, $close->opcode);
            $this->assertSame($payload, $close->payload);
            $this->assertSame('', $raw->readEof());
        });
    }

    #[Test]
    public function rawInvalidCloseCodeAndReasonProduceProtocolClose(): void
    {
        [$http] = $this->startEchoServer();

        $this->inCoroutine(function () use ($http): void {
            foreach ([
                [\pack('n', 1005), 1002],
                [\pack('n', 1006), 1002],
                [\pack('n', 999), 1002],
                [\pack('n', 1000) . "\xFF", 1007],
            ] as [$payload, $expectedCode]) {
                $raw = $this->connectRaw($http);
                $raw->sendHandshake($http->getAddress());
                $this->assertSame(101, $raw->readHttpResponse(false)['status']);

                $raw->writeFrame(Opcode::Close, $payload, true, true);
                $close = $raw->readFrame();
                $this->assertSame(Opcode::Close, $close->opcode);
                $this->assertSame($expectedCode, self::closeCode($close->payload));
                $raw->close();
            }
        });
    }

    #[Test]
    public function clientCloseIsIdempotentAndValidatesArguments(): void
    {
        [$http] = $this->startEchoServer();

        $this->inCoroutine(function () use ($http): void {
            $client = $this->connectWebSocket($http);
            $this->assertThrows(\InvalidArgumentException::class, static fn () => $client->close(1005));
            $this->assertThrows(\InvalidArgumentException::class, static fn () => $client->close(1000, \str_repeat('a', 124)));
            $this->assertThrows(\InvalidArgumentException::class, static fn () => $client->close(1000, "\xFF"));
            $this->assertFalse($client->isClosed());

            $client->sendText('still-open');
            $this->assertSame('still-open', $client->receive(1.0)?->payload);

            $client->close(1000, 'bye');
            $client->close();
            $client->close(1001, 'second');
            $this->assertTrue($client->isClosed());
            $this->assertThrows(ConnectionClosedException::class, static fn () => $client->sendText('x'));
            $this->assertThrows(ConnectionClosedException::class, static fn () => $client->ping('p'));
        });
    }

    #[Test]
    public function unmaskedClientFrameIsRejectedWithClose1002(): void
    {
        [$http] = $this->startEchoServer();

        $this->inCoroutine(function () use ($http): void {
            $raw = $this->connectRaw($http);
            $raw->sendHandshake($http->getAddress());
            $this->assertSame(101, $raw->readHttpResponse(false)['status']);

            $raw->writeFrame(Opcode::Text, 'unmasked', true, false);
            $close = $raw->readFrame();
            $this->assertSame(Opcode::Close, $close->opcode);
            $this->assertSame(1002, self::closeCode($close->payload));
            $this->assertSame('', $raw->readEof());
        });
    }

    #[Test]
    public function oversizedFrameAndMessageCloseWith1009(): void
    {
        [$http] = $this->startEchoServer(new WebSocketOptions(maxFrameBytes: 64));

        $this->inCoroutine(function () use ($http): void {
            $raw = $this->connectRaw($http);
            $raw->sendHandshake($http->getAddress());
            $this->assertSame(101, $raw->readHttpResponse(false)['status']);
            $raw->writeFrame(Opcode::Binary, \str_repeat('a', 65), true, true);
            $close = $raw->readFrame();
            $this->assertSame(Opcode::Close, $close->opcode);
            $this->assertSame(1009, self::closeCode($close->payload));
        });

        [$http2] = $this->startEchoServer(new WebSocketOptions(maxFrameBytes: 1024, maxMessageBytes: 5));

        $this->inCoroutine(function () use ($http2): void {
            $raw = $this->connectRaw($http2);
            $raw->sendHandshake($http2->getAddress());
            $this->assertSame(101, $raw->readHttpResponse(false)['status']);
            $raw->writeFrame(Opcode::Text, 'abc', false, true);
            $raw->writeFrame(Opcode::Continuation, 'def', true, true);
            $close = $raw->readFrame();
            $this->assertSame(Opcode::Close, $close->opcode);
            $this->assertSame(1009, self::closeCode($close->payload));
        });
    }

    #[Test]
    public function clientAndServerPingPongPayloadLimits(): void
    {
        [$http] = $this->startEchoServer();

        $this->inCoroutine(function () use ($http): void {
            $client = $this->connectWebSocket($http);
            $this->assertThrows(\InvalidArgumentException::class, static fn () => $client->ping(\str_repeat('a', 126)));
            $this->assertThrows(\InvalidArgumentException::class, static fn () => $client->pong(\str_repeat('a', 126)));
            $client->ping('client-ping');
            $client->pong('client-pong');
            $client->sendText('after-controls');
            $this->assertSame('after-controls', $client->receive(1.0)?->payload);
            $client->close();
        });
    }

    #[Test]
    public function multipleConnectionHandlersRunSequentially(): void
    {
        [$http, $ws] = $this->createServer();
        $order = [];
        $ws->onConnection(static function (WebSocketConnection $connection) use (&$order): void {
            $message = $connection->receive(1.0);
            $order[] = 'first:' . ($message->payload ?? 'null');
        });
        $ws->onConnection(static function (WebSocketConnection $connection) use (&$order): void {
            $message = $connection->receive(1.0);
            $order[] = 'second:' . ($message->payload ?? 'null');
        });
        $http->start();

        $this->inCoroutine(function () use ($http): void {
            $client = $this->connectWebSocket($http);
            $client->sendText('one');
            delay(0.02);
            $client->sendText('two');
            delay(0.02);
            $client->close();
        });

        $this->waitFor(static function () use (&$order): bool {
            return \count($order) === 2;
        });
        $this->assertSame(['first:one', 'second:two'], $order);
    }

    #[Test]
    public function serverHandlerExceptionClosesWithInternalErrorCode(): void
    {
        [$http, $ws] = $this->createServer();
        $ws->onConnection(static function (WebSocketConnection $connection): void {
            $message = $connection->receive(1.0);

            if ($message !== null) {
                throw new \RuntimeException('handler failure');
            }
        });
        $http->start();

        $this->inCoroutine(function () use ($http): void {
            $raw = $this->connectRaw($http);
            $raw->sendHandshake($http->getAddress());
            $this->assertSame(101, $raw->readHttpResponse(false)['status']);
            $raw->writeFrame(Opcode::Text, 'trigger', true, true);
            $close = $raw->readFrame();
            $this->assertSame(Opcode::Close, $close->opcode);
            $this->assertSame(1011, self::closeCode($close->payload));
        });

        $http->stop(0.0);
        $this->drainLoop();
        $this->assertSame(0, $http->getConnectionCount());
    }

    #[Test]
    public function serverHandlerExceptionClosesConnectionWithoutBreakingLoop(): void
    {
        [$http, $ws] = $this->createServer();
        $ws->onConnection(static function (WebSocketConnection $connection): void {
            $message = $connection->receive(1.0);

            if ($message !== null) {
                throw new \RuntimeException('handler failure');
            }
        });
        $http->start();

        $this->inCoroutine(function () use ($http): void {
            $client = $this->connectWebSocket($http);
            $client->sendText('trigger');
            delay(0.02);
            $this->assertNull($client->receive(1.0));
            $this->assertTrue($client->isClosed());
        });

        $http->stop(0.0);
        $this->drainLoop();
        $this->assertSame(0, $http->getConnectionCount());
        $this->assertTrue($this->loop->isIdle());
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
