<?php

declare(strict_types=1);

namespace Renesans\Quic\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Http2\Settings;
use Renesans\Quic\WebTransport\Http2\ByteTransport;
use Renesans\Quic\WebTransport\Http2\Http2Connection;
use Renesans\Quic\WebTransport\Http2\Http2WebTransportAdapter;
use Renesans\Quic\WebTransport\Http2\Http2WebTransportServer;
use Renesans\Quic\WebTransport\Http2\Http2WebTransportSession;
use Renesans\Quic\WebTransport\Http2\StreamByteTransport;
use Renesans\Quic\WebTransport\Http2\WebTransportHttp2Settings;
use Renesans\Server\Connection;
use Renesans\Server\TcpServer;
use Time\Duration;

final class WebTransportHttp2EventLoopTest extends TestCase
{
    private EventLoop $loop;

    private ?TcpServer $tcpServer = null;

    private ?Http2WebTransportServer $wtServer = null;

    /** @var list<resource> */
    private array $clients = [];

    protected function setUp(): void
    {
        $this->loop = new EventLoop();
        Loop::set($this->loop);
    }

    protected function tearDown(): void
    {
        foreach ($this->clients as $client) {
            if (\is_resource($client)) {
                @\fclose($client);
            }
        }

        $this->clients = [];

        try {
            $this->wtServer?->close();
        } catch (\Throwable) {
        }

        try {
            if ($this->tcpServer !== null && $this->tcpServer->isRunning()) {
                $this->tcpServer->stop(0.0);
            }
        } catch (\Throwable) {
        }

        $this->loop->runOnce(Duration::fromMilliseconds(1));

        $this->wtServer = null;
        $this->tcpServer = null;
        Loop::reset();
    }

    #[Test]
    public function acceptsSessionAndRoundTripsDatagramsOverTcpServer(): void
    {
        $serverSettings = new Settings(
            headerTableSize: 4096,
            enablePush: false,
            maxConcurrentStreams: 32,
            initialWindowSize: 65535,
            maxFrameSize: 16384,
            maxHeaderListSize: 65536,
        );
        $clientSettings = new Settings(
            headerTableSize: 2048,
            enablePush: false,
            maxConcurrentStreams: 16,
            initialWindowSize: 65535,
            maxFrameSize: 16384,
            maxHeaderListSize: 65536,
        );

        // Small read chunk deliberately fragments HTTP/2 frames across Connection::read() calls.
        $wtServer = new Http2WebTransportServer($serverSettings, 8, 24);
        $this->wtServer = $wtServer;

        $serverConnection = null;
        $listenerAdapter = null;
        $connectHeaders = null;
        $serverSession = null;
        $serverDatagrams = [];

        $wtServer->onConnectRequest(
            static function (int $streamId, array $headers, Http2WebTransportAdapter $adapter) use (
                &$listenerAdapter,
                &$connectHeaders,
                &$serverSession,
                &$serverDatagrams,
            ): void {
                $listenerAdapter = $adapter;
                $connectHeaders = $headers;
                $session = $adapter->acceptSession($streamId, ['x-accepted' => 'yes'], 200, 1_048_576, 16, 16);
                $serverSession = $session;
                $session->onDatagram(static function (string $payload) use ($session, &$serverDatagrams): void {
                    $serverDatagrams[] = $payload;
                    $session->sendDatagram('echo:' . $payload);
                });
            },
        );

        $tcpServer = $this->startTcpServer(static function (Connection $connection) use ($wtServer, &$serverConnection): void {
            $serverConnection = $connection;
            $wtServer->serve($connection);
        });

        $client = $this->connectClient($clientSettings);
        $clientAdapter = $client['adapter'];
        $this->driveUntilSettings([$clientAdapter]);
        $clientSession = $clientAdapter->openSession(
            'example.test',
            '/wt/session',
            ['x-client' => 'one'],
            1_048_576,
            16,
            16,
        );

        $clientDatagrams = [];
        $clientSession->onDatagram(static function (string $payload) use (&$clientDatagrams): void {
            $clientDatagrams[] = $payload;
        });

        $this->driveUntil(
            [$clientAdapter],
            static function () use ($clientSession, &$serverSession): bool {
                return $clientSession->isEstablished()
                    && $serverSession instanceof Http2WebTransportSession
                    && $serverSession->isEstablished();
            },
        );

        self::assertNotNull($serverConnection);
        self::assertSame($listenerAdapter, $wtServer->adapterFor($serverConnection));
        $connectionCountAfterOpen = $wtServer->connectionCount();
        self::assertSame(1, $connectionCountAfterOpen);
        $serverConnectionClosedAfterOpen = $serverConnection->isClosed();
        self::assertFalse($serverConnectionClosedAfterOpen);

        self::assertNotNull($connectHeaders);
        self::assertNotNull($serverSession);
        self::assertTrue(Http2WebTransportSession::isWebTransportConnect($connectHeaders));
        self::assertSame('one', $this->headerValue($connectHeaders, 'x-client'));
        self::assertSame('webtransport', $this->headerValue($connectHeaders, ':protocol'));
        self::assertSame('/wt/session', $this->headerValue($connectHeaders, ':path'));

        self::assertTrue($clientSession->isEstablished());
        self::assertSame(4096, $clientAdapter->connection()->peerSettings()->headerTableSize);
        self::assertSame(32, $clientAdapter->connection()->peerSettings()->maxConcurrentStreams);
        self::assertNotNull($listenerAdapter);
        self::assertSame(2048, $listenerAdapter->connection()->peerSettings()->headerTableSize);
        self::assertSame(16, $listenerAdapter->connection()->peerSettings()->maxConcurrentStreams);

        $clientSession->sendDatagram('ping-one');
        $clientSession->sendDatagram('ping-two');

        $this->driveUntil(
            [$clientAdapter],
            static function () use (&$clientDatagrams): bool {
                return \count($clientDatagrams) === 2;
            },
        );

        self::assertSame(['ping-one', 'ping-two'], $serverDatagrams);
        self::assertSame(['echo:ping-one', 'echo:ping-two'], $clientDatagrams);

        $serverSession->close(7, 'bye');
        $this->driveUntil([$clientAdapter], static fn (): bool => $clientSession->isClosed());

        self::assertTrue($clientSession->isClosed());
        self::assertTrue($clientSession->isClosedByPeer());
        self::assertSame(7, $clientSession->closeErrorCode());
        self::assertSame('bye', $clientSession->closeReason());

        $clientAdapter->connection()->close();
        $this->driveUntil(
            [$clientAdapter],
            static function () use ($wtServer, $serverConnection): bool {
                return $wtServer->connectionCount() === 0 && $serverConnection->isClosed();
            },
        );

        self::assertTrue($serverConnection->isClosed());
        self::assertNull($wtServer->adapterFor($serverConnection));
        self::assertTrue($tcpServer->isRunning());
    }

    #[Test]
    public function servesMultipleConnectionsHandlesEofAndStaysIdleWithoutSpinning(): void
    {
        $factorySettings = new Settings(
            headerTableSize: 4096,
            enablePush: false,
            maxConcurrentStreams: 24,
            initialWindowSize: 65535,
            maxFrameSize: 16384,
            maxHeaderListSize: 65536,
        );
        $clientSettings = new Settings(
            headerTableSize: 2048,
            enablePush: false,
            maxConcurrentStreams: 16,
            initialWindowSize: 65535,
            maxFrameSize: 16384,
            maxHeaderListSize: 65536,
        );

        $factoryCalls = 0;
        $wtServer = new Http2WebTransportServer(
            connectionFactory: static function (ByteTransport $transport, bool $isServer) use (
                &$factoryCalls,
                $factorySettings,
            ): Http2Connection {
                self::assertTrue($isServer);
                $factoryCalls++;

                return new Http2Connection(
                    $transport,
                    $isServer,
                    $factorySettings,
                    extraSettings: WebTransportHttp2Settings::webTransportServerExtras(),
                );
            },
        );
        $this->wtServer = $wtServer;

        /** @var list<Http2WebTransportSession> $serverSessions */
        $serverSessions = [];
        $listenerCalls = 0;

        $wtServer->onConnectRequest(
            static function (int $streamId, array $headers, Http2WebTransportAdapter $adapter) use (
                &$serverSessions,
                &$listenerCalls,
            ): void {
                $listenerCalls++;
                $session = $adapter->acceptSession($streamId, [], 200, 1_048_576, 16, 16);
                $serverSessions[] = $session;
                $session->onDatagram(static function (string $payload) use ($session): void {
                    $session->sendDatagram('echo:' . $payload);
                });
            },
        );

        $this->startTcpServer(static function (Connection $connection) use ($wtServer): void {
            $wtServer->serve($connection);
        });

        $first = $this->connectClient($clientSettings);
        $second = $this->connectClient($clientSettings);
        $firstAdapter = $first['adapter'];
        $secondAdapter = $second['adapter'];
        $this->driveUntilSettings([$firstAdapter, $secondAdapter]);
        $firstSession = $firstAdapter->openSession('example.test', '/first', [], 1_048_576, 16, 16);
        $secondSession = $secondAdapter->openSession('example.test', '/second', [], 1_048_576, 16, 16);

        $firstEchoes = [];
        $secondEchoes = [];
        $firstSession->onDatagram(static function (string $payload) use (&$firstEchoes): void {
            $firstEchoes[] = $payload;
        });
        $secondSession->onDatagram(static function (string $payload) use (&$secondEchoes): void {
            $secondEchoes[] = $payload;
        });

        $this->driveUntil(
            [$firstAdapter, $secondAdapter],
            static function () use ($firstSession, $secondSession, &$serverSessions): bool {
                if (!$firstSession->isEstablished() || !$secondSession->isEstablished()) {
                    return false;
                }

                if (\count($serverSessions) !== 2) {
                    return false;
                }

                foreach ($serverSessions as $session) {
                    if (!$session->isEstablished()) {
                        return false;
                    }
                }

                return true;
            },
        );

        self::assertSame(2, $listenerCalls);
        self::assertSame(2, $factoryCalls);
        $connectionCountAfterOpen = $wtServer->connectionCount();
        self::assertSame(2, $connectionCountAfterOpen);
        self::assertSame(24, $firstAdapter->connection()->peerSettings()->maxConcurrentStreams);
        self::assertSame(24, $secondAdapter->connection()->peerSettings()->maxConcurrentStreams);

        $firstSession->sendDatagram('alpha');
        $secondSession->sendDatagram('beta');
        $this->driveUntil(
            [$firstAdapter, $secondAdapter],
            static function () use (&$firstEchoes, &$secondEchoes): bool {
                return $firstEchoes !== [] && $secondEchoes !== [];
            },
        );
        self::assertSame(['echo:alpha'], [...$firstEchoes]);
        self::assertSame(['echo:beta'], [...$secondEchoes]);

        // Abrupt client disconnect: the server loop must observe EOF, close the
        // session and release the connection handler coroutine.
        @\fclose($first['stream']);
        $this->driveUntil(
            [$secondAdapter],
            static function () use ($wtServer, &$serverSessions): bool {
                if ($wtServer->connectionCount() !== 1) {
                    return false;
                }

                $closed = 0;

                foreach ($serverSessions as $session) {
                    if ($session->isClosed()) {
                        $closed++;
                    }
                }

                return $closed === 1;
            },
        );

        self::assertSame(1, $wtServer->connectionCount());

        // The remaining connection still works after the other one was cleaned up.
        $secondSession->sendDatagram('still-alive');
        $this->driveUntil(
            [$secondAdapter],
            static function () use (&$secondEchoes): bool {
                return \count($secondEchoes) === 2;
            },
        );
        self::assertSame(['echo:beta', 'echo:still-alive'], $secondEchoes);

        // With both sides idle the server coroutine is suspended inside
        // Connection::read(): a blocking loop tick must wait for its full timeout
        // instead of spinning on empty reads/microtasks.
        $this->loop->runOnce(Duration::fromMilliseconds(1));
        $started = \hrtime(true);
        $this->loop->runOnce(Duration::fromMilliseconds(40));
        $elapsed = (\hrtime(true) - $started) / 1_000_000_000;

        self::assertGreaterThanOrEqual(0.02, $elapsed);
        self::assertSame(1, $wtServer->connectionCount());
    }

    /**
     * @param callable(Connection): void $handler
     */
    private function startTcpServer(callable $handler): TcpServer
    {
        $tcpServer = new TcpServer('127.0.0.1:0', null, $this->loop);
        $tcpServer->onConnection($handler);
        $tcpServer->start();
        $this->tcpServer = $tcpServer;

        return $tcpServer;
    }

    /**
     * @return array{stream: resource, adapter: Http2WebTransportAdapter}
     */
    private function connectClient(Settings $clientSettings): array
    {
        self::assertNotNull($this->tcpServer);
        $errno = 0;
        $errstr = '';
        $stream = @\stream_socket_client(
            'tcp://' . $this->tcpServer->getAddress(),
            $errno,
            $errstr,
            1.0,
            \STREAM_CLIENT_CONNECT,
        );

        if (!\is_resource($stream)) {
            self::fail(\sprintf('Unable to connect to TcpServer: [%d] %s', $errno, $errstr));
        }

        \stream_set_blocking($stream, false);
        $this->clients[] = $stream;

        $connection = new Http2Connection(
            new StreamByteTransport($stream),
            false,
            $clientSettings,
            extraSettings: WebTransportHttp2Settings::webTransportClientExtras(),
        );

        return [
            'stream' => $stream,
            'adapter' => new Http2WebTransportAdapter($connection),
        ];
    }

    /**
     * Pumps the clients until every server has advertised extended CONNECT
     * and WebTransport over HTTP/2 in its initial or follow-up SETTINGS.
     *
     * @param list<Http2WebTransportAdapter> $clients
     */
    private function driveUntilSettings(array $clients, float $timeout = 3.0): void
    {
        $this->driveUntil(
            $clients,
            static function () use ($clients): bool {
                foreach ($clients as $client) {
                    $connection = $client->connection();

                    if (
                        $connection->peerSetting(WebTransportHttp2Settings::WT_ENABLED) !== 1
                        || $connection->peerSetting(WebTransportHttp2Settings::ENABLE_CONNECT_PROTOCOL) !== 1
                    ) {
                        return false;
                    }
                }

                return true;
            },
            $timeout,
        );
    }

    /**
     * @param list<Http2WebTransportAdapter> $clients
     */
    private function driveUntil(array $clients, callable $condition, float $timeout = 3.0): void
    {
        $deadline = \hrtime(true) + (int) ($timeout * 1_000_000_000);

        $satisfied = self::evaluateCondition($condition);

        while (!$satisfied) {
            foreach ($clients as $client) {
                $client->pump();
            }

            $satisfied = self::evaluateCondition($condition);

            if ($satisfied) {
                return;
            }

            $now = \hrtime(true);

            if ($now >= $deadline) {
                self::fail('Condition was not satisfied in time');
            }

            $remaining = \min(20_000_000, $deadline - $now);
            $this->loop->runOnce(Duration::fromNanoseconds(\max(1, $remaining)));
            $satisfied = self::evaluateCondition($condition);
        }
    }

    /**
     * @param callable(): bool $condition
     */
    private static function evaluateCondition(callable $condition): bool
    {
        return (bool) $condition();
    }

    /**
     * @param list<array{0: string, 1: string}> $headers
     */
    private function headerValue(array $headers, string $name): ?string
    {
        foreach ($headers as [$key, $value]) {
            if ($key === $name) {
                return $value;
            }
        }

        return null;
    }
}
