<?php

declare(strict_types=1);

namespace Renesans\Quic\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Http2\FrameCodec;
use Renesans\Http2\FrameType;
use Renesans\Http2\Settings;
use Renesans\Quic\Http3\Capsule;
use Renesans\Quic\Http3\CapsuleCodec;
use Renesans\Quic\Http3\CapsuleDecoder;
use Renesans\Quic\Http3\Http3Exception;
use Renesans\Quic\VarInt;
use Renesans\Quic\WebTransport\Http2\ByteTransport;
use Renesans\Quic\WebTransport\Http2\Http2Connection;
use Renesans\Quic\WebTransport\Http2\Http2WebTransportAdapter;
use Renesans\Quic\WebTransport\Http2\Http2WebTransportServer;
use Renesans\Quic\WebTransport\Http2\Http2WebTransportSession;
use Renesans\Quic\WebTransport\Http2\Http2WebTransportStream;
use Renesans\Quic\WebTransport\Http2\InMemoryStreamTransport;
use Renesans\Quic\WebTransport\Http2\ServerConnectionByteTransport;
use Renesans\Quic\WebTransport\Http2\StreamByteTransport;
use Renesans\Quic\WebTransport\Http2\WebTransportHttp2Settings;
use Renesans\Quic\WebTransport\WebTransportCapsule;
use Renesans\Server\Connection;
use Renesans\Server\ServerOptions;
use Time\Duration;

final class WebTransportHttp2ReviewRegressionTest extends TestCase
{
    #[Test]
    public function serverAdvertisesDefaultAndConfigurableWebTransportSettings(): void
    {
        $loop = new EventLoop();
        Loop::set($loop);

        $sockets = [];
        $servers = [];
        $connections = [];

        try {
            foreach ([
                [],
                [
                    WebTransportHttp2Settings::WT_INITIAL_MAX_DATA => 2048,
                    WebTransportHttp2Settings::WT_INITIAL_MAX_STREAMS_BIDI => 7,
                ],
            ] as $overrides) {
                $pair = \stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
                self::assertIsArray($pair);
                \stream_set_blocking($pair[0], false);
                \stream_set_blocking($pair[1], false);
                $sockets[] = $pair[0];
                $sockets[] = $pair[1];

                $connection = new Connection(
                    1,
                    $pair[1],
                    'local',
                    'remote',
                    new ServerOptions(),
                    $loop,
                );
                $connections[] = $connection;

                $wtServer = new Http2WebTransportServer(new Settings(maxConcurrentStreams: 32), extraSettings: $overrides);
                $servers[] = $wtServer;
                $http2 = $wtServer->attach($connection)->connection();

                $expected = WebTransportHttp2Settings::defaultInitialLimits();

                foreach ($overrides as $id => $value) {
                    $expected[$id] = $value;
                }

                self::assertSame(1, $http2->localSetting(WebTransportHttp2Settings::ENABLE_CONNECT_PROTOCOL));
                self::assertSame(1, $http2->localSetting(WebTransportHttp2Settings::WT_ENABLED));

                foreach ($expected as $id => $value) {
                    self::assertSame($value, $http2->localSetting($id));
                }
            }
        } finally {
            foreach ($servers as $server) {
                try {
                    $server->close();
                } catch (\Throwable) {
                }
            }

            foreach ($connections as $connection) {
                $connection->close();
            }

            foreach ($sockets as $socket) {
                if (\is_resource($socket)) {
                    @\fclose($socket);
                }
            }

            Loop::reset();
        }
    }

    #[Test]
    public function sessionLimitsAreClampedToAdvertisedSettingsOnBothSides(): void
    {
        $clientExtras = WebTransportHttp2Settings::webTransportClientExtras();
        $serverExtras = WebTransportHttp2Settings::webTransportServerExtras([
            WebTransportHttp2Settings::WT_INITIAL_MAX_DATA => 100,
            WebTransportHttp2Settings::WT_INITIAL_MAX_STREAMS_BIDI => 1,
            WebTransportHttp2Settings::WT_INITIAL_MAX_STREAMS_UNI => 1,
            WebTransportHttp2Settings::WT_INITIAL_MAX_STREAM_DATA_UNI => 200,
            WebTransportHttp2Settings::WT_INITIAL_MAX_STREAM_DATA_BIDI_LOCAL => 200,
            WebTransportHttp2Settings::WT_INITIAL_MAX_STREAM_DATA_BIDI_REMOTE => 200,
        ]);
        $pair = $this->createLoopbackPair($clientExtras, $serverExtras);
        $this->waitHandshake($pair);
        [$clientAdapter, $serverAdapter] = $pair;

        $serverSession = null;
        $serverAdapter->onConnectRequest(
            static function (int $streamId) use ($serverAdapter, &$serverSession): void {
                $serverSession = $serverAdapter->acceptSession($streamId, [], 200, 1_000_000, 50, 50);
            },
        );

        $serverReceived = '';
        $clientSession = $clientAdapter->openSession(
            'example.test',
            '/limited',
            [],
            1_000_000,
            50,
            50,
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

        $serverSession->onStream(
            static function (Http2WebTransportStream $stream) use (&$serverReceived): void {
                $stream->onData(static function (string $data) use (&$serverReceived): void {
                    $serverReceived .= $data;
                });
            },
        );

        // Client send limits come from server SETTINGS and are not raised to
        // the API argument values.
        self::assertSame(100, $clientSession->sendMaxData());
        self::assertSame(1, $clientSession->sendMaxStreams(true));
        self::assertSame(1, $clientSession->sendMaxStreams(false));
        self::assertSame(200, $clientSession->sendMaxStreamData(true, false));
        self::assertSame(1_048_576, $clientSession->receiveMaxData());

        // Server receive limits come from its advertised/acked SETTINGS; send
        // limits come from client SETTINGS clamped by the API arguments.
        self::assertSame(100, $serverSession->receiveMaxData());
        self::assertSame(1, $serverSession->receiveMaxStreams(true));
        self::assertSame(1_000_000, $serverSession->sendMaxData());
        self::assertSame(50, $serverSession->sendMaxStreams(true));

        $stream = $clientSession->openBidirectionalStream();
        $stream->write(\str_repeat('a', 100));
        $this->pumpUntil($pair, static function () use (&$serverReceived): bool {
            return \strlen($serverReceived) === 100;
        });

        try {
            $stream->write('b');
            self::fail('Client must not send past the server advertised session data limit');
        } catch (Http3Exception) {
            $this->addToAssertionCount(1);
        }

        try {
            $clientSession->openBidirectionalStream();
            self::fail('Client must not open streams past the server advertised stream limit');
        } catch (Http3Exception) {
            $this->addToAssertionCount(1);
        }

        self::assertFalse($clientSession->isClosed());
        self::assertFalse($serverSession->isClosed());
        self::assertFalse($clientAdapter->connection()->isFailed());
        self::assertFalse($serverAdapter->connection()->isFailed());

        // Without client WT SETTINGS the server must not believe it can send
        // data or open streams even if acceptSession() receives large args.
        $unadvertisedPair = $this->createLoopbackPair([], WebTransportHttp2Settings::webTransportServerExtras());
        $this->waitHandshake($unadvertisedPair);
        [$unadvertisedClient, $unadvertisedServer] = $unadvertisedPair;

        $serverSession2 = null;
        $unadvertisedServer->onConnectRequest(
            static function (int $streamId) use ($unadvertisedServer, &$serverSession2): void {
                $serverSession2 = $unadvertisedServer->acceptSession($streamId, [], 200, 1_000_000, 100, 100);
            },
        );
        $clientSession2 = $unadvertisedClient->openSession(
            'example.test',
            '/no-client-settings',
            [],
            1_000_000,
            100,
            100,
        );
        $this->pumpUntil(
            $unadvertisedPair,
            static function () use ($clientSession2, &$serverSession2): bool {
                return $clientSession2->isEstablished()
                    && $serverSession2 instanceof Http2WebTransportSession
                    && $serverSession2->isEstablished();
            },
        );
        self::assertNotNull($serverSession2);

        self::assertSame(0, $serverSession2->sendMaxData());
        self::assertSame(0, $serverSession2->sendMaxStreams(true));
        self::assertSame(0, $serverSession2->sendMaxStreams(false));
        self::assertSame(0, $clientSession2->receiveMaxData());
        self::assertSame(0, $clientSession2->receiveMaxStreams(true));
        self::assertSame(0, $clientSession2->receiveMaxStreams(false));
        self::assertSame(1_000_000, $clientSession2->sendMaxData());
        self::assertSame(100, $clientSession2->sendMaxStreams(true));

        try {
            $serverSession2->openBidirectionalStream();
            self::fail('Server must not open streams the client did not advertise');
        } catch (Http3Exception) {
            $this->addToAssertionCount(1);
        }

        try {
            $serverSession2->openUnidirectionalStream();
            self::fail('Server must not open streams the client did not advertise');
        } catch (Http3Exception) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function blockedStreamOpensWithEmptyStreamCapsuleBeforeStreamDataBlocked(): void
    {
        $serverExtras = WebTransportHttp2Settings::webTransportServerExtras([
            WebTransportHttp2Settings::WT_INITIAL_MAX_STREAM_DATA_UNI => 0,
            WebTransportHttp2Settings::WT_INITIAL_MAX_STREAM_DATA_BIDI_LOCAL => 0,
            WebTransportHttp2Settings::WT_INITIAL_MAX_STREAM_DATA_BIDI_REMOTE => 0,
        ]);
        $pair = $this->createLoopbackPair(WebTransportHttp2Settings::webTransportClientExtras(), $serverExtras);
        [$clientAdapter, $serverAdapter, $clientTransport] = $pair;
        $this->waitHandshake([$clientAdapter, $serverAdapter]);

        /** @var list<Http2WebTransportSession> $serverSessions */
        $serverSessions = [];
        /** @var array<int, Http2WebTransportStream> $serverStreams */
        $serverStreams = [];
        /** @var array<int, list<array{0: string, 1: bool}>> $serverData */
        $serverData = [];

        $serverAdapter->onConnectRequest(
            static function (int $streamId) use (
                $serverAdapter,
                &$serverSessions,
                &$serverStreams,
                &$serverData,
            ): void {
                $session = $serverAdapter->acceptSession($streamId);
                $serverSessions[] = $session;
                $session->onStream(
                    static function (Http2WebTransportStream $stream) use (
                        $session,
                        &$serverStreams,
                        &$serverData,
                    ): void {
                        $serverStreams[$stream->id()] = $stream;
                        $stream->onData(
                            static function (string $data, bool $fin) use ($stream, &$serverData): void {
                                $serverData[$stream->id()][] = [$data, $fin];
                            },
                        );
                        $session->grantMaxStreamData($stream->id(), 10);
                    },
                );
            },
        );

        $clientSession = $clientAdapter->openSession('example.test', '/blocked');
        $this->pumpUntil(
            $pair,
            static function () use ($clientSession, &$serverSessions): bool {
                return $clientSession->isEstablished()
                    && $serverSessions !== []
                    && $serverSessions[0]->isEstablished();
            },
        );

        $clientTransport->clearWritten();
        $bidi = $clientSession->openBidirectionalStream();

        try {
            $bidi->write('hello');
            self::fail('Write beyond zero initial stream data limit must be rejected');
        } catch (Http3Exception) {
            $this->addToAssertionCount(1);
        }

        self::assertFalse($clientSession->isClosed());
        self::assertFalse($serverSessions[0]->isClosed());

        $capsules = $this->decodeSessionCapsules($clientTransport->written(), $clientSession->sessionId);
        self::assertCount(2, $capsules);
        self::assertSame(WebTransportCapsule::STREAM, $capsules[0]->type);
        self::assertSame(VarInt::encode(0), $capsules[0]->value);
        self::assertSame(WebTransportCapsule::STREAM_DATA_BLOCKED, $capsules[1]->type);
        self::assertSame(VarInt::encode(0) . VarInt::encode(0), $capsules[1]->value);

        $this->pumpUntil(
            $pair,
            static function () use ($bidi, &$serverStreams, &$serverSessions): bool {
                return isset($serverStreams[0])
                    && $bidi->sendMaxStreamData() === 10
                    && $serverSessions[0]->blockedStreamDataLimit(0) === 0;
            },
        );

        self::assertNull($clientSession->protocolErrorCode());
        self::assertNull($serverSessions[0]->protocolErrorCode());

        $bidi->write('hello', true);
        $this->pumpUntil(
            $pair,
            static function () use (&$serverData): bool {
                return ($serverData[0] ?? []) === [['hello', true]] || \count($serverData[0] ?? []) >= 2;
            },
        );
        self::assertSame([['hello', false], ['', true]], $serverData[0]);
        self::assertTrue($serverStreams[0]->isRemoteFinished());

        // Same guarantee for a locally initiated unidirectional stream.
        $clientTransport->clearWritten();
        $uni = $clientSession->openUnidirectionalStream();

        try {
            $uni->write('u');
            self::fail('Unidirectional write beyond zero initial limit must be rejected');
        } catch (Http3Exception) {
            $this->addToAssertionCount(1);
        }

        $uniCapsules = $this->decodeSessionCapsules($clientTransport->written(), $clientSession->sessionId);
        self::assertCount(2, $uniCapsules);
        self::assertSame(WebTransportCapsule::STREAM, $uniCapsules[0]->type);
        self::assertSame(VarInt::encode(2), $uniCapsules[0]->value);
        self::assertSame(WebTransportCapsule::STREAM_DATA_BLOCKED, $uniCapsules[1]->type);
        self::assertSame(VarInt::encode(2) . VarInt::encode(0), $uniCapsules[1]->value);

        $this->pumpUntil(
            $pair,
            static function () use ($uni, &$serverStreams): bool {
                return isset($serverStreams[2]) && $uni->sendMaxStreamData() === 10;
            },
        );

        $uni->write('uni', true);
        $this->pumpUntil(
            $pair,
            static function () use (&$serverData): bool {
                return ($serverData[2] ?? []) === [['uni', false], ['', true]];
            },
        );
        self::assertSame([['uni', false], ['', true]], $serverData[2]);
        self::assertNull($clientSession->protocolErrorCode());
        self::assertNull($serverSessions[0]->protocolErrorCode());
    }

    #[Test]
    public function closeSessionWithoutEndStreamDoesNotLeakConnectionReceiveCredit(): void
    {
        $pair = $this->createLoopbackPair();
        $this->waitHandshake($pair);
        [$clientAdapter, $serverAdapter] = $pair;

        $unacked = new ReflectionProperty(Http2Connection::class, 'unackedReceiveBytes');
        $window = new ReflectionProperty(Http2Connection::class, 'connectionReceiveWindow');
        $pending = new ReflectionProperty(Http2Connection::class, 'connectionPendingReceiveCredit');

        $serverSession = null;
        $serverAdapter->onConnectRequest(
            static function (int $streamId) use ($serverAdapter, &$serverSession): void {
                $serverSession = $serverAdapter->acceptSession($streamId);
            },
        );

        $payload = \str_repeat('0123456789abcdef', 1875);
        self::assertSame(30000, \strlen($payload));
        $streamCapsule = CapsuleCodec::encode(new Capsule(
            WebTransportCapsule::STREAM,
            VarInt::encode(0) . $payload,
        ));
        $closeCapsule = CapsuleCodec::encode(new Capsule(
            WebTransportCapsule::CLOSE_SESSION,
            \pack('N', 0),
        ));

        for ($iteration = 0; $iteration < 12; $iteration++) {
            $serverSession = null;
            $clientSession = $clientAdapter->openSession('example.test', '/close-' . $iteration);
            $this->pumpUntil(
                $pair,
                static function () use ($clientSession, &$serverSession): bool {
                    return $clientSession->isEstablished()
                        && $serverSession instanceof Http2WebTransportSession
                        && $serverSession->isEstablished();
                },
            );
            self::assertNotNull($serverSession);

            // WT_CLOSE_SESSION without END_STREAM in the same DATA frame as
            // stream data: onClosed runs before handleData accounts the frame.
            $clientAdapter->sendData(
                $clientSession->sessionId,
                $clientSession->sessionId,
                $streamCapsule . $closeCapsule,
                false,
            );

            $this->pumpUntil(
                $pair,
                static function () use ($clientSession, $serverAdapter, &$serverSession): bool {
                    return $serverSession instanceof Http2WebTransportSession
                        && $serverSession->isClosed()
                        && $clientSession->isClosed()
                        && $serverAdapter->sessions() === [];
                },
            );

            self::assertSame([], $unacked->getValue($serverAdapter->connection()));
            self::assertSame(
                65535,
                $window->getValue($serverAdapter->connection())
                    + $pending->getValue($serverAdapter->connection()),
            );
            self::assertFalse($serverAdapter->connection()->isFailed());
        }

        self::assertSame([], $clientAdapter->sessions());
        self::assertSame([], $serverAdapter->sessions());
        self::assertFalse($clientAdapter->connection()->isFailed());

        // The connection can still carry a fresh session with data after all
        // those close-without-END_STREAM cycles.
        $serverSession = null;
        $clientSession = $clientAdapter->openSession('example.test', '/after-close-cycles');
        $this->pumpUntil(
            $pair,
            static function () use ($clientSession, &$serverSession): bool {
                return $clientSession->isEstablished()
                    && $serverSession instanceof Http2WebTransportSession
                    && $serverSession->isEstablished();
            },
        );
        self::assertNotNull($serverSession);

        $received = '';
        $serverSession->onStream(
            static function (Http2WebTransportStream $stream) use (&$received): void {
                $stream->onData(static function (string $data) use (&$received): void {
                    $received .= $data;
                });
            },
        );
        $stream = $clientSession->openBidirectionalStream();
        $stream->write($payload);
        $this->pumpUntil($pair, static function () use (&$received, $payload): bool {
            return $received === $payload;
        });
    }

    #[Test]
    public function sendDatagramRejectsPayloadsAboveCapsuleLimitWithoutClosingSession(): void
    {
        $transport = new InMemoryStreamTransport(1);
        $session = new Http2WebTransportSession($transport, 1, true);

        try {
            $session->sendDatagram(\str_repeat('a', CapsuleCodec::MAX_CAPSULE_SIZE + 1));
            self::fail('Oversized datagram must be rejected locally');
        } catch (Http3Exception) {
            $this->addToAssertionCount(1);
        }

        self::assertFalse($session->isClosed());
        self::assertNull($session->protocolErrorCode());
        self::assertSame([], $transport->sent());

        $maxPayload = \str_repeat('b', CapsuleCodec::MAX_CAPSULE_SIZE);
        $session->sendDatagram($maxPayload);
        self::assertFalse($session->isClosed());
        self::assertNull($session->protocolErrorCode());
        $sent = $transport->sent();
        self::assertCount(1, $sent);
        self::assertSame('datagram', $sent[0]['kind']);
        self::assertSame(CapsuleCodec::MAX_CAPSULE_SIZE, \strlen($sent[0]['payload']));
    }

    #[Test]
    public function serverConnectionTransportDrainsBufferedBytesBeforeReportingEof(): void
    {
        $loop = new EventLoop();
        Loop::set($loop);

        $pair = \stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        self::assertIsArray($pair);
        [$client, $server] = $pair;
        \stream_set_blocking($client, false);
        \stream_set_blocking($server, false);

        $connection = new Connection(1, $server, 'local', 'remote', new ServerOptions(), $loop);
        $transport = new ServerConnectionByteTransport($connection, 24);

        try {
            $payload = '';
            $alphabet = 'abcdefghijklmnopqrstuvwxyz';

            for ($index = 0; $index < 200; $index++) {
                $payload .= $alphabet[$index % \strlen($alphabet)];
            }

            $written = @\fwrite($client, $payload);
            self::assertSame(200, $written);
            \stream_socket_shutdown($client, \STREAM_SHUT_WR);

            // Let the Connection readable watcher consume the bytes and then
            // observe EOF while its internal readBuffer still holds the data.
            $deadline = \hrtime(true) + 1_000_000_000;

            while (!$connection->isReadEof()) {
                if (\hrtime(true) >= $deadline) {
                    self::fail('Connection did not observe read EOF in time');
                }

                $loop->runOnce(Duration::fromMilliseconds(1));
            }

            self::assertTrue($connection->isReadEof());
            self::assertFalse($transport->isEof(), 'Buffered Connection data must not be reported as EOF');
            self::assertFalse($transport->isClosed());

            $received = '';
            $chunkLengths = [];

            for ($index = 0; $index < 8; $index++) {
                $chunk = $transport->read();
                $chunkLengths[] = \strlen($chunk);
                $received .= $chunk;
                $loop->runOnce(Duration::fromMilliseconds(1));
            }

            self::assertSame(\array_fill(0, 8, 24), $chunkLengths);
            self::assertSame(\substr($payload, 0, 192), $received);
            self::assertFalse($transport->isEof());

            $tail = $transport->read();
            self::assertSame(\substr($payload, 192), $tail);
            self::assertFalse($transport->isEof());
            self::assertFalse($transport->isClosed());

            self::assertSame('', $transport->read());
            self::assertTrue($transport->isEof());
            self::assertFalse($transport->isClosed());

            $transport->close();
            self::assertTrue($transport->isClosed());
        } finally {
            $transport->close();
            $connection->close();

            foreach ([$client, $server] as $socket) {
                if (\is_resource($socket)) {
                    @\fclose($socket);
                }
            }

            Loop::reset();
        }
    }

    /**
     * @param array<int, int>|null $clientExtras
     * @param array<int, int>|null $serverExtras
     * @return array{
     *     0: Http2WebTransportAdapter,
     *     1: Http2WebTransportAdapter,
     *     2: RecordingByteTransport,
     *     3: RecordingByteTransport
     * }
     */
    private function createLoopbackPair(?array $clientExtras = null, ?array $serverExtras = null): array
    {
        $errno = 0;
        $errstr = '';
        $listener = \stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        self::assertIsResource($listener, 'Unable to create loopback listener: ' . $errstr);
        $address = \stream_socket_get_name($listener, false);
        self::assertIsString($address);
        $clientStream = \stream_socket_client('tcp://' . $address, $errno, $errstr, 1.0);
        self::assertIsResource($clientStream, 'Unable to connect loopback client: ' . $errstr);
        $serverStream = \stream_socket_accept($listener, 1.0);
        @\fclose($listener);
        self::assertIsResource($serverStream);

        $clientTransport = new RecordingByteTransport(new StreamByteTransport($clientStream));
        $serverTransport = new RecordingByteTransport(new StreamByteTransport($serverStream));

        $clientConnection = new Http2Connection(
            $clientTransport,
            false,
            null,
            extraSettings: $clientExtras ?? WebTransportHttp2Settings::webTransportClientExtras(),
        );
        $serverConnection = new Http2Connection(
            $serverTransport,
            true,
            null,
            extraSettings: $serverExtras ?? WebTransportHttp2Settings::webTransportServerExtras(),
        );

        return [
            new Http2WebTransportAdapter($clientConnection),
            new Http2WebTransportAdapter($serverConnection),
            $clientTransport,
            $serverTransport,
        ];
    }

    /**
     * @param array<int, mixed> $pair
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
     * @param array<int, Http2Connection|Http2WebTransportAdapter> $targets
     */
    private function pumpUntil(array $targets, callable $condition, float $timeout = 2.0): void
    {
        $deadline = \hrtime(true) + (int) ($timeout * 1_000_000_000);

        do {
            $activity = false;

            foreach ($targets as $target) {
                if (\is_object($target) && \method_exists($target, 'pump') && $target->pump()) {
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

        self::fail('Timed out waiting for HTTP/2 WebTransport review regression condition');
    }

    /**
     * @return list<Capsule>
     */
    private function decodeSessionCapsules(string $bytes, int $streamId): array
    {
        $offset = 0;
        $total = \strlen($bytes);
        $payload = '';

        while ($offset + FrameCodec::HEADER_SIZE <= $total) {
            $length = (\ord($bytes[$offset]) << 16)
                | (\ord($bytes[$offset + 1]) << 8)
                | \ord($bytes[$offset + 2]);

            if ($offset + FrameCodec::HEADER_SIZE + $length > $total) {
                break;
            }

            $frame = FrameCodec::decode(\substr($bytes, $offset, FrameCodec::HEADER_SIZE + $length));

            if ($frame->type === FrameType::DATA->value && $frame->streamId === $streamId) {
                $payload .= $frame->payload;
            }

            $offset += FrameCodec::HEADER_SIZE + $length;
        }

        return (new CapsuleDecoder())->push($payload);
    }
}

final class RecordingByteTransport implements ByteTransport
{
    private string $written = '';

    public function __construct(private readonly ByteTransport $inner)
    {
    }

    public function read(): string
    {
        return $this->inner->read();
    }

    public function write(string $data): int
    {
        $written = $this->inner->write($data);

        if ($written > 0) {
            $this->written .= \substr($data, 0, $written);
        }

        return $written;
    }

    public function isEof(): bool
    {
        return $this->inner->isEof();
    }

    public function isClosed(): bool
    {
        return $this->inner->isClosed();
    }

    public function close(): void
    {
        $this->inner->close();
    }

    public function written(): string
    {
        return $this->written;
    }

    public function clearWritten(): void
    {
        $this->written = '';
    }
}
