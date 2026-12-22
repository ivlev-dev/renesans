<?php

declare(strict_types=1);

namespace Renesans\Quic\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Http2\ErrorCode;
use Renesans\Http2\Settings;
use Renesans\Quic\Http3\Capsule;
use Renesans\Quic\Http3\CapsuleCodec;
use Renesans\Quic\Http3\Http3Exception;
use Renesans\Quic\WebTransport\Http2\Http2Connection;
use Renesans\Quic\WebTransport\Http2\Http2WebTransportAdapter;
use Renesans\Quic\WebTransport\Http2\Http2WebTransportSession;
use Renesans\Quic\WebTransport\Http2\Http2WebTransportStream;
use Renesans\Quic\WebTransport\Http2\StreamByteTransport;
use Renesans\Quic\WebTransport\WebTransportCapsule;

final class WebTransportHttp2WireTest extends TestCase
{
    #[Test]
    public function performsSettingsHandshakeOverLoopbackTcp(): void
    {
        $clientSettings = new Settings(
            headerTableSize: 2048,
            enablePush: false,
            maxConcurrentStreams: 32,
            initialWindowSize: 65535,
            maxFrameSize: 16384,
            maxHeaderListSize: 65536,
        );
        $serverSettings = new Settings(
            headerTableSize: 4096,
            enablePush: false,
            maxConcurrentStreams: 64,
            initialWindowSize: 16384,
            maxFrameSize: 16384,
            maxHeaderListSize: 65536,
        );

        $pair = $this->createLoopbackPair($clientSettings, $serverSettings);
        [$clientAdapter, $serverAdapter] = $pair;
        $client = $clientAdapter->connection();
        $server = $serverAdapter->connection();

        self::assertFalse($client->isHandshakeComplete());
        self::assertFalse($server->isHandshakeComplete());

        $this->pumpUntil($pair, static fn (): bool => $client->isHandshakeComplete() && $server->isHandshakeComplete());

        self::assertSame(4096, $client->peerSettings()->headerTableSize);
        self::assertSame(64, $client->peerSettings()->maxConcurrentStreams);
        self::assertSame(16384, $client->peerSettings()->initialWindowSize);
        self::assertSame(2048, $server->peerSettings()->headerTableSize);
        self::assertSame(32, $server->peerSettings()->maxConcurrentStreams);
        self::assertSame(65535, $server->peerSettings()->initialWindowSize);

        $clientStats = $client->stats();
        $serverStats = $server->stats();
        self::assertGreaterThanOrEqual(1, $clientStats['settings_sent']);
        self::assertGreaterThanOrEqual(1, $clientStats['settings_received']);
        self::assertGreaterThanOrEqual(1, $clientStats['settings_ack_sent']);
        self::assertGreaterThanOrEqual(1, $clientStats['settings_ack_received']);
        self::assertGreaterThanOrEqual(1, $serverStats['settings_sent']);
        self::assertGreaterThanOrEqual(1, $serverStats['settings_received']);
        self::assertGreaterThanOrEqual(1, $serverStats['settings_ack_sent']);
        self::assertGreaterThanOrEqual(1, $serverStats['settings_ack_received']);
    }

    #[Test]
    public function establishesExtendedConnectWithFragmentedHeadersOverRealHttp2Frames(): void
    {
        $pair = $this->createLoopbackPair();
        [$clientAdapter, $serverAdapter] = $pair;

        $acceptedHeaders = null;
        $serverSession = null;
        $serverAdapter->onConnectRequest(
            static function (int $streamId, array $headers) use ($serverAdapter, &$acceptedHeaders, &$serverSession): void {
                $acceptedHeaders = $headers;
                $serverSession = $serverAdapter->acceptSession($streamId, ['x-accepted' => 'yes'], 200, 2_000_000, 20, 20);
            },
        );

        $largeValue = \str_repeat('a', 30000);
        $clientSession = $clientAdapter->openSession(
            'example.test',
            '/wt/session',
            ['x-client' => 'one', 'x-large' => $largeValue],
            2_000_000,
            20,
            20,
        );

        self::assertFalse($clientSession->isEstablished());
        $this->pumpUntil(
            $pair,
            static function () use ($clientSession, &$serverSession): bool {
                return $clientSession->isEstablished()
                    && $serverSession instanceof Http2WebTransportSession
                    && $serverSession->isEstablished();
            },
        );

        self::assertIsArray($acceptedHeaders);
        self::assertTrue(Http2WebTransportSession::isWebTransportConnect($acceptedHeaders));
        self::assertSame($largeValue, $this->headerValue($acceptedHeaders, 'x-large'));
        self::assertSame('one', $this->headerValue($acceptedHeaders, 'x-client'));
        self::assertNotNull($serverSession);
        self::assertSame('webtransport', $this->headerValue($serverSession->lastConnectHeaders(), ':protocol'));
        self::assertSame('/wt/session', $this->headerValue($serverSession->lastConnectHeaders(), ':path'));

        $clientStats = $clientAdapter->connection()->stats();
        $serverStats = $serverAdapter->connection()->stats();
        self::assertGreaterThan(0, $clientStats['continuation_frames_sent']);
        self::assertGreaterThan(0, $serverStats['continuation_frames_received']);
        self::assertGreaterThanOrEqual(1, $serverStats['header_frames_received']);
    }

    #[Test]
    public function rejectsExtendedConnectWithNon2xxResponse(): void
    {
        $pair = $this->createLoopbackPair();
        [$clientAdapter, $serverAdapter] = $pair;

        $rejectedStreamId = null;
        $requestHeaders = null;
        $serverAdapter->onConnectRequest(
            static function (int $streamId, array $headers) use ($serverAdapter, &$rejectedStreamId, &$requestHeaders): void {
                $rejectedStreamId = $streamId;
                $requestHeaders = $headers;
                $serverAdapter->rejectSession($streamId, 403, ['x-reason' => 'denied']);
            },
        );

        $clientSession = $clientAdapter->openSession('example.test', '/rejected', ['x-client' => 'two'], 1_048_576, 10, 10);

        $this->pumpUntil(
            $pair,
            static function () use (&$rejectedStreamId, $clientSession): bool {
                return $rejectedStreamId !== null && $clientSession->isClosed();
            },
        );

        self::assertFalse($clientSession->isEstablished());
        self::assertTrue($clientSession->isClosed());
        self::assertNotNull($requestHeaders);
        self::assertTrue(Http2WebTransportSession::isWebTransportConnect($requestHeaders));
        self::assertSame([], $serverAdapter->sessions());
        self::assertFalse($clientAdapter->connection()->isFailed());
        self::assertFalse($serverAdapter->connection()->isFailed());
    }

    #[Test]
    public function roundTripsMultipleConcurrentBidirectionalAndUnidirectionalStreams(): void
    {
        $pair = $this->createLoopbackPair();
        [$clientSession, $serverSession] = $this->establishSession($pair);

        $serverStreams = [];
        $serverData = [];
        $serverSession->onStream(
            static function (Http2WebTransportStream $stream) use (&$serverStreams, &$serverData): void {
                $serverStreams[$stream->id()] = $stream;
                $stream->onData(
                    static function (string $data, bool $fin) use ($stream, &$serverData): void {
                        $serverData[] = [
                            'id' => $stream->id(),
                            'data' => $data,
                            'fin' => $fin,
                            'canRead' => $stream->canRead(),
                            'canWrite' => $stream->canWrite(),
                        ];

                        if ($stream->canWrite()) {
                            $stream->write('echo:' . $data, $fin);
                        }
                    },
                );
            },
        );

        /** @var array<int, Http2WebTransportStream> $clientStreams */
        $clientStreams = [];
        /** @var array<int, list<array{0: string, 1: bool}>> $clientReceived */
        $clientReceived = [];

        foreach (['first', 'second', 'third'] as $payload) {
            $stream = $clientSession->openBidirectionalStream();
            self::assertTrue($stream->canRead());
            self::assertTrue($stream->canWrite());
            $streamId = $stream->id();
            $clientStreams[$streamId] = $stream;
            $clientReceived[$streamId] = [];
            $stream->onData(
                static function (string $data, bool $fin) use (&$clientReceived, $streamId): void {
                    $clientReceived[$streamId][] = [$data, $fin];
                },
            );
            $stream->write($payload, true);
        }

        $uni = $clientSession->openUnidirectionalStream();
        self::assertFalse($uni->canRead());
        self::assertTrue($uni->canWrite());
        $uni->write('uni-payload', true);
        $pair[0]->connection()->sendPriority(1, 0, 32, false);

        $expectedBidi = \count($clientStreams);
        $this->pumpUntil(
            $pair,
            static function () use (
                &$clientReceived,
                &$serverData,
                $expectedBidi,
                $clientStreams,
            ): bool {
                if (\count($serverData) < $expectedBidi + 1) {
                    return false;
                }

                foreach ($clientStreams as $streamId => $stream) {
                    if ($clientReceived[$streamId] === []) {
                        return false;
                    }

                    if (!$stream->isRemoteFinished()) {
                        return false;
                    }
                }

                return true;
            },
        );

        self::assertCount($expectedBidi, $clientStreams);
        $priorities = $pair[1]->connection()->priorities();
        self::assertArrayHasKey(1, $priorities);
        self::assertSame(['dependency' => 0, 'weight' => 32], $priorities[1]);

        foreach ($clientStreams as $streamId => $stream) {
            self::assertTrue($stream->isRemoteFinished());
            $payload = match ($streamId) {
                3 => 'first',
                5 => 'second',
                7 => 'third',
                default => null,
            };
            if ($payload === null) {
                // The session CONNECT stream uses ID 1; client streams are odd and strictly increasing.
                self::assertGreaterThan(1, $streamId);
            } else {
                self::assertSame([['echo:' . $payload, true]], $clientReceived[$streamId]);
            }
        }

        self::assertArrayHasKey($uni->id(), $serverStreams);
        self::assertTrue($serverStreams[$uni->id()]->canRead());
        self::assertFalse($serverStreams[$uni->id()]->canWrite());

        $uniRecord = null;
        foreach ($serverData as $record) {
            if ($record['id'] === $uni->id()) {
                $uniRecord = $record;
            }
        }

        self::assertNotNull($uniRecord);
        self::assertSame('uni-payload', $uniRecord['data']);
        self::assertTrue($uniRecord['fin']);

        foreach ($serverStreams as $id => $stream) {
            if ($id !== $uni->id()) {
                self::assertTrue($stream->canRead());
                self::assertTrue($stream->canWrite());
            }
        }
    }

    #[Test]
    public function transfersLargePayloadsWithHttp2FlowControlAndWindowUpdates(): void
    {
        $clientSettings = new Settings(
            headerTableSize: 4096,
            enablePush: false,
            maxConcurrentStreams: 64,
            initialWindowSize: 16384,
            maxFrameSize: 16384,
            maxHeaderListSize: 65536,
        );
        $serverSettings = new Settings(
            headerTableSize: 4096,
            enablePush: false,
            maxConcurrentStreams: 64,
            initialWindowSize: 8192,
            maxFrameSize: 16384,
            maxHeaderListSize: 65536,
        );

        $pair = $this->createLoopbackPair($clientSettings, $serverSettings);
        [$clientSession, $serverSession] = $this->establishSession($pair, 10_000_000);

        $serverSession->onStream(
            static function (Http2WebTransportStream $stream): void {
                $received = '';
                $stream->onData(
                    static function (string $data, bool $fin) use ($stream, &$received): void {
                        $received .= $data;

                        if ($fin) {
                            $stream->write($received, true);
                        }
                    },
                );
            },
        );

        $payload = \str_repeat('0123456789abcdef', 12500);
        self::assertSame(200000, \strlen($payload));

        $stream = $clientSession->openBidirectionalStream();
        $received = '';
        $finished = false;
        $stream->onData(
            static function (string $data, bool $fin) use (&$received, &$finished): void {
                $received .= $data;

                if ($fin) {
                    $finished = true;
                }
            },
        );
        $stream->write($payload, true);

        $this->pumpUntil(
            $pair,
            static function () use (&$finished, &$received, $payload): bool {
                return $finished && $received === $payload;
            },
            5.0,
        );

        self::assertSame($payload, $received);
        self::assertTrue($stream->isRemoteFinished());

        $clientStats = $pair[0]->connection()->stats();
        $serverStats = $pair[1]->connection()->stats();
        self::assertGreaterThan(10, $clientStats['data_frames_sent']);
        self::assertGreaterThan(0, $clientStats['window_updates_received']);
        self::assertGreaterThan(0, $clientStats['window_updates_sent']);
        self::assertSame(200000, $clientStats['data_payload_bytes_sent']);
        self::assertGreaterThan(0, $serverStats['window_updates_sent']);
        self::assertGreaterThan(0, $serverStats['window_updates_received']);
        self::assertGreaterThan(10, $serverStats['data_frames_received']);
        self::assertGreaterThanOrEqual(200000, $serverStats['data_payload_bytes_received']);
    }

    #[Test]
    public function propagatesRstStreamDrainCloseCapsulesAndGoAway(): void
    {
        $pair = $this->createLoopbackPair();
        [$clientAdapter, $serverAdapter] = $pair;
        [$clientSession, $serverSession] = $this->establishSession($pair);

        $serverStreams = [];
        $serverResets = [];
        $serverSession->onStream(
            static function (Http2WebTransportStream $stream) use (&$serverStreams, &$serverResets): void {
                $serverStreams[$stream->id()] = $stream;
                $stream->onReset(
                    static function (int $errorCode, int $reliableSize) use (&$serverResets, $stream): void {
                        $serverResets[$stream->id()] = [$errorCode, $reliableSize];
                    },
                );
            },
        );

        $clientStream = $clientSession->openBidirectionalStream();
        $clientResets = [];
        $clientStream->onReset(
            static function (int $errorCode, int $reliableSize) use (&$clientResets): void {
                $clientResets[] = [$errorCode, $reliableSize];
            },
        );

        $this->pumpUntil(
            $pair,
            static function () use (&$serverStreams, $clientStream): bool {
                return isset($serverStreams[$clientStream->id()]);
            },
        );
        $serverStream = $serverStreams[$clientStream->id()];

        $clientStream->reset(4242);
        $this->pumpUntil(
            $pair,
            static function () use (&$serverResets, $clientStream): bool {
                return isset($serverResets[$clientStream->id()]);
            },
        );
        self::assertSame([4242, 0], $serverResets[$clientStream->id()]);
        self::assertTrue($serverStream->isReset());
        self::assertSame(4242, $serverStream->resetErrorCode());
        self::assertTrue($clientStream->isReset());

        $secondClientStream = $clientSession->openBidirectionalStream();
        $secondResets = [];
        $secondClientStream->onReset(
            static function (int $errorCode, int $reliableSize) use (&$secondResets): void {
                $secondResets[] = [$errorCode, $reliableSize];
            },
        );
        $this->pumpUntil(
            $pair,
            static function () use (&$serverStreams, $secondClientStream): bool {
                return isset($serverStreams[$secondClientStream->id()]);
            },
        );
        $serverStreams[$secondClientStream->id()]->reset(77);
        $this->pumpUntil($pair, static function () use (&$secondResets): bool {
            return $secondResets !== [];
        });
        self::assertSame([[77, 0]], $secondResets);

        $clientDraining = 0;
        $clientDrainCode = null;
        $clientDrainReason = '';
        $clientSession->onDraining(
            static function (Http2WebTransportSession $session) use (&$clientDraining, &$clientDrainCode, &$clientDrainReason): void {
                $clientDraining++;
                $clientDrainCode = $session->drainErrorCode();
                $clientDrainReason = $session->drainReason();
            },
        );

        $serverSession->drain(9, 'grace');
        $this->pumpUntil($pair, static fn (): bool => $clientSession->isDraining());
        self::assertSame(1, $clientDraining);
        self::assertSame(9, $clientDrainCode);
        self::assertSame('grace', $clientDrainReason);

        try {
            $clientSession->openBidirectionalStream();
            self::fail('Draining WebTransport session must reject new streams');
        } catch (Http3Exception) {
            $this->addToAssertionCount(1);
        }

        $dataFramesBeforeUnknown = $clientAdapter->connection()->stats()['data_frames_received'];
        $serverAdapter->sendData(
            $serverSession->sessionId,
            $serverSession->sessionId,
            CapsuleCodec::encode(new Capsule(0xABCDEF, 'ignored')),
            false,
        );
        $this->pumpUntil(
            $pair,
            static function () use ($clientAdapter, $dataFramesBeforeUnknown): bool {
                return $clientAdapter->connection()->stats()['data_frames_received'] > $dataFramesBeforeUnknown;
            },
        );
        self::assertFalse($clientSession->isClosed());

        $serverAdapter->sendData(
            $serverSession->sessionId,
            $serverSession->sessionId,
            CapsuleCodec::encode(new Capsule(WebTransportCapsule::CLOSE_SESSION, 'ab')),
            false,
        );
        $this->pumpUntil(
            $pair,
            static fn (): bool => $clientSession->isClosed() && $serverSession->isClosed(),
        );
        self::assertTrue($clientSession->isClosed());
        self::assertFalse($clientAdapter->connection()->isFailed());
        self::assertGreaterThanOrEqual(1, $clientAdapter->connection()->stats()['rst_streams_sent']);
        self::assertGreaterThanOrEqual(1, $serverAdapter->connection()->stats()['rst_streams_received']);

        // The malformed capsule only terminates its session; the HTTP/2 connection stays usable.
        $newClientSession = $clientAdapter->openSession('example.test', '/second', [], 1_048_576, 10, 10);
        $this->pumpUntil(
            $pair,
            static function () use ($newClientSession, $serverAdapter): bool {
                $newServerSession = $serverAdapter->session($newClientSession->sessionId);

                return $newClientSession->isEstablished()
                    && $newServerSession !== null
                    && $newServerSession->isEstablished();
            },
        );
        $newServerSession = $serverAdapter->session($newClientSession->sessionId);
        self::assertNotNull($newServerSession);

        $closedByPeer = 0;
        $closeCode = null;
        $closeReason = '';
        $newClientSession->onClosed(
            static function (Http2WebTransportSession $session) use (&$closedByPeer, &$closeCode, &$closeReason): void {
                $closedByPeer++;
                $closeCode = $session->closeErrorCode();
                $closeReason = $session->closeReason();
            },
        );
        $newServerSession->close(42, 'done');
        $this->pumpUntil($pair, static fn (): bool => $newClientSession->isClosed());
        self::assertTrue($newClientSession->isClosed());
        self::assertTrue($newClientSession->isClosedByPeer());
        self::assertSame(42, $closeCode);
        self::assertSame('done', $closeReason);
        self::assertSame(1, $closedByPeer);

        $clientAdapter->connection()->close(ErrorCode::NO_ERROR, 'bye');
        $this->pumpUntil(
            $pair,
            static function () use ($serverAdapter): bool {
                return $serverAdapter->connection()->receivedGoAway() !== null
                    && $serverAdapter->connection()->isClosed();
            },
        );
        $goAway = $serverAdapter->connection()->receivedGoAway();
        self::assertNotNull($goAway);
        self::assertSame(ErrorCode::NO_ERROR->value, $goAway['errorCode']);
        self::assertSame('bye', $goAway['debugData']);
        self::assertTrue($clientAdapter->connection()->isClosed());
        self::assertGreaterThanOrEqual(1, $clientAdapter->connection()->stats()['go_away_sent']);
        self::assertGreaterThanOrEqual(1, $serverAdapter->connection()->stats()['go_away_received']);
    }

    #[Test]
    public function exchangesDatagramsAsHttpDatagramCapsulesOnConnectStream(): void
    {
        $pair = $this->createLoopbackPair();
        [$clientSession, $serverSession] = $this->establishSession($pair);

        $clientDatagrams = [];
        $serverDatagrams = [];
        $clientSession->onDatagram(
            static function (string $payload) use (&$clientDatagrams): void {
                $clientDatagrams[] = $payload;
            },
        );
        $serverSession->onDatagram(
            static function (string $payload) use ($serverSession, &$serverDatagrams): void {
                $serverDatagrams[] = $payload;
                $serverSession->sendDatagram('echo:' . $payload);
            },
        );

        $clientSession->sendDatagram('one');
        $clientSession->sendDatagram('two');

        $this->pumpUntil(
            $pair,
            static function () use (&$clientDatagrams): bool {
                return \count($clientDatagrams) === 2;
            },
        );

        self::assertSame(['one', 'two'], $serverDatagrams);
        self::assertSame(['echo:one', 'echo:two'], $clientDatagrams);
    }

    /**
     * @return array{0: Http2WebTransportAdapter, 1: Http2WebTransportAdapter}
     */
    private function createLoopbackPair(?Settings $clientSettings = null, ?Settings $serverSettings = null): array
    {
        $errno = 0;
        $errstr = '';
        $listener = \stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);

        if (!\is_resource($listener)) {
            self::fail('Unable to create loopback TCP listener: ' . $errstr);
        }

        $address = \stream_socket_get_name($listener, false);
        self::assertIsString($address);

        $clientStream = \stream_socket_client('tcp://' . $address, $errno, $errstr, 1.0);

        if (!\is_resource($clientStream)) {
            \fclose($listener);
            self::fail('Unable to connect loopback TCP client: ' . $errstr);
        }

        $serverStream = \stream_socket_accept($listener, 1.0);
        \fclose($listener);

        if (!\is_resource($serverStream)) {
            \fclose($clientStream);
            self::fail('Unable to accept loopback TCP connection');
        }

        $clientConnection = new Http2Connection(new StreamByteTransport($clientStream), false, $clientSettings);
        $serverConnection = new Http2Connection(new StreamByteTransport($serverStream), true, $serverSettings);

        return [new Http2WebTransportAdapter($clientConnection), new Http2WebTransportAdapter($serverConnection)];
    }

    /**
     * @param array{0: Http2WebTransportAdapter, 1: Http2WebTransportAdapter} $pair
     * @return array{0: Http2WebTransportSession, 1: Http2WebTransportSession}
     */
    private function establishSession(array $pair, int $initialMaxData = 1_048_576): array
    {
        [$clientAdapter, $serverAdapter] = $pair;
        $serverSession = null;
        $serverAdapter->onConnectRequest(
            static function (int $streamId, array $headers) use ($serverAdapter, &$serverSession, $initialMaxData): void {
                $serverSession = $serverAdapter->acceptSession(
                    $streamId,
                    ['x-accepted' => 'yes'],
                    200,
                    $initialMaxData,
                    100,
                    100,
                );
            },
        );

        $clientSession = $clientAdapter->openSession(
            'example.test',
            '/wt',
            ['x-client' => '1'],
            $initialMaxData,
            100,
            100,
        );

        $this->pumpUntil(
            $pair,
            static function () use ($clientSession, &$serverSession): bool {
                return $clientSession->isEstablished()
                    && $serverSession instanceof Http2WebTransportSession
                    && $serverSession->isEstablished();
            },
        );
        self::assertNotNull($serverSession);

        return [$clientSession, $serverSession];
    }

    /**
     * @param array{0: Http2WebTransportAdapter, 1: Http2WebTransportAdapter} $pair
     */
    private function pumpUntil(array $pair, callable $condition, float $timeout = 2.0): void
    {
        $deadline = \hrtime(true) + (int) ($timeout * 1_000_000_000);

        do {
            $activity = false;

            foreach ($pair as $adapter) {
                if ($adapter->pump()) {
                    $activity = true;
                }
            }

            if ($condition()) {
                return;
            }

            if (!$activity) {
                \usleep(500);
            }
        } while (\hrtime(true) < $deadline);

        self::fail('Timed out waiting for HTTP/2/WebTransport condition');
    }

    /**
     * @param list<array{0: string, 1: string}> $headers
     */
    private function headerValue(array $headers, string $name): ?string
    {
        foreach ($headers as [$headerName, $value]) {
            if (\strtolower($headerName) === \strtolower($name)) {
                return $value;
            }
        }

        return null;
    }
}
