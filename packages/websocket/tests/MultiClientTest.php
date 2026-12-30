<?php

declare(strict_types=1);

namespace Renesans\WebSocket\Tests;

require_once __DIR__ . '/WebSocketTestCase.php';

use PHPUnit\Framework\Attributes\Test;
use Renesans\WebSocket\Exception\TimeoutException;
use Renesans\WebSocket\Hub\HubOptions;
use Renesans\WebSocket\Hub\RoomManager;
use Renesans\WebSocket\Tests\Support\HubConnectionFixture;
use Renesans\WebSocket\WebSocketClient;
use Renesans\WebSocket\WebSocketConnection;
use Renesans\WebSocket\WebSocketOptions;
use Renesans\WebSocket\Tests\Support\ScriptedTransport;

use function Renesans\Coroutine\async;
use function Renesans\Coroutine\await;
use function Renesans\Coroutine\delay;

final class MultiClientTest extends WebSocketTestCase
{
    #[Test]
    public function multipleClientsEchoConcurrently(): void
    {
        [$http] = $this->startEchoServer();

        $this->inCoroutine(function () use ($http): void {
            $futures = [];

            for ($i = 0; $i < 8; $i++) {
                $futures[] = async(function () use ($http, $i): void {
                    $client = WebSocketClient::connect('ws://' . $http->getAddress() . '/ws', [], null, 2.0);

                    try {
                        for ($j = 0; $j < 5; $j++) {
                            $text = "client-$i-message-$j";
                            $client->sendText($text);
                            $reply = $client->receive(2.0);

                            if ($reply === null || !$reply->isText() || $reply->payload !== $text) {
                                throw new \RuntimeException('Text echo mismatch for client ' . $i);
                            }

                            $binary = \pack('nn', $i, $j) . \random_bytes(16);
                            $client->sendBinary($binary);
                            $reply = $client->receive(2.0);

                            if ($reply === null || !$reply->isBinary() || $reply->payload !== $binary) {
                                throw new \RuntimeException('Binary echo mismatch for client ' . $i);
                            }
                        }

                        $client->close(1000, 'done');
                    } finally {
                        if (!$client->isClosed()) {
                            $client->close();
                        }
                    }
                });
            }

            foreach ($futures as $future) {
                await($future);
            }
        });

        $this->waitFor(static fn (): bool => $http->getConnectionCount() === 0);
        $this->assertSame(0, $http->getConnectionCount());
    }

    #[Test]
    public function serverBroadcastToStoredConnections(): void
    {
        [$http, $ws] = $this->createServer();
        $connections = [];
        $ready = 0;
        $broadcasted = false;

        $ws->onConnection(static function (WebSocketConnection $connection) use (
            &$connections,
            &$ready,
            &$broadcasted,
        ): void {
            $connections[] = $connection;

            while (($message = $connection->receive()) !== null) {
                if ($message->isText() && $message->payload === 'ready') {
                    $ready++;

                    if ($ready === 3 && !$broadcasted) {
                        $broadcasted = true;

                        foreach ($connections as $client) {
                            $client->sendText('broadcast');
                        }
                    }
                }
            }
        });
        $http->start();

        $this->inCoroutine(function () use ($http): void {
            $clients = [];

            for ($i = 0; $i < 3; $i++) {
                $client = $this->connectWebSocket($http);
                $clients[] = $client;
                $client->sendText('ready');
            }

            foreach ($clients as $client) {
                $message = $client->receive(2.0);
                $this->assertNotNull($message);
                $this->assertTrue($message->isText());
                $this->assertSame('broadcast', $message->payload);
            }

            foreach ($clients as $client) {
                $client->close(1000, 'done');
            }
        });

        $this->waitFor(static function () use ($http, &$broadcasted): bool {
            return $broadcasted && $http->getConnectionCount() === 0;
        });
        $this->assertCount(3, $connections);
    }

    #[Test]
    public function concurrentClientSendsToEchoServerDoNotInterleave(): void
    {
        [$http] = $this->startEchoServer();

        $this->inCoroutine(function () use ($http): void {
            $client = $this->connectWebSocket($http);
            $futures = [];

            for ($i = 0; $i < 4; $i++) {
                $futures[] = async(static function () use ($client, $i): void {
                    for ($j = 0; $j < 15; $j++) {
                        $client->sendText("c-$i-$j");
                    }
                });
            }

            foreach ($futures as $future) {
                await($future);
            }

            $received = [];

            for ($i = 0; $i < 60; $i++) {
                $message = $client->receive(2.0);
                $this->assertNotNull($message);
                $this->assertTrue($message->isText());
                $received[] = $message->payload;
            }

            \sort($received);
            $expected = [];

            for ($i = 0; $i < 4; $i++) {
                for ($j = 0; $j < 15; $j++) {
                    $expected[] = "c-$i-$j";
                }
            }

            \sort($expected);
            $this->assertSame($expected, $received);
            $client->close(1000, 'done');
        });

        $this->waitFor(static fn (): bool => $http->getConnectionCount() === 0);
    }

    #[Test]
    public function concurrentSendCallsAreSerializedByConnectionMutex(): void
    {
        $this->inCoroutine(function (): void {
            $transport = new ScriptedTransport([]);
            $transport->writeDelay = 0.01;
            $transport->detectConcurrentWrite = true;
            $connection = new WebSocketConnection($transport, true, new WebSocketOptions());
            $futures = [];

            for ($i = 0; $i < 3; $i++) {
                $futures[] = async(static function () use ($connection, $i): void {
                    for ($j = 0; $j < 3; $j++) {
                        $connection->sendText("concurrent-$i-$j");
                    }
                });
            }

            foreach ($futures as $future) {
                await($future);
            }

            $frames = $transport->writtenFrames(true);
            $this->assertCount(9, $frames);
            $payloads = \array_map(static fn ($frame): string => $frame->payload, $frames);
            $expected = [];

            for ($i = 0; $i < 3; $i++) {
                for ($j = 0; $j < 3; $j++) {
                    $expected[] = "concurrent-$i-$j";
                }
            }

            \sort($payloads);
            \sort($expected);
            $this->assertSame($expected, $payloads);
            $connection->close(1000, 'done');
        });
    }

    #[Test]
    public function slowClientTimesOutWithoutBlockingBroadcast(): void
    {
        require_once __DIR__ . '/Support/HubConnectionFixture.php';

        $this->inCoroutine(function (): void {
            $transport = new ScriptedTransport([]);
            $transport->writeDelay = 0.5;
            $connection = new WebSocketConnection(
                $transport,
                false,
                new WebSocketOptions(writeTimeout: 0.03),
            );

            $started = \hrtime(true);
            try {
                $connection->sendText('slow');
                $this->fail('Expected write timeout');
            } catch (TimeoutException) {
                $this->addToAssertionCount(1);
            }
            $elapsed = (\hrtime(true) - $started) / 1_000_000_000;

            $this->assertLessThan(0.2, $elapsed);
            $this->assertTrue($connection->isClosed());
            $this->assertTrue($transport->closed);

            $manager = new RoomManager(new HubOptions(allowAnonymous: true));
            $a = new HubConnectionFixture();
            $b = new HubConnectionFixture();
            $slowTransport = new ScriptedTransport([]);
            $slowTransport->writeDelay = 0.5;
            $slow = new WebSocketConnection(
                $slowTransport,
                false,
                new WebSocketOptions(writeTimeout: 0.03),
            );
            self::assertTrue($manager->join($a->connection, 'chat'));
            self::assertTrue($manager->join($b->connection, 'chat'));
            self::assertTrue($manager->join($slow, 'chat'));

            $errors = [];
            $manager->onDeliveryError(static function ($target, string $payload, \Throwable $error) use (&$errors): void {
                $errors[] = [$payload, $error->getMessage()];
            });

            $started = \hrtime(true);
            $delivered = $manager->broadcastText('chat', 'hello');
            $elapsed = (\hrtime(true) - $started) / 1_000_000_000;

            self::assertSame(2, $delivered);
            self::assertLessThan(0.3, $elapsed);
            self::assertSame(['hello'], $a->payloads());
            self::assertSame(['hello'], $b->payloads());
            self::assertTrue($slow->isClosed());
            self::assertFalse($manager->isMember($slow, 'chat'));
            self::assertCount(1, $errors);
        });
    }

    #[Test]
    public function serverStopClosesActiveConnectionsAndReceiveReturnsNull(): void
    {
        [$http, $ws] = $this->createServer();
        $handlerStarted = false;
        $handlerEnded = false;
        $ws->onConnection(static function (WebSocketConnection $connection) use (&$handlerStarted, &$handlerEnded): void {
            $handlerStarted = true;

            try {
                while ($connection->receive() !== null) {
                }
            } finally {
                $handlerEnded = true;
            }
        });
        $http->start();

        $this->inCoroutine(function () use ($http): void {
            $client = $this->connectWebSocket($http);
            $receiveFuture = async(static fn () => $client->receive(5.0));
            delay(0.01);
            $http->stop(0.0);
            $result = await($receiveFuture);
            $this->assertNull($result);
        });

        $this->waitFor(static function () use ($http, &$handlerStarted, &$handlerEnded): bool {
            return $handlerStarted && $handlerEnded && $http->getConnectionCount() === 0;
        });
        $this->assertTrue($handlerStarted);
        $this->assertTrue($handlerEnded);
        $this->drainLoop();
    }

    #[Test]
    public function serverStopWhileServerHandlerAwaitsReceiveEndsCleanly(): void
    {
        [$http, $ws] = $this->createServer();
        $handlerStarted = false;
        $handlerResult = 'unset';
        $ws->onConnection(static function (WebSocketConnection $connection) use (&$handlerStarted, &$handlerResult): void {
            $handlerStarted = true;
            $message = $connection->receive(5.0);
            $handlerResult = $message === null ? 'null' : 'message';
        });
        $http->start();

        $this->inCoroutine(function () use ($http): void {
            $client = $this->connectWebSocket($http);
            delay(0.02);
            $http->stop(0.05);
            $this->assertNull($client->receive(1.0));
        });

        $this->waitFor(static function () use (&$handlerStarted, &$handlerResult): bool {
            return $handlerStarted && $handlerResult !== 'unset';
        });
        $this->assertSame('null', $handlerResult);
        $this->assertSame(0, $http->getConnectionCount());
        $this->drainLoop();
    }
}
