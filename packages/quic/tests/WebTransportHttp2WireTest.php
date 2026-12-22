<?php

declare(strict_types=1);

namespace Renesans\Quic\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use Renesans\Http2\ErrorCode;
use Renesans\Http2\Flags;
use Renesans\Http2\FrameCodec;
use Renesans\Http2\Hpack\HpackEncoder;
use Renesans\Http2\Settings;
use Renesans\Quic\Http3\Capsule;
use Renesans\Quic\Http3\CapsuleCodec;
use Renesans\Quic\Http3\Http3Exception;
use Renesans\Quic\VarInt;
use Renesans\Quic\WebTransport\Http2\Http2Connection;
use Renesans\Quic\WebTransport\Http2\Http2WebTransportAdapter;
use Renesans\Quic\WebTransport\Http2\Http2WebTransportSession;
use Renesans\Quic\WebTransport\Http2\Http2WebTransportStream;
use Renesans\Quic\WebTransport\Http2\StreamByteTransport;
use Renesans\Quic\WebTransport\Http2\WebTransportHttp2Settings;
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
        $clientExtras = $this->defaultClientExtras();
        $serverExtras = $this->defaultServerExtras([
            WebTransportHttp2Settings::WT_INITIAL_MAX_DATA => 123456,
        ]);

        $pair = $this->createLoopbackPair($clientSettings, $serverSettings, $clientExtras, $serverExtras);
        [$clientAdapter, $serverAdapter] = $pair;
        $client = $clientAdapter->connection();
        $server = $serverAdapter->connection();

        self::assertFalse($client->isHandshakeComplete());
        self::assertFalse($server->isHandshakeComplete());
        $this->waitHandshake($pair);

        self::assertSame(4096, $client->peerSettings()->headerTableSize);
        self::assertSame(64, $client->peerSettings()->maxConcurrentStreams);
        self::assertSame(16384, $client->peerSettings()->initialWindowSize);
        self::assertSame(1, $client->peerSetting(WebTransportHttp2Settings::ENABLE_CONNECT_PROTOCOL));
        self::assertSame(1, $client->peerSetting(WebTransportHttp2Settings::WT_ENABLED));
        self::assertSame(123456, $client->peerSetting(WebTransportHttp2Settings::WT_INITIAL_MAX_DATA));
        self::assertSame(2048, $server->peerSettings()->headerTableSize);
        self::assertSame(32, $server->peerSettings()->maxConcurrentStreams);
        self::assertSame(65535, $server->peerSettings()->initialWindowSize);
        self::assertSame(400000, $server->peerSetting(WebTransportHttp2Settings::WT_INITIAL_MAX_STREAM_DATA_BIDI_LOCAL));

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

        // Client refuses to send CONNECT before receiving server SETTINGS.
        $freshPair = $this->createLoopbackPair();
        try {
            $freshPair[0]->openSession('example.test', '/wt');
            self::fail('Client must not create a WebTransport session before receiving server SETTINGS');
        } catch (Http3Exception) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function establishesExtendedConnectWithFragmentedHeadersOverRealHttp2Frames(): void
    {
        $pair = $this->createLoopbackPair();
        $this->waitHandshake($pair);
        [$clientAdapter, $serverAdapter] = $pair;

        $acceptedHeaders = null;
        $serverSession = null;
        $serverAdapter->onConnectRequest(
            static function (int $streamId, array $headers) use ($serverAdapter, &$acceptedHeaders, &$serverSession): void {
                $acceptedHeaders = $headers;
                $serverSession = $serverAdapter->acceptSession($streamId, ['x-accepted' => 'yes'], 200);
            },
        );

        $largeValue = \str_repeat('a', 30000);
        $clientSession = $clientAdapter->openSession(
            'example.test',
            '/wt/session',
            ['x-client' => 'one', 'x-large' => $largeValue],
        );

        $clientEstablished = $clientSession->isEstablished();
        self::assertFalse($clientEstablished);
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
    public function rejectsExtendedConnectWithNon2xxResponses(): void
    {
        $pair = $this->createLoopbackPair();
        $this->waitHandshake($pair);
        [$clientAdapter, $serverAdapter] = $pair;

        $rejected = [];
        $serverAdapter->onConnectRequest(
            static function (int $streamId, array $headers) use ($serverAdapter, &$rejected): void {
                $path = null;

                foreach ($headers as [$name, $value]) {
                    if ($name === ':path') {
                        $path = $value;
                    }
                }

                $status = match ($path) {
                    '/forbidden' => 403,
                    '/method' => 405,
                    '/busy' => 429,
                    default => 400,
                };
                $rejected[] = [$streamId, $status];
                $serverAdapter->rejectSession($streamId, $status, ['x-reason' => 'no']);
            },
        );

        foreach (['/forbidden' => 403, '/method' => 405, '/busy' => 429] as $path => $expectedStatus) {
            $session = $clientAdapter->openSession('example.test', $path, ['x-client' => 'two']);
            $this->pumpUntil(
                $pair,
                static fn (): bool => $session->isClosed(),
            );
            self::assertFalse($session->isEstablished());
            self::assertTrue($session->isClosed());
            self::assertTrue($session->isRejected());
            $lastRejected = \end($rejected);
            self::assertIsArray($lastRejected);
            self::assertSame($expectedStatus, $lastRejected[1]);
            self::assertSame([], $serverAdapter->sessions());
        }

        self::assertFalse($clientAdapter->connection()->isFailed());
        self::assertFalse($serverAdapter->connection()->isFailed());
    }

    #[Test]
    public function roundTripsMultipleLogicalBidiAndUniStreamsWithoutChildHeaders(): void
    {
        $pair = $this->createLoopbackPair();
        $this->waitHandshake($pair);
        [$clientAdapter, $serverAdapter] = $pair;
        [$clientSession, $serverSession] = $this->establishSession($pair);

        $serverData = [];
        $serverStreams = [];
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
                            if ($data !== '') {
                                $stream->write('echo:' . $data, false);
                            }

                            if ($fin) {
                                $stream->finish();
                            }
                        }
                    },
                );
            },
        );

        $clientReceived = [];
        $clientStreams = [];
        $clientSession->onStream(
            static function (Http2WebTransportStream $stream) use (&$clientStreams, &$clientReceived): void {
                $clientStreams[$stream->id()] = $stream;
                $clientReceived[$stream->id()] = ['data' => '', 'fin' => false];
                $stream->onData(
                    static function (string $data, bool $fin) use (&$clientReceived, $stream): void {
                        $clientReceived[$stream->id()]['data'] .= $data;
                        $clientReceived[$stream->id()]['fin'] = ($clientReceived[$stream->id()]['fin'] ?? false) || $fin;
                    },
                );
            },
        );

        foreach (['first', 'second'] as $payload) {
            $stream = $clientSession->openBidirectionalStream();
            $clientStreams[$stream->id()] = $stream;
            $clientReceived[$stream->id()] = ['data' => '', 'fin' => false];
            $streamId = $stream->id();
            $stream->onData(
                static function (string $data, bool $fin) use (&$clientReceived, $streamId): void {
                    $clientReceived[$streamId]['data'] .= $data;
                    $clientReceived[$streamId]['fin'] = ($clientReceived[$streamId]['fin'] ?? false) || $fin;
                },
            );
            $stream->write($payload, true);
        }

        $uni1 = $clientSession->openUnidirectionalStream();
        $uni1->write('client-uni-1', true);
        $uni2 = $clientSession->openUnidirectionalStream();
        $uni2->write('client-uni-2', true);

        $serverBidi1 = $serverSession->openBidirectionalStream();
        $serverBidi1->write('server-bidi-1', true);
        $serverBidi2 = $serverSession->openBidirectionalStream();
        $serverBidi2->write('server-bidi-2', true);
        $serverUni1 = $serverSession->openUnidirectionalStream();
        $serverUni1->write('server-uni-1', true);
        $serverUni2 = $serverSession->openUnidirectionalStream();
        $serverUni2->write('server-uni-2', true);

        self::assertSame([0, 4], \array_keys(\array_filter($clientStreams, static fn (int $id): bool => $id % 4 === 0, \ARRAY_FILTER_USE_KEY)));
        self::assertSame(2, $uni1->id());
        self::assertSame(6, $uni2->id());
        self::assertSame(1, $serverBidi1->id());
        self::assertSame(5, $serverBidi2->id());
        self::assertSame(3, $serverUni1->id());
        self::assertSame(7, $serverUni2->id());

        $this->pumpUntil(
            $pair,
            static function () use (&$clientReceived, &$serverData): bool {
                if (\count($serverData) < 8) {
                    return false;
                }

                foreach ([0, 4] as $streamId) {
                    if (($clientReceived[$streamId]['fin'] ?? false) !== true) {
                        return false;
                    }
                }

                foreach ([1, 3, 5, 7] as $streamId) {
                    if (($clientReceived[$streamId]['fin'] ?? false) !== true) {
                        return false;
                    }
                }

                return true;
            },
        );

        self::assertSame('echo:first', $clientReceived[0]['data']);
        self::assertSame('echo:second', $clientReceived[4]['data']);
        self::assertSame('server-bidi-1', $clientReceived[1]['data']);
        self::assertSame('server-bidi-2', $clientReceived[5]['data']);
        self::assertSame('server-uni-1', $clientReceived[3]['data']);
        self::assertSame('server-uni-2', $clientReceived[7]['data']);
        self::assertFalse($clientStreams[3]->canWrite());
        self::assertTrue($clientStreams[3]->canRead());
        self::assertTrue($serverStreams[2]->canRead());
        self::assertFalse($serverStreams[2]->canWrite());

        // Only the single CONNECT request/response carried HTTP/2 HEADERS.
        self::assertSame(1, $clientAdapter->connection()->stats()['header_frames_sent']);
        self::assertSame(1, $serverAdapter->connection()->stats()['header_frames_sent']);
        self::assertFalse((new ReflectionClass(Http2WebTransportAdapter::class))->hasConstant('HEADER_SESSION_ID'));
        self::assertFalse((new ReflectionClass(Http2WebTransportAdapter::class))->hasConstant('HEADER_STREAM_TYPE'));

        $clientStreamsProp = new ReflectionProperty(Http2Connection::class, 'streams');
        self::assertCount(1, $clientStreamsProp->getValue($clientAdapter->connection()));
        self::assertCount(1, $clientStreamsProp->getValue($serverAdapter->connection()));
        self::assertSame($clientSession->sessionId, $serverSession->sessionId);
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
        $this->waitHandshake($pair);
        [$clientSession, $serverSession] = $this->establishSession($pair);

        $serverReceived = '';
        $serverFinished = false;
        $serverSession->onStream(
            static function (Http2WebTransportStream $stream) use (&$serverReceived, &$serverFinished): void {
                $stream->onData(
                    static function (string $data, bool $fin) use ($stream, &$serverReceived, &$serverFinished): void {
                        $serverReceived .= $data;

                        if ($fin) {
                            $serverFinished = true;
                            $stream->write($serverReceived, true);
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

        self::assertTrue($serverFinished);
        self::assertSame($payload, $serverReceived);
        self::assertSame($payload, $received);
        self::assertTrue($stream->isRemoteFinished());

        $clientStats = $pair[0]->connection()->stats();
        $serverStats = $pair[1]->connection()->stats();
        self::assertGreaterThan(10, $clientStats['data_frames_sent']);
        self::assertGreaterThan(0, $clientStats['window_updates_received']);
        self::assertGreaterThan(0, $clientStats['window_updates_sent']);
        self::assertGreaterThanOrEqual(200000, $clientStats['data_payload_bytes_sent']);
        self::assertGreaterThan(0, $serverStats['window_updates_sent']);
        self::assertGreaterThan(0, $serverStats['window_updates_received']);
        self::assertGreaterThan(10, $serverStats['data_frames_received']);
        self::assertGreaterThanOrEqual(200000, $serverStats['data_payload_bytes_received']);
    }

    #[Test]
    public function propagatesResetsDrainCloseAndGoAway(): void
    {
        $pair = $this->createLoopbackPair();
        $this->waitHandshake($pair);
        [$clientAdapter, $serverAdapter] = $pair;
        [$clientSession, $serverSession] = $this->establishSession($pair);

        $serverStreams = [];
        $serverData = [];
        $serverSession->onStream(
            static function (Http2WebTransportStream $stream) use (&$serverStreams, &$serverData): void {
                $serverStreams[$stream->id()] = $stream;
                $stream->onData(static function (string $data, bool $fin) use ($stream, &$serverData): void {
                    $serverData[] = [$stream->id(), $data, $fin];
                });
            },
        );

        $clientStream = $clientSession->openBidirectionalStream();
        self::assertSame(0, $clientStream->id());
        $clientStream->write('abc');
        $this->pumpUntil($pair, static function () use (&$serverStreams): bool {
            return isset($serverStreams[0]);
        });
        $serverStream = $serverStreams[0];

        $clientStream->reset(4242);
        $serverResets = [];
        $serverStream->onReset(static function (int $errorCode, int $reliableSize) use (&$serverResets): void {
            $serverResets[] = [$errorCode, $reliableSize];
        });
        $this->pumpUntil($pair, static function () use (&$serverResets): bool {
            return $serverResets !== [];
        });
        self::assertSame([[4242, 3]], $serverResets);
        self::assertTrue($serverStream->isReset());
        self::assertSame(4242, $serverStream->resetErrorCode());
        self::assertSame(3, $serverStream->resetReliableSize());
        self::assertContains([0, 'abc', false], $serverData);

        $secondClientStream = $clientSession->openBidirectionalStream();
        $secondServerStream = null;
        $serverSession->onStream(static function (Http2WebTransportStream $stream) use (&$secondServerStream): void {
            if ($stream->id() === 4) {
                $secondServerStream = $stream;
            }
        });
        $secondClientResets = [];
        $secondClientStream->onReset(static function (int $errorCode, int $reliableSize) use (&$secondClientResets): void {
            $secondClientResets[] = [$errorCode, $reliableSize];
        });
        $secondClientStream->write('open');
        $this->pumpUntil($pair, static function () use (&$secondServerStream): bool {
            return $secondServerStream !== null;
        });
        self::assertNotNull($secondServerStream);
        $secondServerStream->write('xyz');
        $secondServerStream->reset(77);
        $this->pumpUntil($pair, static function () use (&$secondClientResets): bool {
            return $secondClientResets !== [];
        });
        self::assertSame([[77, 3]], $secondClientResets);

        // Malformed reset for unknown stream closes only this session.
        $pair2 = $this->createLoopbackPair();
        $this->waitHandshake($pair2);
        [$clientAdapter2, $serverAdapter2] = $pair2;
        [$clientSession2, $serverSession2] = $this->establishSession($pair2);
        $clientAdapter2->sendData(
            $clientSession2->sessionId,
            $clientSession2->sessionId,
            CapsuleCodec::encode(new Capsule(
                WebTransportCapsule::RESET_STREAM,
                VarInt::encode(100) . VarInt::encode(1) . VarInt::encode(0),
            )),
            false,
        );
        $this->pumpUntil($pair2, static fn (): bool => $serverSession2->isClosed());
        self::assertSame(
            WebTransportHttp2Settings::WT_STREAM_STATE_ERROR,
            $serverSession2->protocolErrorCode(),
        );
        self::assertFalse($serverAdapter2->connection()->isFailed());
        self::assertFalse($clientAdapter2->connection()->isFailed());

        // Drain keeps the session usable; close propagates code/reason.
        $clientDraining = 0;
        $clientSession->onDraining(static function () use (&$clientDraining): void {
            $clientDraining++;
        });
        $serverSession->drain(9, 'grace');
        $this->pumpUntil($pair, static fn (): bool => $clientSession->isDraining());
        self::assertSame(1, $clientDraining);
        self::assertNull($clientSession->drainErrorCode());
        self::assertSame('', $clientSession->drainReason());

        $drainStream = $clientSession->openBidirectionalStream();
        self::assertSame(8, $drainStream->id());
        $drainStream->write('still-usable');
        $this->pumpUntil(
            $pair,
            static function () use (&$serverData): bool {
                foreach ($serverData as $record) {
                    if ($record[0] === 8 && $record[1] === 'still-usable') {
                        return true;
                    }
                }

                return false;
            },
        );

        $closedByPeer = 0;
        $closeCode = null;
        $closeReason = '';
        $clientSession->onClosed(
            static function (Http2WebTransportSession $session) use (&$closedByPeer, &$closeCode, &$closeReason): void {
                $closedByPeer++;
                $closeCode = $session->closeErrorCode();
                $closeReason = $session->closeReason();
            },
        );
        $serverSession->close(42, 'done');
        $this->pumpUntil(
            $pair,
            static function () use ($clientSession, $serverSession): bool {
                return $clientSession->isClosed() && $serverSession->isClosed();
            },
        );
        self::assertTrue($clientSession->isClosedByPeer());
        self::assertSame(42, $closeCode);
        self::assertSame('done', $closeReason);
        self::assertSame(1, $closedByPeer);
        self::assertSame([], $clientAdapter->sessions());
        self::assertSame([], $serverAdapter->sessions());

        // Same HTTP/2 connection accepts a new session after close.
        $newPair = [$clientAdapter, $serverAdapter];
        $newClientSession = $clientAdapter->openSession('example.test', '/second', [], 1_048_576, 10, 10);
        $this->pumpUntil(
            $pair,
            static function () use ($newClientSession, $serverAdapter): bool {
                $newServerSession = $serverAdapter->session($newClientSession->sessionId);

                return $newClientSession->isEstablished()
                    && $newServerSession !== null
                    && $newServerSession->isEstablished()
                    && !$newServerSession->isClosed();
            },
        );
        self::assertTrue($newClientSession->isEstablished());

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
        $this->waitHandshake($pair);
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

    #[Test]
    public function mergesWebTransportInitHeaderWithSettingsAndRejectsMalformedHeader(): void
    {
        $clientExtras = $this->defaultClientExtras([
            WebTransportHttp2Settings::WT_INITIAL_MAX_STREAM_DATA_UNI => 100,
            WebTransportHttp2Settings::WT_INITIAL_MAX_STREAM_DATA_BIDI_LOCAL => 200,
            WebTransportHttp2Settings::WT_INITIAL_MAX_STREAM_DATA_BIDI_REMOTE => 300,
        ]);
        $serverExtras = $this->defaultServerExtras([
            WebTransportHttp2Settings::WT_INITIAL_MAX_STREAM_DATA_UNI => 150,
            WebTransportHttp2Settings::WT_INITIAL_MAX_STREAM_DATA_BIDI_LOCAL => 250,
            WebTransportHttp2Settings::WT_INITIAL_MAX_STREAM_DATA_BIDI_REMOTE => 350,
        ]);
        $pair = $this->createLoopbackPair(null, null, $clientExtras, $serverExtras);
        $this->waitHandshake($pair);
        [$clientAdapter, $serverAdapter] = $pair;

        $serverSession = null;
        $serverAdapter->onConnectRequest(
            static function (int $streamId, array $headers) use ($serverAdapter, &$serverSession): void {
                $serverSession = $serverAdapter->acceptSession(
                    $streamId,
                    ['webtransport-init' => 'u=600, bl=700, br=800, unknown=1'],
                    200,
                );
            },
        );
        $clientSession = $clientAdapter->openSession(
            'example.test',
            '/wt',
            ['webtransport-init' => 'u=500, bl=100, br=400, x=ignored'],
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

        // Server sends to the client using max(client SETTINGS, client request header).
        self::assertSame(500, $serverSession->sendMaxStreamData(true, false));
        self::assertSame(400, $serverSession->sendMaxStreamData(false, true));
        self::assertSame(200, $serverSession->sendMaxStreamData(false, false));

        // Client sends to the server using max(server SETTINGS, server response header).
        self::assertSame(600, $clientSession->sendMaxStreamData(true, false));
        self::assertSame(800, $clientSession->sendMaxStreamData(false, true));
        self::assertSame(700, $clientSession->sendMaxStreamData(false, false));

        // Raw client sends malformed WebTransport-Init and receives a 4xx response.
        [$rawClient, $rawServer] = $this->createLoopbackConnections();
        $rawServerAdapter = new Http2WebTransportAdapter($rawServer);
        $requests = 0;
        $rawServerAdapter->onConnectRequest(static function () use (&$requests): void {
            $requests++;
        });
        $rawPair = [$rawClient, $rawServer];
        $headersSeen = self::emptyHeadersSeen();
        $rawClient->onHeaders(static function (int $streamId, array $headers, bool $endStream) use (&$headersSeen): void {
            $headersSeen[] = [$streamId, $headers, $endStream];
        });
        $this->pumpUntil($rawPair, static fn (): bool => $rawClient->isHandshakeComplete() && $rawServer->isHandshakeComplete());
        $rawStreamId = $rawClient->openStream();
        $rawClient->sendHeaders(
            $rawStreamId,
            Http2WebTransportSession::connectHeaders('example.test', '/bad', ['webtransport-init' => 'u=oops']),
            false,
        );
        $this->pumpUntil($rawPair, static function () use (&$headersSeen): bool {
            return $headersSeen !== [];
        });
        self::assertSame(0, $requests);
        self::assertCount(1, $headersSeen);
        self::assertSame($rawStreamId, $headersSeen[0][0]);
        self::assertTrue($headersSeen[0][2]);
        self::assertSame('400', $this->headerValue($headersSeen[0][1], ':status'));
        self::assertSame([], $rawServerAdapter->sessions());

        // Non-WebTransport resource returns 405.
        $rawStream2 = $rawClient->openStream();
        $headersSeen = self::emptyHeadersSeen();
        $rawClient->sendHeaders(
            $rawStream2,
            [
                [':method', 'GET'],
                [':scheme', 'https'],
                [':authority', 'example.test'],
                [':path', '/not-wt'],
            ],
            false,
        );
        $this->pumpUntil($rawPair, static function () use (&$headersSeen): bool {
            return $headersSeen !== [];
        });
        self::assertSame('405', $this->headerValue($headersSeen[0][1], ':status'));
        self::assertTrue($headersSeen[0][2]);
        self::assertFalse($rawServer->isFailed());
    }

    #[Test]
    public function enforcesStreamStateStopSendingAndFlowControlErrorsOnWire(): void
    {
        // STOP_SENDING triggers WT_RESET_STREAM and duplicate STOP_SENDING is a session error.
        $pair = $this->createLoopbackPair();
        $this->waitHandshake($pair);
        [$clientAdapter, $serverAdapter] = $pair;
        [$clientSession, $serverSession] = $this->establishSession($pair);
        $serverStream = null;
        $serverReset = null;
        $serverSession->onStream(static function (Http2WebTransportStream $stream) use (&$serverStream, &$serverReset): void {
            $serverStream = $stream;
            $stream->onReset(static function (int $errorCode, int $reliableSize) use (&$serverReset): void {
                $serverReset = [$errorCode, $reliableSize];
            });
        });
        $clientStream = $clientSession->openBidirectionalStream();
        $clientStream->write('data');
        $this->pumpUntil($pair, static function () use (&$serverStream): bool {
            return $serverStream !== null;
        });
        self::assertNotNull($serverStream);
        $serverStream->stopSending(55);
        $this->pumpUntil($pair, static function () use (&$serverReset, $clientStream): bool {
            return $serverReset !== null && $clientStream->isLocalReset();
        });
        self::assertSame([55, 4], $serverReset);
        self::assertTrue($serverStream->hasSentStopSending());

        // WT_MAX_STREAM_DATA received after STOP_SENDING -> WT_STREAM_STATE_ERROR.
        $serverAdapter->sendData(
            $serverSession->sessionId,
            $serverSession->sessionId,
            CapsuleCodec::encode(new Capsule(
                WebTransportCapsule::MAX_STREAM_DATA,
                VarInt::encode(0) . VarInt::encode(999999),
            )),
            false,
        );
        $this->pumpUntil($pair, static fn (): bool => $clientSession->isClosed());
        self::assertSame(
            WebTransportHttp2Settings::WT_STREAM_STATE_ERROR,
            $clientSession->protocolErrorCode(),
        );
        self::assertFalse($clientAdapter->connection()->isFailed());

        // Duplicate STOP_SENDING is also WT_STREAM_STATE_ERROR.
        $pairDup = $this->createLoopbackPair();
        $this->waitHandshake($pairDup);
        [$clientAdapterDup, $serverAdapterDup] = $pairDup;
        [$clientSessionDup, $serverSessionDup] = $this->establishSession($pairDup);
        $dupServerStream = null;
        $dupClientStream = $clientSessionDup->openBidirectionalStream();
        $dupClientStream->onReset(static function (): void {
        });
        $serverSessionDup->onStream(static function (Http2WebTransportStream $stream) use (&$dupServerStream): void {
            $dupServerStream = $stream;
        });
        $dupClientStream->write('data');
        $this->pumpUntil($pairDup, static function () use (&$dupServerStream): bool {
            return $dupServerStream !== null;
        });
        self::assertNotNull($dupServerStream);
        $dupServerStream->stopSending(55);
        $this->pumpUntil($pairDup, static function () use ($dupClientStream): bool {
            return $dupClientStream->hasReceivedStopSending();
        });
        $serverAdapterDup->sendData(
            $serverSessionDup->sessionId,
            $serverSessionDup->sessionId,
            CapsuleCodec::encode(new Capsule(
                WebTransportCapsule::STOP_SENDING,
                VarInt::encode(0) . VarInt::encode(1),
            )),
            false,
        );
        $this->pumpUntil($pairDup, static fn (): bool => $clientSessionDup->isClosed());
        self::assertSame(
            WebTransportHttp2Settings::WT_STREAM_STATE_ERROR,
            $clientSessionDup->protocolErrorCode(),
        );
        self::assertFalse($clientAdapterDup->connection()->isFailed());

        // Invalid stream direction (data on a peer-local uni stream) -> WT_STREAM_STATE_ERROR.
        $pair2 = $this->createLoopbackPair();
        $this->waitHandshake($pair2);
        [$clientAdapter2, $serverAdapter2] = $pair2;
        [$clientSession2, $serverSession2] = $this->establishSession($pair2);
        $clientAdapter2->sendData(
            $clientSession2->sessionId,
            $clientSession2->sessionId,
            CapsuleCodec::encode(new Capsule(
                WebTransportCapsule::STREAM,
                VarInt::encode(3) . 'bad',
            )),
            false,
        );
        $this->pumpUntil($pair2, static fn (): bool => $serverSession2->isClosed());
        self::assertSame(
            WebTransportHttp2Settings::WT_STREAM_STATE_ERROR,
            $serverSession2->protocolErrorCode(),
        );

        // Over-limit remote stream opening -> WT_FLOW_CONTROL_ERROR.
        $limitedServerExtras = $this->defaultServerExtras([
            WebTransportHttp2Settings::WT_INITIAL_MAX_STREAMS_BIDI => 1,
        ]);
        $pair3 = $this->createLoopbackPair(null, null, null, $limitedServerExtras);
        $this->waitHandshake($pair3);
        [$clientAdapter3, $serverAdapter3] = $pair3;
        [$clientSession3, $serverSession3] = $this->establishSession($pair3);
        $clientAdapter3->sendData(
            $clientSession3->sessionId,
            $clientSession3->sessionId,
            CapsuleCodec::encode(new Capsule(
                WebTransportCapsule::STREAM_FIN,
                VarInt::encode(4) . 'x',
            )),
            false,
        );
        $this->pumpUntil($pair3, static fn (): bool => $serverSession3->isClosed());
        self::assertSame(
            WebTransportHttp2Settings::WT_FLOW_CONTROL_ERROR,
            $serverSession3->protocolErrorCode(),
        );

        // Non-increasing WT_MAX_DATA / WT_MAX_STREAMS / WT_MAX_STREAM_DATA -> WT_FLOW_CONTROL_ERROR.
        foreach ([
            new Capsule(WebTransportCapsule::MAX_DATA, VarInt::encode(0)),
            new Capsule(WebTransportCapsule::MAX_STREAMS_BIDI, VarInt::encode(0)),
        ] as $badCapsule) {
            $pair4 = $this->createLoopbackPair();
            $this->waitHandshake($pair4);
            [$clientAdapter4, $serverAdapter4] = $pair4;
            [$clientSession4, $serverSession4] = $this->establishSession($pair4);
            $clientAdapter4->sendData(
                $clientSession4->sessionId,
                $clientSession4->sessionId,
                CapsuleCodec::encode($badCapsule),
                false,
            );
            $this->pumpUntil($pair4, static fn (): bool => $serverSession4->isClosed());
            self::assertSame(
                WebTransportHttp2Settings::WT_FLOW_CONTROL_ERROR,
                $serverSession4->protocolErrorCode(),
            );
            self::assertFalse($serverAdapter4->connection()->isFailed());
        }

        // WT_RESET_STREAM with mismatched reliable size -> WT_STREAM_STATE_ERROR;
        // WT_RESET_STREAM for an unknown/already closed stream is also a state error.
        foreach (['mismatch', 'unknown', 'after_close'] as $mode) {
            $pairR = $this->createLoopbackPair();
            $this->waitHandshake($pairR);
            [$clientAdapterR, $serverAdapterR] = $pairR;
            [$clientSessionR, $serverSessionR] = $this->establishSession($pairR);

            if ($mode === 'mismatch') {
                $streamR = $clientSessionR->openBidirectionalStream();
                $streamR->write('abc');
                $this->pumpUntil($pairR, static fn (): bool => $serverSessionR->receivedStream(0) !== null);
                $reliableSize = 99;
                $targetStreamId = 0;
            } elseif ($mode === 'after_close') {
                $streamR = $clientSessionR->openBidirectionalStream();
                $streamR->write('x', true);
                $this->pumpUntil($pairR, static fn (): bool => $serverSessionR->receivedStream(0) !== null);
                $reliableSize = 1;
                $targetStreamId = 0;
            } else {
                $reliableSize = 0;
                $targetStreamId = 100;
            }

            $clientAdapterR->sendData(
                $clientSessionR->sessionId,
                $clientSessionR->sessionId,
                CapsuleCodec::encode(new Capsule(
                    WebTransportCapsule::RESET_STREAM,
                    VarInt::encode($targetStreamId) . VarInt::encode(1) . VarInt::encode($reliableSize),
                )),
                false,
            );
            $this->pumpUntil($pairR, static fn (): bool => $serverSessionR->isClosed());
            self::assertSame(
                WebTransportHttp2Settings::WT_STREAM_STATE_ERROR,
                $serverSessionR->protocolErrorCode(),
            );
            self::assertFalse($serverAdapterR->connection()->isFailed());
        }

        $pair5 = $this->createLoopbackPair();
        $this->waitHandshake($pair5);
        [$clientAdapter5, $serverAdapter5] = $pair5;
        [$clientSession5, $serverSession5] = $this->establishSession($pair5);
        $stream5 = $clientSession5->openBidirectionalStream();
        $stream5->write('a');
        $this->pumpUntil($pair5, static fn (): bool => $serverSession5->receivedStream(0) !== null);
        $clientAdapter5->sendData(
            $clientSession5->sessionId,
            $clientSession5->sessionId,
            CapsuleCodec::encode(new Capsule(
                WebTransportCapsule::MAX_STREAM_DATA,
                VarInt::encode(0) . VarInt::encode(0),
            )),
            false,
        );
        $this->pumpUntil($pair5, static fn (): bool => $serverSession5->isClosed());
        self::assertSame(
            WebTransportHttp2Settings::WT_FLOW_CONTROL_ERROR,
            $serverSession5->protocolErrorCode(),
        );
    }

    #[Test]
    public function opensSkippedImplicitStreamsAndEmptyFinStreams(): void
    {
        $serverExtras = $this->defaultServerExtras([
            WebTransportHttp2Settings::WT_INITIAL_MAX_STREAMS_BIDI => 3,
        ]);
        $pair = $this->createLoopbackPair(null, null, null, $serverExtras);
        $this->waitHandshake($pair);
        [$clientAdapter, $serverAdapter] = $pair;
        [$clientSession, $serverSession] = $this->establishSession($pair);

        $streamIds = [];
        $received = [];
        $serverSession->onStream(static function (Http2WebTransportStream $stream) use (&$streamIds, &$received): void {
            $streamIds[] = $stream->id();
            $stream->onData(static function (string $data, bool $fin) use ($stream, &$received): void {
                $received[$stream->id()] = [$data, $fin];
            });
        });

        // Sending stream 8 implicitly opens 0, 4, and 8 (3 streams within limit).
        $clientAdapter->sendData(
            $clientSession->sessionId,
            $clientSession->sessionId,
            CapsuleCodec::encode(new Capsule(
                WebTransportCapsule::STREAM_FIN,
                VarInt::encode(8) . 'skipped',
            )),
            false,
        );
        $this->pumpUntil($pair, static fn (): bool => $serverSession->receivedStream(8) !== null);
        self::assertSame([0, 4, 8], $streamIds);
        self::assertSame(['skipped', true], $received[8]);

        // Empty FIN-only stream opens and immediately finishes the stream.
        $emptyRemoteStream = null;
        $serverSession->onStream(static function (Http2WebTransportStream $stream) use (&$emptyRemoteStream): void {
            if ($stream->id() === 2) {
                $emptyRemoteStream = $stream;
            }
        });
        $clientUniFin = $clientSession->openUnidirectionalStream();
        $clientUniFin->finish();
        $this->pumpUntil(
            $pair,
            static function () use (&$emptyRemoteStream): bool {
                return $emptyRemoteStream !== null && $emptyRemoteStream->isRemoteFinished();
            },
        );
        self::assertNotNull($emptyRemoteStream);
        self::assertTrue($emptyRemoteStream->isRemoteFinished());
        self::assertTrue($emptyRemoteStream->canRead());
        self::assertFalse($emptyRemoteStream->canWrite());

        $clientFinEvents = [];
        $clientSession->onStream(static function (Http2WebTransportStream $stream) use (&$clientFinEvents): void {
            $stream->onData(static function (string $data, bool $fin) use ($stream, &$clientFinEvents): void {
                $clientFinEvents[] = [$stream->id(), $data, $fin];
            });
        });
        $serverEmpty = $serverSession->openUnidirectionalStream();
        $serverEmpty->finish();
        $this->pumpUntil($pair, static function () use (&$clientFinEvents): bool {
            return $clientFinEvents !== [];
        });
        self::assertSame([[3, '', true]], $clientFinEvents);
    }

    #[Test]
    public function validatesCloseSessionPayloadsOnWire(): void
    {
        $invalidPayloads = [
            \pack('N', 1) . "\xFF",
            \pack('N', 1) . \str_repeat('a', 1025),
            'ab',
        ];

        foreach ($invalidPayloads as $payload) {
            $pair = $this->createLoopbackPair();
            $this->waitHandshake($pair);
            [$clientAdapter, $serverAdapter] = $pair;
            [$clientSession, $serverSession] = $this->establishSession($pair);
            $clientAdapter->sendData(
                $clientSession->sessionId,
                $clientSession->sessionId,
                CapsuleCodec::encode(new Capsule(WebTransportCapsule::CLOSE_SESSION, $payload)),
                false,
            );
            $this->pumpUntil($pair, static fn (): bool => $serverSession->isClosed());
            self::assertSame(WebTransportHttp2Settings::WT_ERROR, $serverSession->protocolErrorCode());
            self::assertFalse($serverAdapter->connection()->isFailed());
        }

        // A malformed session only terminates its CONNECT stream; connection stays usable.
        $pair = $this->createLoopbackPair();
        $this->waitHandshake($pair);
        [$clientAdapter, $serverAdapter] = $pair;
        [$clientSession, $serverSession] = $this->establishSession($pair);
        $clientAdapter->sendData(
            $clientSession->sessionId,
            $clientSession->sessionId,
            CapsuleCodec::encode(new Capsule(WebTransportCapsule::PADDING, "\xFF\x01"))
                . CapsuleCodec::encode(new Capsule(0xDEADBEEF, 'unknown'))
                . CapsuleCodec::encode(new Capsule(WebTransportCapsule::RESET_STREAM, 'short')),
            false,
        );
        $this->pumpUntil($pair, static fn (): bool => $serverSession->isClosed());
        self::assertFalse($clientAdapter->connection()->isFailed());
        self::assertFalse($serverAdapter->connection()->isFailed());

        $clientSession2 = $clientAdapter->openSession('example.test', '/again');
        $this->pumpUntil(
            $pair,
            static function () use ($clientSession2, $serverAdapter): bool {
                $serverSession2 = $serverAdapter->session($clientSession2->sessionId);

                return $clientSession2->isEstablished()
                    && $serverSession2 instanceof Http2WebTransportSession
                    && $serverSession2->isEstablished();
            },
        );
        self::assertNotNull($serverAdapter->session($clientSession2->sessionId));
    }

    #[Test]
    public function handlesInformationalResponsesAndRejects101(): void
    {
        $pair = $this->createLoopbackPair();
        $this->waitHandshake($pair);
        [$clientAdapter, $serverAdapter] = $pair;
        unset($serverAdapter);

        // Raw server peer sends 103 then 200 for the single CONNECT stream.
        [$clientConnection, $serverConnection] = $this->createLoopbackConnections();
        $clientAdapter2 = new Http2WebTransportAdapter($clientConnection);
        $interimSent = false;
        $serverConnection->onHeaders(
            static function (int $streamId, array $headers) use ($serverConnection, &$interimSent): void {
                if (($headers[0][0] ?? '') === '' || $interimSent) {
                    return;
                }

                $interimSent = true;
                $serverConnection->sendHeaders($streamId, [[':status', '103'], ['link', '</a.css>; rel=preload']], false);
                $serverConnection->sendHeaders($streamId, [[':status', '200']], false);
            },
        );
        $pair2 = [$clientAdapter2, $serverConnection];
        $this->pumpUntil(
            $pair2,
            static fn (): bool => $clientConnection->isHandshakeComplete() && $serverConnection->isHandshakeComplete(),
        );
        $session = $clientAdapter2->openSession('example.test', '/wt');
        $this->pumpUntil($pair2, static fn (): bool => $session->isEstablished());
        self::assertTrue($session->isEstablished());
        self::assertFalse($session->isClosed());
        self::assertFalse($session->isRejected());

        // 101 Switching Protocols must be rejected by HTTP/2.
        [$clientConnection3, $serverConnection3] = $this->createLoopbackConnections();
        $clientAdapter3 = new Http2WebTransportAdapter($clientConnection3);
        $serverConnection3->onHeaders(
            static function (int $streamId, array $headers) use ($serverConnection3): void {
                $serverConnection3->sendHeaders($streamId, [[':status', '101']], false);
            },
        );
        $pair3 = [$clientAdapter3, $serverConnection3];
        $this->pumpUntil(
            $pair3,
            static fn (): bool => $clientConnection3->isHandshakeComplete() && $serverConnection3->isHandshakeComplete(),
        );
        $switching = $clientAdapter3->openSession('example.test', '/wt');
        $this->pumpUntil($pair3, static fn (): bool => $switching->isClosed());
        self::assertFalse($switching->isEstablished());
        self::assertFalse($clientConnection3->isFailed());
        self::assertGreaterThanOrEqual(1, $clientConnection3->stats()['rst_streams_sent']);
    }

    #[Test]
    public function cleanEndStreamWithoutCloseCapsuleIsCleanClose(): void
    {
        $pair = $this->createLoopbackPair();
        $this->waitHandshake($pair);
        [$clientAdapter, $serverAdapter] = $pair;
        [$clientSession, $serverSession] = $this->establishSession($pair);

        $clientAdapter->sendData(
            $clientSession->sessionId,
            $clientSession->sessionId,
            '',
            true,
        );
        $this->pumpUntil(
            $pair,
            static function () use ($clientSession, $serverSession): bool {
                return $clientSession->isClosed() && $serverSession->isClosed();
            },
        );
        self::assertSame(0, $serverSession->closeErrorCode());
        self::assertSame('', $serverSession->closeReason());
        self::assertTrue($serverSession->isClosedByPeer());
        self::assertSame(0, $clientSession->closeErrorCode());
        self::assertSame('', $clientSession->closeReason());
        self::assertSame([], $serverAdapter->sessions());
        self::assertFalse($clientAdapter->connection()->isFailed());
        self::assertFalse($serverAdapter->connection()->isFailed());
    }

    /**
     * @param array<int, int> $overrides
     * @return array<int, int>
     */
    private function defaultClientExtras(array $overrides = []): array
    {
        return \array_replace([
            WebTransportHttp2Settings::WT_INITIAL_MAX_DATA => 1_048_576,
            WebTransportHttp2Settings::WT_INITIAL_MAX_STREAMS_UNI => 100,
            WebTransportHttp2Settings::WT_INITIAL_MAX_STREAMS_BIDI => 100,
            WebTransportHttp2Settings::WT_INITIAL_MAX_STREAM_DATA_UNI => 400000,
            WebTransportHttp2Settings::WT_INITIAL_MAX_STREAM_DATA_BIDI_LOCAL => 400000,
            WebTransportHttp2Settings::WT_INITIAL_MAX_STREAM_DATA_BIDI_REMOTE => 400000,
        ], $overrides);
    }

    /**
     * @param array<int, int> $overrides
     * @return array<int, int>
     */
    private function defaultServerExtras(array $overrides = []): array
    {
        return WebTransportHttp2Settings::webTransportServerExtras(\array_replace([
            WebTransportHttp2Settings::WT_INITIAL_MAX_DATA => 1_048_576,
            WebTransportHttp2Settings::WT_INITIAL_MAX_STREAMS_UNI => 100,
            WebTransportHttp2Settings::WT_INITIAL_MAX_STREAMS_BIDI => 100,
            WebTransportHttp2Settings::WT_INITIAL_MAX_STREAM_DATA_UNI => 400000,
            WebTransportHttp2Settings::WT_INITIAL_MAX_STREAM_DATA_BIDI_LOCAL => 400000,
            WebTransportHttp2Settings::WT_INITIAL_MAX_STREAM_DATA_BIDI_REMOTE => 400000,
        ], $overrides));
    }

    /**
     * @param array<int, int>|null $clientExtras
     * @param array<int, int>|null $serverExtras
     * @return array{0: Http2WebTransportAdapter, 1: Http2WebTransportAdapter}
     */
    private function createLoopbackPair(
        ?Settings $clientSettings = null,
        ?Settings $serverSettings = null,
        ?array $clientExtras = null,
        ?array $serverExtras = null,
    ): array {
        [$clientConnection, $serverConnection] = $this->createLoopbackConnections(
            $clientSettings,
            $serverSettings,
            $clientExtras,
            $serverExtras,
        );

        return [new Http2WebTransportAdapter($clientConnection), new Http2WebTransportAdapter($serverConnection)];
    }

    /**
     * @param array<int, int>|null $clientExtras
     * @param array<int, int>|null $serverExtras
     * @return array{0: Http2Connection, 1: Http2Connection}
     */
    private function createLoopbackConnections(
        ?Settings $clientSettings = null,
        ?Settings $serverSettings = null,
        ?array $clientExtras = null,
        ?array $serverExtras = null,
    ): array {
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

        $clientConnection = new Http2Connection(
            new StreamByteTransport($clientStream),
            false,
            $clientSettings,
            extraSettings: $clientExtras ?? $this->defaultClientExtras(),
        );
        $serverConnection = new Http2Connection(
            new StreamByteTransport($serverStream),
            true,
            $serverSettings,
            extraSettings: $serverExtras ?? $this->defaultServerExtras(),
        );

        return [$clientConnection, $serverConnection];
    }

    /**
     * @param array{0: Http2WebTransportAdapter, 1: Http2WebTransportAdapter} $pair
     */
    private function waitHandshake(array $pair): void
    {
        $this->pumpUntil(
            $pair,
            static fn (): bool => $pair[0]->connection()->isHandshakeComplete()
                && $pair[1]->connection()->isHandshakeComplete(),
        );
    }

    /**
     * @param array{0: Http2WebTransportAdapter, 1: Http2WebTransportAdapter} $pair
     * @return array{0: Http2WebTransportSession, 1: Http2WebTransportSession}
     */
    private function establishSession(array $pair, ?int $initialMaxData = null): array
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
                );
            },
        );

        $clientSession = $clientAdapter->openSession(
            'example.test',
            '/wt',
            ['x-client' => '1'],
            $initialMaxData,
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
     * @return list<array{0: int, 1: list<array{0: string, 1: string}>, 2: bool}>
     */
    private static function emptyHeadersSeen(): array
    {
        return [];
    }

    /**
     * @param array{0: mixed, 1: mixed}|array<int, mixed> $targets
     */
    private function pumpUntil(array $targets, callable $condition, float $timeout = 2.0): void
    {
        $deadline = \hrtime(true) + (int) ($timeout * 1_000_000_000);

        do {
            $activity = false;

            foreach ($targets as $target) {
                if (\is_object($target) && \method_exists($target, 'pump')) {
                    if ($target->pump()) {
                        $activity = true;
                    }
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
    /**
     * @param array<array-key, mixed> $headers
     */
    private function headerValue(array $headers, string $name): ?string
    {
        foreach ($headers as $header) {
            if (!\is_array($header) || !\array_key_exists(0, $header) || !\array_key_exists(1, $header)) {
                continue;
            }

            $headerName = $header[0];
            $value = $header[1];

            if (!\is_string($headerName) || !\is_string($value)) {
                continue;
            }

            if (\strtolower($headerName) === \strtolower($name)) {
                return $value;
            }
        }

        return null;
    }
}
