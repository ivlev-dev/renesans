<?php

declare(strict_types=1);

namespace Renesans\Quic\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Renesans\Http2\ConnectionPreface;
use Renesans\Http2\ErrorCode;
use Renesans\Http2\Flags;
use Renesans\Http2\Frame;
use Renesans\Http2\FrameCodec;
use Renesans\Http2\FrameType;
use Renesans\Http2\GoAway;
use Renesans\Http2\Hpack\HpackEncoder;
use Renesans\Http2\Settings;
use Renesans\Quic\Http3\Capsule;
use Renesans\Quic\Http3\CapsuleCodec;
use Renesans\Quic\Http3\Http3Exception;
use Renesans\Quic\WebTransport\Http2\ByteTransport;
use Renesans\Quic\WebTransport\Http2\Http2Connection;
use Renesans\Quic\WebTransport\Http2\Http2WebTransportAdapter;
use Renesans\Quic\WebTransport\Http2\Http2WebTransportSession;
use Renesans\Quic\WebTransport\Http2\Http2TransportException;
use Renesans\Quic\WebTransport\Http2\Http2WebTransportStream;
use Renesans\Quic\WebTransport\Http2\InMemoryStreamTransport;
use Renesans\Quic\WebTransport\Http2\Internal\StreamRegistry;
use Renesans\Quic\WebTransport\Http2\StreamByteTransport;
use Renesans\Quic\WebTransport\Http2\WebTransportHttp2Settings;
use Renesans\Quic\WebTransport\WebTransportCapsule;
use Renesans\Quic\VarInt;

final class WebTransportHttp2HardeningTest extends TestCase
{
    #[Test]
    public function serverRequiresSettingsAsFirstClientFrame(): void
    {
        $transport = new TestByteTransport();
        $connection = new Http2Connection($transport, true);
        $transport->outbound = '';

        $transport->inbound .= ConnectionPreface::BYTES
            . FrameCodec::encode(Frame::ping(str_repeat("\0", 8)));

        $connection->pump();

        self::assertTrue($connection->isFailed());
        self::assertSame(ErrorCode::PROTOCOL_ERROR, $connection->failureCode());
        self::assertTrue($connection->isClosed());

        $goAway = $this->findFrame($transport->outbound, FrameType::GOAWAY);

        self::assertNotNull($goAway);
        self::assertSame(ErrorCode::PROTOCOL_ERROR->value, GoAway::decode($goAway)['errorCode']);
    }

    #[Test]
    public function serverEnforcesMaxConcurrentStreamsAndCleansClosedStreams(): void
    {
        $supportedSettings = new Settings(
            headerTableSize: 4096,
            enablePush: false,
            maxConcurrentStreams: 1,
            initialWindowSize: 65535,
            maxFrameSize: 16384,
            maxHeaderListSize: 65536,
        );
        $transport = new TestByteTransport();
        $connection = new Http2Connection($transport, true, $supportedSettings);
        $this->handshakeRawServer($connection, $transport);
        $transport->outbound = '';

        $seenStreams = [];
        $connection->onHeaders(
            static function (int $streamId) use (&$seenStreams): void {
                $seenStreams[] = $streamId;
            },
        );

        $encoder = new HpackEncoder();
        $requestBlock = $encoder->encode([
            [':method', 'GET'],
            [':scheme', 'https'],
            [':path', '/'],
            [':authority', 'example.test'],
        ]);

        $transport->inbound .= FrameCodec::encode(Frame::headers(1, $requestBlock, Flags::END_HEADERS));
        $transport->inbound .= FrameCodec::encode(Frame::headers(3, $requestBlock, Flags::END_HEADERS));
        $connection->pump();

        self::assertSame([1], $seenStreams);
        self::assertFalse($connection->isFailed());
        $reset = $this->findFrame($transport->outbound, FrameType::RST_STREAM, 3);
        self::assertNotNull($reset);
        self::assertSame(ErrorCode::REFUSED_STREAM->value, self::resetErrorCode($reset));

        $transport->outbound = '';
        $transport->inbound .= FrameCodec::encode(Frame::data(1, '', true));
        $connection->pump();
        $connection->sendHeaders(1, [[':status', '200']], true);
        self::assertNull($connection->streamSendWindow(1));

        $transport->inbound .= FrameCodec::encode(Frame::headers(5, $requestBlock, Flags::END_HEADERS));
        $connection->pump();
        self::assertSame([1, 5], $seenStreams);
    }

    #[Test]
    public function priorityStateIsBounded(): void
    {
        $transport = new TestByteTransport();
        $connection = new Http2Connection($transport, true);
        $this->handshakeRawServer($connection, $transport);

        $payload = \pack('NC', 0, 0);

        for ($streamId = 2; $streamId <= 301; $streamId++) {
            $transport->inbound .= FrameCodec::encode(new Frame(
                FrameType::PRIORITY->value,
                0,
                $streamId,
                $payload,
            ));
        }

        $connection->pump();

        self::assertFalse($connection->isFailed());
        self::assertCount(256, $connection->priorities());
    }

    #[Test]
    public function dataBeforeHeadersAndHeadersAfterEndStreamAreRejected(): void
    {
        $clientTransport = new TestByteTransport();
        $client = new Http2Connection($clientTransport, false);
        $clientTransport->outbound = '';
        $streamId = $client->openStream();
        self::assertSame(1, $streamId);

        $resets = [];
        $client->onReset(
            static function (int $id, int $code) use (&$resets): void {
                $resets[] = [$id, $code];
            },
        );
        $clientTransport->inbound .= FrameCodec::encode((new Settings())->toFrame())
            . FrameCodec::encode(Frame::data($streamId, 'x', false));
        $client->pump();

        self::assertFalse($client->isFailed());
        self::assertSame([[1, ErrorCode::STREAM_CLOSED->value]], $resets);
        $reset = $this->findFrame($clientTransport->outbound, FrameType::RST_STREAM, 1);
        self::assertNotNull($reset);
        self::assertSame(ErrorCode::STREAM_CLOSED->value, self::resetErrorCode($reset));

        $serverTransport = new TestByteTransport();
        $server = new Http2Connection($serverTransport, true);
        $this->handshakeRawServer($server, $serverTransport);
        $serverTransport->outbound = '';
        $headersSeen = 0;
        $server->onHeaders(static function () use (&$headersSeen): void {
            $headersSeen++;
        });
        $encoder = new HpackEncoder();
        $requestBlock = $encoder->encode([
            [':method', 'GET'],
            [':scheme', 'https'],
            [':path', '/'],
            [':authority', 'example.test'],
        ]);
        $serverTransport->inbound .= FrameCodec::encode(
            Frame::headers(1, $requestBlock, Flags::END_HEADERS | Flags::END_STREAM),
        );
        $server->pump();
        $seenBeforeDuplicateHeaders = $headersSeen;
        self::assertSame(1, $seenBeforeDuplicateHeaders);

        $serverTransport->inbound .= FrameCodec::encode(Frame::headers(1, '', Flags::END_HEADERS));
        $server->pump();

        self::assertSame(1, $headersSeen);
        self::assertFalse($server->isFailed());
        $reset = $this->findFrame($serverTransport->outbound, FrameType::RST_STREAM, 1);
        self::assertNotNull($reset);
        self::assertSame(ErrorCode::STREAM_CLOSED->value, self::resetErrorCode($reset));
    }

    #[Test]
    public function localResetNotificationsReachTheListener(): void
    {
        $settings = new Settings(
            headerTableSize: 4096,
            enablePush: false,
            maxConcurrentStreams: 16,
            initialWindowSize: 100,
            maxFrameSize: 16384,
            maxHeaderListSize: 65536,
        );
        $transport = new TestByteTransport();
        $connection = new Http2Connection($transport, true, $settings);
        $this->handshakeRawServer($connection, $transport);
        $transport->outbound = '';
        $resets = [];
        $connection->onReset(
            static function (int $streamId, int $code) use (&$resets): void {
                $resets[] = [$streamId, $code];
            },
        );
        $encoder = new HpackEncoder();
        $requestBlock = $encoder->encode([
            [':method', 'GET'],
            [':scheme', 'https'],
            [':path', '/'],
            [':authority', 'example.test'],
        ]);
        $transport->inbound .= FrameCodec::encode(Frame::headers(1, $requestBlock, Flags::END_HEADERS));
        $transport->inbound .= FrameCodec::encode(Frame::data(1, \str_repeat('a', 200), false));
        $connection->pump();

        self::assertFalse($connection->isFailed());
        self::assertSame([[1, ErrorCode::FLOW_CONTROL_ERROR->value]], $resets);
        $reset = $this->findFrame($transport->outbound, FrameType::RST_STREAM, 1);
        self::assertNotNull($reset);
        self::assertSame(ErrorCode::FLOW_CONTROL_ERROR->value, self::resetErrorCode($reset));
    }

    #[Test]
    public function malformedFrameLengthsMapToFrameSizeErrors(): void
    {
        $cases = [
            [FrameType::SETTINGS->value, 0, 0, '12345'],
            [FrameType::PING->value, 0, 0, '1234567'],
            [FrameType::RST_STREAM->value, 0, 1, '123'],
            [FrameType::WINDOW_UPDATE->value, 0, 1, '123'],
            [FrameType::GOAWAY->value, 0, 0, '1234567'],
        ];

        foreach ($cases as $frameArgs) {
            $transport = new TestByteTransport();
            $connection = new Http2Connection($transport, true);
            $this->handshakeRawServer($connection, $transport);
            $transport->outbound = '';
            $transport->inbound .= FrameCodec::encode(new Frame(...$frameArgs));
            $connection->pump();

            self::assertTrue($connection->isFailed());
            self::assertSame(ErrorCode::FRAME_SIZE_ERROR, $connection->failureCode());
            $goAway = $this->findFrame($transport->outbound, FrameType::GOAWAY);
            self::assertNotNull($goAway);
            self::assertSame(ErrorCode::FRAME_SIZE_ERROR->value, GoAway::decode($goAway)['errorCode']);
        }

        $transport = new TestByteTransport();
        $connection = new Http2Connection($transport, true);
        $this->handshakeRawServer($connection, $transport);
        $transport->outbound = '';
        $transport->inbound .= FrameCodec::encode(new Frame(FrameType::PRIORITY->value, 0, 1, '1234'));
        $connection->pump();

        self::assertFalse($connection->isFailed());
        $reset = $this->findFrame($transport->outbound, FrameType::RST_STREAM, 1);
        self::assertNotNull($reset);
        self::assertSame(ErrorCode::FRAME_SIZE_ERROR->value, self::resetErrorCode($reset));
    }

    #[Test]
    public function hpackExpansionAndMalformedContinuationAreRejectedBeforeListenerDelivery(): void
    {
        $transport = new TestByteTransport();
        $connection = new Http2Connection($transport, true, null, 262144, 4, 64);
        $this->handshakeRawServer($connection, $transport);
        $transport->outbound = '';
        $headersSeen = 0;
        $connection->onHeaders(static function () use (&$headersSeen): void {
            $headersSeen++;
        });
        $transport->inbound .= FrameCodec::encode(Frame::headers(1, \str_repeat("\x82", 5), Flags::END_HEADERS));
        $connection->pump();

        self::assertTrue($connection->isFailed());
        self::assertSame(ErrorCode::ENHANCE_YOUR_CALM, $connection->failureCode());
        self::assertSame(0, $headersSeen);

        $transport = new TestByteTransport();
        $connection = new Http2Connection($transport, true);
        $this->handshakeRawServer($connection, $transport);
        $transport->outbound = '';
        $transport->inbound .= FrameCodec::encode(Frame::headers(1, "\x82", 0));
        $transport->inbound .= FrameCodec::encode(Frame::data(1, 'x', false));
        $connection->pump();

        self::assertTrue($connection->isFailed());
        self::assertSame(ErrorCode::PROTOCOL_ERROR, $connection->failureCode());
    }

    #[Test]
    public function malformedRequestHeadersAreResetWithoutReachingListener(): void
    {
        $validRequest = [
            [':method', 'GET'],
            [':scheme', 'https'],
            [':authority', 'example.test'],
            [':path', '/'],
        ];
        $invalidRequests = [
            [...$validRequest, ['X-Uppercase', '1']],
            [['x-regular', '1'], ...$validRequest],
            [[':method', 'GET'], [':method', 'GET'], [':scheme', 'https'], [':authority', 'example.test'], [':path', '/']],
            [...$validRequest, [':unknown', '1']],
            [...$validRequest, ['connection', 'keep-alive']],
            [...$validRequest, ['te', 'gzip']],
            [[':method', 'CONNECT'], [':protocol', 'webtransport'], [':scheme', 'https'], [':authority', 'example.test']],
            [[':method', 'CONNECT'], [':protocol', 'webtransport'], [':scheme', 'ftp'], [':authority', 'example.test'], [':path', '/']],
        ];

        foreach ($invalidRequests as $headers) {
            $transport = new TestByteTransport();
            $connection = new Http2Connection($transport, true);
            $this->handshakeRawServer($connection, $transport);
            $transport->outbound = '';
            $headersSeen = 0;
            $connection->onHeaders(static function () use (&$headersSeen): void {
                $headersSeen++;
            });
            $encoder = new HpackEncoder();
            $transport->inbound .= FrameCodec::encode(
                Frame::headers(1, $encoder->encode($headers), Flags::END_HEADERS),
            );
            $connection->pump();

            self::assertSame(0, $headersSeen);
            self::assertFalse($connection->isFailed());
            $reset = $this->findFrame($transport->outbound, FrameType::RST_STREAM, 1);
            self::assertNotNull($reset);
            self::assertSame(ErrorCode::PROTOCOL_ERROR->value, self::resetErrorCode($reset));
        }

        foreach ([
            [[':method', 'CONNECT'], [':protocol', 'webtransport']],
            [
                ['x-regular', '1'],
                [':method', 'CONNECT'],
                [':protocol', 'webtransport'],
                [':scheme', 'https'],
                [':authority', 'example.test'],
                [':path', '/'],
            ],
            [
                [':method', 'CONNECT'],
                [':protocol', 'webtransport'],
                [':scheme', 'https'],
                [':authority', 'example.test'],
                [':path', '/'],
                ['connection', 'close'],
            ],
        ] as $headers) {
            self::assertFalse(Http2WebTransportSession::isWebTransportConnect($headers));

            try {
                Http2WebTransportSession::validateConnectHeaders($headers);
                self::fail('Malformed extended CONNECT headers must be rejected');
            } catch (Http3Exception) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function closeFinalizesWhenTransportReportsEofOrRejectsWrites(): void
    {
        $transport = new TestByteTransport();
        $connection = new Http2Connection($transport, false);
        $transport->outbound = '';
        $closedCount = 0;
        $connection->onClose(static function () use (&$closedCount): void {
            $closedCount++;
        });
        $transport->eof = true;
        $connection->close();

        self::assertTrue($connection->isClosed());
        self::assertSame(1, $closedCount);
        self::assertTrue($transport->closed);

        $transport = new TestByteTransport();
        $connection = new Http2Connection($transport, false);
        $transport->outbound = '';
        $closedCount = 0;
        $connection->onClose(static function () use (&$closedCount): void {
            $closedCount++;
        });
        $transport->failWrite = true;
        $connection->close();

        self::assertTrue($connection->isClosed());
        self::assertSame(1, $closedCount);
        self::assertTrue($transport->closed);

        $transport = new TestByteTransport();
        $connection = new Http2Connection($transport, false);
        $transport->outbound = '';
        $closedCount = 0;
        $connection->onClose(static function () use (&$closedCount): void {
            $closedCount++;
        });
        $transport->zeroWrite = true;
        $connection->close();
        self::assertFalse($connection->isClosed());
        self::assertTrue($connection->isClosing());

        $transport->zeroWrite = false;
        $transport->eof = true;
        $connection->pump();

        self::assertTrue($connection->isClosed());
        self::assertSame(1, $closedCount);
        self::assertTrue($transport->closed);
    }

    #[Test]
    public function flowControlCreditIsWithheldUntilDataIsReleased(): void
    {
        $transport = new TestByteTransport();
        $connection = new Http2Connection($transport, true);
        $this->handshakeRawServer($connection, $transport);
        $transport->outbound = '';
        $connection->onData(static fn (): bool => false);
        $encoder = new HpackEncoder();
        $transport->inbound .= FrameCodec::encode(Frame::headers(
            1,
            $encoder->encode([
                [':method', 'GET'],
                [':scheme', 'https'],
                [':path', '/'],
                [':authority', 'example.test'],
            ]),
            Flags::END_HEADERS,
        ));
        $transport->inbound .= FrameCodec::encode(Frame::data(1, \str_repeat('a', 16000), false));
        $transport->inbound .= FrameCodec::encode(Frame::data(1, \str_repeat('b', 16000), false));
        $transport->inbound .= FrameCodec::encode(Frame::data(1, \str_repeat('c', 8000), false));
        $connection->pump();

        self::assertFalse($connection->isFailed());
        self::assertSame(0, $connection->stats()['window_updates_sent']);
        self::assertSame(65535 - 40000, $connection->streamReceiveWindow(1));
        self::assertSame(0, \count($this->decodeFrames($transport->outbound)));

        $connection->releaseStreamCredit(1, 40000);

        self::assertSame(65535, $connection->streamReceiveWindow(1));
        self::assertSame(2, $connection->stats()['window_updates_sent']);
        $updates = $this->findFrames($transport->outbound, FrameType::WINDOW_UPDATE);
        self::assertCount(2, $updates);
        self::assertContains(0, \array_map(static fn (Frame $frame): int => $frame->streamId, $updates));
        self::assertContains(1, \array_map(static fn (Frame $frame): int => $frame->streamId, $updates));

        $transport = new TestByteTransport();
        $connection = new Http2Connection($transport, true);
        $this->handshakeRawServer($connection, $transport);
        $connection->onData(static fn (): bool => false);
        $encoder = new HpackEncoder();
        $transport->inbound .= FrameCodec::encode(Frame::headers(
            1,
            $encoder->encode([
                [':method', 'GET'],
                [':scheme', 'https'],
                [':path', '/'],
                [':authority', 'example.test'],
            ]),
            Flags::END_HEADERS,
        ));

        for ($i = 0; $i < 4; $i++) {
            $transport->inbound .= FrameCodec::encode(Frame::data(1, \str_repeat('x', 16384), false));
        }

        $connection->pump();

        self::assertTrue($connection->isFailed());
        self::assertSame(ErrorCode::FLOW_CONTROL_ERROR, $connection->failureCode());
    }

    #[Test]
    public function adapterBuffersUnreadStreamDataWithBackpressureAndReleasesCreditOnDelivery(): void
    {
        $pair = $this->createLoopbackPair();
        [$clientSession, $serverSession] = $this->establishSession($pair);
        [$clientAdapter, $serverAdapter] = $pair;

        $payload = \str_repeat('0123456789abcdef', 2500);
        self::assertSame(40000, \strlen($payload));
        $clientStream = $clientSession->openBidirectionalStream();
        $clientStream->write($payload);

        $sessionStreamId = $serverSession->sessionId;
        $this->pumpUntil(
            $pair,
            static function () use ($serverAdapter): bool {
                return $serverAdapter->connection()->stats()['data_payload_bytes_received'] >= 40000;
            },
        );

        self::assertNotSame([], $serverAdapter->connection()->flowControl()->withheldStreamCredits());
        self::assertLessThan(65535, $serverAdapter->connection()->streamReceiveWindow($sessionStreamId));
        self::assertFalse($serverSession->isClosed());

        $serverStream = null;
        $serverSession->onStream(
            static function (Http2WebTransportStream $stream) use (&$serverStream): void {
                $serverStream = $stream;
            },
        );
        self::assertNotNull($serverStream);
        $received = '';
        $serverStream->onData(
            static function (string $data, bool $fin) use (&$received): void {
                $received .= $data;
            },
        );

        self::assertSame($payload, $received);
        self::assertLessThanOrEqual(65535, $serverAdapter->connection()->streamReceiveWindow($sessionStreamId));
        self::assertSame([], $serverAdapter->connection()->flowControl()->withheldStreamCredits());
        self::assertGreaterThan(0, $serverAdapter->connection()->stats()['window_updates_sent']);
    }

    #[Test]
    public function adapterBoundsPendingDatagramsWhenNoHandlerIsRegistered(): void
    {
        $pair = $this->createLoopbackPair();
        [$clientSession, $serverSession] = $this->establishSession($pair);
        [$clientAdapter, $serverAdapter] = $pair;

        for ($i = 0; $i < 1100; $i++) {
            $clientSession->sendDatagram('d');
        }

        $this->pumpUntil(
            $pair,
            static function () use ($serverAdapter): bool {
                return $serverAdapter->connection()->stats()['data_payload_bytes_received'] >= 1100 * 3;
            },
            5.0,
        );

        $delivered = [];
        $serverSession->onDatagram(static function (string $payload) use (&$delivered): void {
            $delivered[] = $payload;
        });

        self::assertCount(Http2WebTransportSession::MAX_PENDING_DATAGRAMS, $delivered);
        self::assertSame(['d'], \array_values(\array_unique($delivered)));

        $clientSession->close(1, 'done');
        $this->pumpUntil(
            $pair,
            static function () use ($clientSession, $serverSession): bool {
                return $clientSession->isClosed() && $serverSession->isClosed();
            },
        );
        self::assertSame([], $clientAdapter->sessions());
        self::assertSame([], $serverAdapter->sessions());
    }

    #[Test]
    public function adapterRejectsNon2xxResponseOnSingleConnectStreamAndCleansState(): void
    {
        $transport = new TestByteTransport();
        $connection = new Http2Connection($transport, false);
        $adapter = new Http2WebTransportAdapter($connection);
        $transport->outbound = '';
        $transport->inbound .= FrameCodec::encode($this->wtSettingsFrame([
            WebTransportHttp2Settings::ENABLE_CONNECT_PROTOCOL => 1,
            WebTransportHttp2Settings::WT_ENABLED => 1,
            WebTransportHttp2Settings::WT_INITIAL_MAX_DATA => 1_048_576,
            WebTransportHttp2Settings::WT_INITIAL_MAX_STREAMS_BIDI => 10,
            WebTransportHttp2Settings::WT_INITIAL_MAX_STREAMS_UNI => 10,
            WebTransportHttp2Settings::WT_INITIAL_MAX_STREAM_DATA_UNI => 1_048_576,
            WebTransportHttp2Settings::WT_INITIAL_MAX_STREAM_DATA_BIDI_LOCAL => 1_048_576,
            WebTransportHttp2Settings::WT_INITIAL_MAX_STREAM_DATA_BIDI_REMOTE => 1_048_576,
        ]));
        $adapter->pump();

        $session = $adapter->openSession('example.test', '/wt', [], 1_048_576, 10, 10);
        $transport->outbound = '';
        $encoder = new HpackEncoder();
        $transport->inbound .= FrameCodec::encode(Frame::headers(
            1,
            $encoder->encode([[':status', '403'], ['x-reason', 'denied']]),
            Flags::END_HEADERS,
        ));
        $adapter->pump();

        self::assertTrue($session->isClosed());
        self::assertTrue($session->isRejected());
        self::assertFalse($session->isEstablished());
        self::assertFalse($connection->isFailed());
        self::assertSame([], $adapter->sessions());
        self::assertFalse(\property_exists(Http2WebTransportAdapter::class, 'streamSessions'));
        $meta = new ReflectionProperty(Http2WebTransportAdapter::class, 'clientOpenMeta');
        self::assertSame([], $meta->getValue($adapter));
    }

    #[Test]
    public function adapterDoesNotInvokeConnectListenerForMalformedExtendedConnect(): void
    {
        $errno = 0;
        $errstr = '';
        $listener = \stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        self::assertIsResource($listener, 'Unable to create loopback listener: ' . $errstr);
        $address = \stream_socket_get_name($listener, false);
        self::assertIsString($address);
        $clientSocket = \stream_socket_client('tcp://' . $address, $errno, $errstr, 1.0);
        self::assertIsResource($clientSocket, 'Unable to connect loopback client: ' . $errstr);
        $serverSocket = \stream_socket_accept($listener, 1.0);
        \fclose($listener);
        self::assertIsResource($serverSocket);

        $clientConnection = new Http2Connection(new StreamByteTransport($clientSocket), false);
        $serverConnection = new Http2Connection(new StreamByteTransport($serverSocket), true);
        $serverAdapter = new Http2WebTransportAdapter($serverConnection);
        $connectRequests = 0;
        $serverAdapter->onConnectRequest(static function () use (&$connectRequests): void {
            $connectRequests++;
        });

        $clientResets = [];
        $clientConnection->onReset(
            static function (int $streamId, int $code) use (&$clientResets): void {
                $clientResets[] = [$streamId, $code];
            },
        );
        $streamId = $clientConnection->openStream();
        $clientConnection->sendHeaders(
            $streamId,
            [
                [':method', 'CONNECT'],
                [':protocol', 'webtransport'],
                [':scheme', 'https'],
                [':authority', 'example.test'],
            ],
            false,
        );

        $targets = [$clientConnection, $serverConnection];
        $this->pumpUntil(
            $targets,
            static function () use (&$clientResets): bool {
                return $clientResets !== [];
            },
        );

        self::assertSame(0, $connectRequests);
        self::assertSame([[$streamId, ErrorCode::PROTOCOL_ERROR->value]], $clientResets);
        self::assertFalse($serverConnection->isFailed());
        self::assertSame([], $serverAdapter->sessions());
    }

    #[Test]
    public function streamPendingBufferIsBoundedWithoutCallback(): void
    {
        $transport = new InMemoryStreamTransport();
        $session = new Http2WebTransportSession(
            $transport,
            1,
            true,
            initialMaxData: 2_000_000,
            initialRecvMaxData: 2_000_000,
            initialRecvStreamDataRemoteBidi: 2_000_000,
        );
        $chunk = \str_repeat('a', 600000);
        $capsule = CapsuleCodec::encode(new Capsule(WebTransportCapsule::STREAM, VarInt::encode(0) . $chunk));
        self::assertSame(0, $session->receiveCapsuleData($capsule));
        $stream = $session->receivedStream(0);
        self::assertNotNull($stream);

        try {
            $stream->receive($chunk, false);
            self::fail('Pending WebTransport stream buffer must be bounded');
        } catch (Http3Exception) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function closingSessionReleasesCreditOfQueuedStreamDataAndCleansState(): void
    {
        $payload = \str_repeat('0123456789abcdef', 2500);
        self::assertSame(40000, \strlen($payload));

        // Case A: a unidirectional logical stream is already finished while its
        // capsule data is still queued in pendingIncomingStreams.
        $pair = $this->createLoopbackPair();
        [$clientAdapter, $serverAdapter] = $pair;
        $this->pumpUntil(
            $pair,
            static fn (): bool => $clientAdapter->connection()->isHandshakeComplete()
                && $serverAdapter->connection()->isHandshakeComplete(),
        );
        $serverSession = null;
        $serverAdapter->onConnectRequest(
            static function (int $streamId, array $headers) use ($serverAdapter, &$serverSession): void {
                $serverSession = $serverAdapter->acceptSession($streamId);
            },
        );
        $clientSession = $clientAdapter->openSession('example.test', '/wt', ['x-client' => '1']);
        $this->pumpUntil(
            $pair,
            static function () use ($clientSession, &$serverSession): bool {
                return $clientSession->isEstablished()
                    && $serverSession instanceof Http2WebTransportSession
                    && $serverSession->isEstablished();
            },
        );
        self::assertNotNull($serverSession);

        $uni = $clientSession->openUnidirectionalStream();
        $uni->write($payload, true);
        $this->pumpUntil(
            $pair,
            static function () use ($serverAdapter): bool {
                return $serverAdapter->connection()->stats()['data_payload_bytes_received'] >= 40015;
            },
            5.0,
        );
        self::assertNotSame([], $serverAdapter->connection()->flowControl()->withheldStreamCredits());
        $registry = $this->sessionRegistry($serverSession);
        self::assertCount(1, $registry->pendingIncoming());
        self::assertSame([], $registry->all());

        $serverSession->close(0, 'done');
        $this->pumpUntil(
            $pair,
            static function () use ($clientSession, &$serverSession): bool {
                return $clientSession->isClosed()
                    && $serverSession->isClosed();
            },
        );

        self::assertSame([], $serverAdapter->connection()->flowControl()->withheldStreamCredits());
        self::assertSame(
            65535,
            $serverAdapter->connection()->flowControl()->connectionReceiveWindow()
                + $serverAdapter->connection()->flowControl()->connectionPendingReceiveCredit(),
        );
        self::assertSame([], $registry->all());
        self::assertSame([], $registry->pendingIncoming());
        self::assertSame([], $serverAdapter->sessions());
        self::assertFalse(\property_exists(Http2WebTransportAdapter::class, 'streamSessions'));

        // A second session on the same connection still receives a 40 KB payload.
        $clientSession2 = $clientAdapter->openSession('example.test', '/second', ['x-client' => '2']);
        $this->pumpUntil(
            $pair,
            static function () use ($clientSession2, $serverAdapter): bool {
                $session = $serverAdapter->session($clientSession2->sessionId);

                return $clientSession2->isEstablished() && $session !== null && $session->isEstablished();
            },
        );
        $serverSession2 = $serverAdapter->session($clientSession2->sessionId);
        self::assertNotNull($serverSession2);

        $received = '';
        $finished = false;
        $serverSession2->onStream(
            static function (Http2WebTransportStream $stream) use (&$received, &$finished): void {
                $stream->onData(static function (string $data, bool $fin) use (&$received, &$finished): void {
                    $received .= $data;
                    $finished = $finished || $fin;
                });
            },
        );
        $bidi2 = $clientSession2->openBidirectionalStream();
        $bidi2->write($payload, true);
        $this->pumpUntil(
            $pair,
            static function () use (&$received, &$finished, $payload): bool {
                return $finished && $received === $payload;
            },
            5.0,
        );
        self::assertSame($payload, $received);

        // Case B: an active stream still has queued data when the session closes.
        $pairB = $this->createLoopbackPair();
        [$clientSessionB, $serverSessionB] = $this->establishSession($pairB);
        [$clientAdapterB, $serverAdapterB] = $pairB;
        $bidiB = $clientSessionB->openBidirectionalStream();
        $bidiB->write($payload);
        $this->pumpUntil(
            $pairB,
            static function () use ($serverAdapterB): bool {
                return $serverAdapterB->connection()->stats()['data_payload_bytes_received'] >= 40000;
            },
            5.0,
        );
        self::assertNotSame([], $serverAdapterB->connection()->flowControl()->withheldStreamCredits());

        $serverSessionB->close(0, 'done');
        $this->pumpUntil(
            $pairB,
            static function () use ($clientSessionB, $serverSessionB): bool {
                return $clientSessionB->isClosed() && $serverSessionB->isClosed();
            },
        );

        self::assertSame([], $serverAdapterB->connection()->flowControl()->withheldStreamCredits());
        self::assertSame(
            65535,
            $serverAdapterB->connection()->flowControl()->connectionReceiveWindow()
                + $serverAdapterB->connection()->flowControl()->connectionPendingReceiveCredit(),
        );
        $registryB = $this->sessionRegistry($serverSessionB);
        self::assertSame([], $registryB->all());
        self::assertSame([], $registryB->pendingIncoming());
    }

    #[Test]
    public function partialSettingsPreservePeerValuesAndExplicitZeroBlocksStreams(): void
    {
        $transport = new TestByteTransport();
        $client = new Http2Connection($transport, false);
        $transport->outbound = '';
        $transport->inbound .= FrameCodec::encode((new Settings(
            headerTableSize: 1024,
            enablePush: false,
            maxConcurrentStreams: 100,
            initialWindowSize: 65535,
            maxFrameSize: 32768,
            maxHeaderListSize: 1234,
        ))->toFrame());
        $client->pump();

        self::assertSame(100, $client->peerSettings()->maxConcurrentStreams);
        $streamId = $client->openStream();
        self::assertSame(1, $streamId);

        $transport->inbound .= FrameCodec::encode(Frame::settings(
            \pack('nN', Settings::INITIAL_WINDOW_SIZE, 131072),
        ));
        $client->pump();

        $settings = $client->peerSettings();
        self::assertSame(1024, $settings->headerTableSize);
        self::assertFalse($settings->enablePush);
        self::assertSame(100, $settings->maxConcurrentStreams);
        self::assertSame(131072, $settings->initialWindowSize);
        self::assertSame(32768, $settings->maxFrameSize);
        self::assertSame(1234, $settings->maxHeaderListSize);
        self::assertSame(131072, $client->streamSendWindow(1));

        $transport->inbound .= FrameCodec::encode(Frame::settings(
            \pack('nN', Settings::HEADER_TABLE_SIZE, 2048),
        ));
        $client->pump();
        self::assertSame(131072, $client->peerSettings()->initialWindowSize);
        self::assertSame(131072, $client->streamSendWindow(1));
        self::assertSame(2048, $client->peerSettings()->headerTableSize);

        $transport->inbound .= FrameCodec::encode(Frame::settings(
            \pack('nN', Settings::MAX_CONCURRENT_STREAMS, 0),
        ));
        $client->pump();
        self::assertSame(0, $client->peerSettings()->maxConcurrentStreams);

        try {
            $client->openStream();
            self::fail('Explicit MAX_CONCURRENT_STREAMS=0 must block new streams');
        } catch (Http2TransportException $error) {
            self::assertSame(ErrorCode::REFUSED_STREAM, $error->errorCode);
        }

        // An omitted MAX_CONCURRENT_STREAMS means unlimited, not zero.
        $unlimitedTransport = new TestByteTransport();
        $unlimitedClient = new Http2Connection($unlimitedTransport, false);
        $unlimitedTransport->outbound = '';
        $unlimitedTransport->inbound .= FrameCodec::encode(Frame::settings(
            \pack('nN', Settings::INITIAL_WINDOW_SIZE, 70000),
        ));
        $unlimitedClient->pump();
        self::assertGreaterThan(0, $unlimitedClient->peerSettings()->maxConcurrentStreams);
        self::assertSame(1, $unlimitedClient->openStream());
        self::assertSame(3, $unlimitedClient->openStream());
    }

    #[Test]
    public function sessionStreamTablesAreCleanedAndBounded(): void
    {
        $iterations = Http2WebTransportSession::MAX_TRACKED_STREAMS + 100;
        $transport = new InMemoryStreamTransport();
        $session = new Http2WebTransportSession(
            $transport,
            1,
            true,
            initialRecvMaxStreamsBidi: $iterations,
            initialRecvMaxStreamsUni: $iterations,
        );
        $delivered = 0;
        $session->onStream(static function () use (&$delivered): void {
            $delivered++;
        });

        for ($i = 0; $i < $iterations; $i++) {
            $streamId = 2 + 4 * $i;
            $capsule = new Capsule(WebTransportCapsule::STREAM_FIN, VarInt::encode($streamId));
            $session->receiveCapsuleData(CapsuleCodec::encode($capsule));
            self::assertNull($session->receivedStream($streamId));
        }

        self::assertSame($iterations, $delivered);
        self::assertSame([], $this->sessionRegistry($session)->all());
        self::assertSame([], $this->sessionRegistry($session)->pendingIncoming());

        $pendingSession = new Http2WebTransportSession(
            new InMemoryStreamTransport(),
            1,
            true,
            initialRecvMaxStreamsBidi: Http2WebTransportSession::MAX_PENDING_INCOMING_STREAMS + 5,
        );

        for ($i = 0; $i < Http2WebTransportSession::MAX_PENDING_INCOMING_STREAMS; $i++) {
            $sessionStreamId = 4 * $i;
            $pendingSession->receiveCapsuleData(CapsuleCodec::encode(
                new Capsule(WebTransportCapsule::STREAM, VarInt::encode($sessionStreamId)),
            ));
        }

        $pendingRegistry = $this->sessionRegistry($pendingSession);
        self::assertCount(
            Http2WebTransportSession::MAX_PENDING_INCOMING_STREAMS,
            $pendingRegistry->pendingIncoming(),
        );
        self::assertCount(
            Http2WebTransportSession::MAX_PENDING_INCOMING_STREAMS,
            $pendingRegistry->all(),
        );

        $pendingSession->receiveCapsuleData(CapsuleCodec::encode(
            new Capsule(WebTransportCapsule::STREAM, VarInt::encode(4 * Http2WebTransportSession::MAX_PENDING_INCOMING_STREAMS)),
        ));
        self::assertTrue($pendingSession->isClosed());
        self::assertSame(WebTransportHttp2Settings::WT_ERROR, $pendingSession->protocolErrorCode());
        self::assertSame([], $pendingRegistry->pendingIncoming());
        self::assertSame([], $pendingRegistry->all());

        $activeSession = new Http2WebTransportSession(
            new InMemoryStreamTransport(),
            1,
            true,
            initialRecvMaxStreamsBidi: Http2WebTransportSession::MAX_TRACKED_STREAMS + 5,
        );
        $activeSession->onStream(static function (): void {
        });

        for ($i = 0; $i < Http2WebTransportSession::MAX_TRACKED_STREAMS; $i++) {
            $activeSession->receiveCapsuleData(CapsuleCodec::encode(
                new Capsule(WebTransportCapsule::STREAM, VarInt::encode(4 * $i)),
            ));
        }

        self::assertCount(
            Http2WebTransportSession::MAX_TRACKED_STREAMS,
            $this->sessionRegistry($activeSession)->all(),
        );
        $activeSession->receiveCapsuleData(CapsuleCodec::encode(
            new Capsule(WebTransportCapsule::STREAM, VarInt::encode(4 * Http2WebTransportSession::MAX_TRACKED_STREAMS)),
        ));
        self::assertTrue($activeSession->isClosed());
        self::assertSame(WebTransportHttp2Settings::WT_ERROR, $activeSession->protocolErrorCode());
        self::assertSame([], $this->sessionRegistry($activeSession)->all());
    }

    #[Test]
    public function headerValuesAreValidatedStrictlyPerRfc9113(): void
    {
        $validRequest = [
            [':method', 'GET'],
            [':scheme', 'https'],
            [':authority', 'example.test'],
            [':path', '/'],
        ];
        $invalidValues = [
            "a\x00b",
            "a\x01b",
            "a\x08b",
            "a\x0Bb",
            "a\x0Cb",
            "a\r\nb",
            "a\x1Fb",
            "a\x7Fb",
            " a",
            "a ",
            "\ta",
            "a\t",
        ];

        foreach ($invalidValues as $value) {
            $transport = new TestByteTransport();
            $connection = new Http2Connection($transport, true);
            $this->handshakeRawServer($connection, $transport);
            $transport->outbound = '';
            $headersSeen = 0;
            $connection->onHeaders(static function () use (&$headersSeen): void {
                $headersSeen++;
            });
            $encoder = new HpackEncoder();
            $transport->inbound .= FrameCodec::encode(Frame::headers(
                1,
                $encoder->encode([...$validRequest, ['x-test', $value]]),
                Flags::END_HEADERS,
            ));
            $connection->pump();

            self::assertSame(0, $headersSeen, 'Header value must be rejected: ' . \bin2hex($value));
            self::assertFalse($connection->isFailed());
            $reset = $this->findFrame($transport->outbound, FrameType::RST_STREAM, 1);
            self::assertNotNull($reset);
            self::assertSame(ErrorCode::PROTOCOL_ERROR->value, self::resetErrorCode($reset));
        }

        foreach (['hello world', "a\tb", "x y\tz"] as $value) {
            $transport = new TestByteTransport();
            $connection = new Http2Connection($transport, true);
            $this->handshakeRawServer($connection, $transport);
            $transport->outbound = '';
            $received = null;
            $connection->onHeaders(
                static function (int $streamId, array $headers) use (&$received): void {
                    foreach ($headers as [$name, $headerValue]) {
                        if ($name === 'x-test') {
                            $received = $headerValue;
                        }
                    }
                },
            );
            $encoder = new HpackEncoder();
            $transport->inbound .= FrameCodec::encode(Frame::headers(
                1,
                $encoder->encode([...$validRequest, ['x-test', $value]]),
                Flags::END_HEADERS,
            ));
            $connection->pump();

            self::assertFalse($connection->isFailed());
            self::assertSame($value, $received);
        }

        foreach ($invalidValues as $value) {
            $headers = [...Http2WebTransportSession::connectHeaders('example.test', '/wt'), ['x-test', $value]];
            self::assertFalse(Http2WebTransportSession::isWebTransportConnect($headers));

            try {
                Http2WebTransportSession::validateConnectHeaders($headers);
                self::fail('Invalid connect header value must be rejected');
            } catch (Http3Exception) {
                $this->addToAssertionCount(1);
            }
        }

        $validHeaders = [...Http2WebTransportSession::connectHeaders('example.test', '/wt'), ['x-test', "a b\tc"]];
        self::assertTrue(Http2WebTransportSession::isWebTransportConnect($validHeaders));

        $clientTransport = new TestByteTransport();
        $client = new Http2Connection($clientTransport, false);
        $clientTransport->outbound = '';
        $streamId = $client->openStream();

        try {
            $client->sendHeaders($streamId, [[':method', 'CONNECT'], ['x-test', "a\x01b"]]);
            self::fail('Outgoing header value with control character must be rejected');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function pendingConnectDataIsBoundedReleasedOnAcceptAndOverflowResets(): void
    {
        $transport = new TestByteTransport();
        $connection = new Http2Connection($transport, true, new Settings(maxConcurrentStreams: 1024));
        $adapter = new Http2WebTransportAdapter($connection);
        $transport->inbound .= ConnectionPreface::BYTES . FrameCodec::encode((new Settings())->toFrame());
        $connection->pump();
        $transport->outbound = '';
        $encoder = new HpackEncoder();

        $transport->inbound .= FrameCodec::encode(Frame::headers(
            1,
            $encoder->encode(Http2WebTransportSession::connectHeaders('example.test', '/wt')),
            Flags::END_HEADERS,
        ));
        $adapter->pump();
        $transport->outbound = '';

        $padded = CapsuleCodec::encode(new Capsule(WebTransportCapsule::PADDING, \str_repeat("\0", 100)));
        $transport->inbound .= FrameCodec::encode(Frame::data(1, $padded, false));
        $adapter->pump();

        self::assertNotSame([], $connection->flowControl()->withheldStreamCredits());
        self::assertLessThan(65535, $connection->flowControl()->connectionReceiveWindow());

        $session = $adapter->acceptSession(1);
        self::assertTrue($session->isEstablished());
        self::assertSame([], $connection->flowControl()->withheldStreamCredits());
        self::assertSame(
            65535,
            $connection->flowControl()->connectionReceiveWindow()
                + $connection->flowControl()->connectionPendingReceiveCredit(),
        );

        $transport->outbound = '';
        $transport->inbound .= FrameCodec::encode(Frame::headers(
            3,
            $encoder->encode(Http2WebTransportSession::connectHeaders('example.test', '/reject')),
            Flags::END_HEADERS,
        ));
        $adapter->pump();
        $transport->outbound = '';
        $transport->inbound .= FrameCodec::encode(Frame::data(3, \str_repeat('y', 1024), false));
        $adapter->pump();
        self::assertNotSame([], $connection->flowControl()->withheldStreamCredits());

        $adapter->rejectSession(3, 403, ['x-reason' => 'denied']);
        self::assertSame([], $connection->flowControl()->withheldStreamCredits());
        self::assertSame(
            65535,
            $connection->flowControl()->connectionReceiveWindow()
                + $connection->flowControl()->connectionPendingReceiveCredit(),
        );
        $response = $this->findFrame($transport->outbound, FrameType::HEADERS, 3);
        self::assertNotNull($response);
        self::assertTrue($response->hasFlag(Flags::END_STREAM));
        self::assertNull($adapter->session(3));
        self::assertFalse($connection->isFailed());
    }

    #[Test]
    public function informationalResponsesDoNotCompleteOrRejectSessionAnd101IsRejected(): void
    {
        $transport = new TestByteTransport();
        $connection = new Http2Connection($transport, false);
        $adapter = new Http2WebTransportAdapter($connection);
        $transport->outbound = '';
        $transport->inbound .= FrameCodec::encode($this->wtSettingsFrame([
            WebTransportHttp2Settings::ENABLE_CONNECT_PROTOCOL => 1,
            WebTransportHttp2Settings::WT_ENABLED => 1,
            WebTransportHttp2Settings::WT_INITIAL_MAX_DATA => 1_048_576,
            WebTransportHttp2Settings::WT_INITIAL_MAX_STREAMS_BIDI => 10,
            WebTransportHttp2Settings::WT_INITIAL_MAX_STREAMS_UNI => 10,
            WebTransportHttp2Settings::WT_INITIAL_MAX_STREAM_DATA_UNI => 1_048_576,
            WebTransportHttp2Settings::WT_INITIAL_MAX_STREAM_DATA_BIDI_LOCAL => 1_048_576,
            WebTransportHttp2Settings::WT_INITIAL_MAX_STREAM_DATA_BIDI_REMOTE => 1_048_576,
        ]));
        $adapter->pump();
        $transport->outbound = '';
        $session = $adapter->openSession('example.test', '/wt', [], 1_048_576, 10, 10);
        $encoder = new HpackEncoder();

        $transport->inbound .= FrameCodec::encode(Frame::headers(
            1,
            $encoder->encode([[':status', '103'], ['link', '</style.css>; rel=preload']]),
            Flags::END_HEADERS,
        ));
        $adapter->pump();
        self::assertFalse($connection->isFailed());
        self::assertFalse($session->isClosed());
        self::assertFalse($session->isEstablished());

        $transport->inbound .= FrameCodec::encode(Frame::headers(
            1,
            $encoder->encode([[':status', '200'], ['x-accepted', 'yes']]),
            Flags::END_HEADERS,
        ));
        $adapter->pump();
        self::assertFalse($connection->isFailed());
        self::assertTrue($session->isEstablished());
        self::assertFalse($session->isClosed());

        // Logical WebTransport streams do not create HTTP/2 child HEADERS.
        $logical = $session->openBidirectionalStream();
        $logical->write('hello', true);
        $stats = $connection->stats();
        self::assertSame(1, $stats['header_frames_sent']);

        // 101 Switching Protocols is forbidden in HTTP/2.
        $forbiddenTransport = new TestByteTransport();
        $forbiddenConnection = new Http2Connection($forbiddenTransport, false);
        $forbiddenAdapter = new Http2WebTransportAdapter($forbiddenConnection);
        $forbiddenTransport->outbound = '';
        $forbiddenTransport->inbound .= FrameCodec::encode($this->wtSettingsFrame([
            WebTransportHttp2Settings::ENABLE_CONNECT_PROTOCOL => 1,
            WebTransportHttp2Settings::WT_ENABLED => 1,
            WebTransportHttp2Settings::WT_INITIAL_MAX_DATA => 1_048_576,
            WebTransportHttp2Settings::WT_INITIAL_MAX_STREAMS_BIDI => 10,
            WebTransportHttp2Settings::WT_INITIAL_MAX_STREAMS_UNI => 10,
            WebTransportHttp2Settings::WT_INITIAL_MAX_STREAM_DATA_UNI => 1_048_576,
            WebTransportHttp2Settings::WT_INITIAL_MAX_STREAM_DATA_BIDI_LOCAL => 1_048_576,
            WebTransportHttp2Settings::WT_INITIAL_MAX_STREAM_DATA_BIDI_REMOTE => 1_048_576,
        ]));
        $forbiddenAdapter->pump();
        $forbiddenTransport->outbound = '';
        $forbiddenSession = $forbiddenAdapter->openSession('example.test', '/wt', [], 1_048_576, 10, 10);
        $forbiddenEncoder = new HpackEncoder();
        $forbiddenTransport->inbound .= FrameCodec::encode(Frame::headers(
            1,
            $forbiddenEncoder->encode([[':status', '101']]),
            Flags::END_HEADERS,
        ));
        $forbiddenAdapter->pump();
        self::assertFalse($forbiddenConnection->isFailed());
        $reset = $this->findFrame($forbiddenTransport->outbound, FrameType::RST_STREAM, 1);
        self::assertNotNull($reset);
        self::assertSame(ErrorCode::PROTOCOL_ERROR->value, self::resetErrorCode($reset));
        self::assertFalse($forbiddenSession->isEstablished());
        self::assertTrue($forbiddenSession->isClosed());
    }

    #[Test]
    public function goAwayWithoutErrorSignalsDrainAndKeepsSessionOpen(): void
    {
        $transport = new TestByteTransport();
        $connection = new Http2Connection($transport, false);
        $adapter = new Http2WebTransportAdapter($connection);
        $transport->outbound = '';
        $transport->inbound .= FrameCodec::encode($this->wtSettingsFrame([
            WebTransportHttp2Settings::ENABLE_CONNECT_PROTOCOL => 1,
            WebTransportHttp2Settings::WT_ENABLED => 1,
            WebTransportHttp2Settings::WT_INITIAL_MAX_DATA => 1_048_576,
            WebTransportHttp2Settings::WT_INITIAL_MAX_STREAMS_BIDI => 10,
            WebTransportHttp2Settings::WT_INITIAL_MAX_STREAMS_UNI => 10,
            WebTransportHttp2Settings::WT_INITIAL_MAX_STREAM_DATA_UNI => 1_048_576,
            WebTransportHttp2Settings::WT_INITIAL_MAX_STREAM_DATA_BIDI_LOCAL => 1_048_576,
            WebTransportHttp2Settings::WT_INITIAL_MAX_STREAM_DATA_BIDI_REMOTE => 1_048_576,
        ]));
        $adapter->pump();
        $transport->outbound = '';
        $session = $adapter->openSession('example.test', '/wt', [], 1_048_576, 10, 10);
        $encoder = new HpackEncoder();
        $transport->inbound .= FrameCodec::encode(Frame::headers(
            1,
            $encoder->encode([[':status', '200']]),
            Flags::END_HEADERS,
        ));
        $adapter->pump();
        self::assertTrue($session->isEstablished());
        $transport->outbound = '';
        $transport->inbound .= FrameCodec::encode(GoAway::encode(1, ErrorCode::NO_ERROR, 'graceful'));
        $adapter->pump();

        self::assertNotNull($connection->receivedGoAway());
        self::assertTrue($session->isDraining());
        self::assertFalse($session->isClosed());
        $drainingStream = $session->openBidirectionalStream();
        self::assertSame(0, $drainingStream->receivedDataBytes());
    }

    #[Test]
    public function serverSessionUsesAcknowledgedSettingsSnapshotAtConnectTime(): void
    {
        $transport = new TestByteTransport();
        $connection = new Http2Connection(
            $transport,
            true,
            new Settings(maxConcurrentStreams: 64),
            extraSettings: [
                WebTransportHttp2Settings::ENABLE_CONNECT_PROTOCOL => 1,
                WebTransportHttp2Settings::WT_ENABLED => 1,
                WebTransportHttp2Settings::WT_INITIAL_MAX_DATA => 100,
                WebTransportHttp2Settings::WT_INITIAL_MAX_STREAMS_BIDI => 10,
                WebTransportHttp2Settings::WT_INITIAL_MAX_STREAMS_UNI => 10,
                WebTransportHttp2Settings::WT_INITIAL_MAX_STREAM_DATA_UNI => 100,
                WebTransportHttp2Settings::WT_INITIAL_MAX_STREAM_DATA_BIDI_LOCAL => 100,
                WebTransportHttp2Settings::WT_INITIAL_MAX_STREAM_DATA_BIDI_REMOTE => 100,
            ],
        );
        $adapter = new Http2WebTransportAdapter($connection);
        $transport->outbound = '';
        $transport->inbound .= ConnectionPreface::BYTES
            . FrameCodec::encode((new Settings(maxConcurrentStreams: 64))->toFrame())
            . FrameCodec::encode(Frame::settings('', true));
        $connection->pump();
        self::assertSame(100, $connection->ackedLocalSetting(WebTransportHttp2Settings::WT_INITIAL_MAX_DATA));
        $transport->outbound = '';

        $connection->updateLocalSettings([
            WebTransportHttp2Settings::WT_INITIAL_MAX_DATA => 200,
            WebTransportHttp2Settings::WT_INITIAL_MAX_STREAM_DATA_BIDI_LOCAL => 200,
        ]);
        $transport->outbound = '';

        $encoder = new HpackEncoder();
        $pendingStream = null;
        $adapter->onConnectRequest(
            static function (int $streamId, array $headers) use (&$pendingStream): void {
                $pendingStream = $streamId;
            },
        );
        $transport->inbound .= FrameCodec::encode(Frame::headers(
            1,
            $encoder->encode(Http2WebTransportSession::connectHeaders('example.test', '/first')),
            Flags::END_HEADERS,
        ));
        $adapter->pump();
        self::assertSame(1, $pendingStream);

        // Peer acknowledges the SETTINGS update after sending CONNECT.
        $transport->inbound .= FrameCodec::encode(Frame::settings('', true));
        $adapter->pump();
        self::assertSame(200, $connection->ackedLocalSetting(WebTransportHttp2Settings::WT_INITIAL_MAX_DATA));

        $firstSession = $adapter->acceptSession(1);
        self::assertSame(200, $firstSession->receiveMaxData());
        self::assertSame(10, $firstSession->receiveMaxStreams(true));

        $transport->inbound .= FrameCodec::encode(Frame::headers(
            3,
            $encoder->encode(Http2WebTransportSession::connectHeaders('example.test', '/second')),
            Flags::END_HEADERS,
        ));
        $adapter->pump();
        self::assertSame(3, $pendingStream);
        $secondSession = $adapter->acceptSession(3);
        self::assertSame(200, $secondSession->receiveMaxData());
        self::assertSame(10, $secondSession->receiveMaxStreams(true));
    }

    private static function resetErrorCode(Frame $reset): int
    {
        $unpacked = \unpack('N', $reset->payload);
        self::assertIsArray($unpacked);

        return $unpacked[1];
    }

    private function sessionRegistry(Http2WebTransportSession $session): StreamRegistry
    {
        $property = new ReflectionProperty(Http2WebTransportSession::class, 'streams');
        $registry = $property->getValue($session);

        if (!$registry instanceof StreamRegistry) {
            self::fail('Session streams must be backed by StreamRegistry');
        }

        return $registry;
    }

    /**
     * @return array{0: Http2WebTransportAdapter, 1: Http2WebTransportAdapter}
     */
    private function createLoopbackPair(?Settings $clientSettings = null, ?Settings $serverSettings = null): array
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
        \fclose($listener);
        self::assertIsResource($serverStream);

        $clientExtras = [
            WebTransportHttp2Settings::WT_INITIAL_MAX_DATA => 1_048_576,
            WebTransportHttp2Settings::WT_INITIAL_MAX_STREAMS_UNI => 100,
            WebTransportHttp2Settings::WT_INITIAL_MAX_STREAMS_BIDI => 100,
            WebTransportHttp2Settings::WT_INITIAL_MAX_STREAM_DATA_UNI => 400000,
            WebTransportHttp2Settings::WT_INITIAL_MAX_STREAM_DATA_BIDI_LOCAL => 400000,
            WebTransportHttp2Settings::WT_INITIAL_MAX_STREAM_DATA_BIDI_REMOTE => 400000,
        ];
        $serverExtras = WebTransportHttp2Settings::webTransportServerExtras($clientExtras);
        $clientConnection = new Http2Connection(
            new StreamByteTransport($clientStream),
            false,
            $clientSettings,
            extraSettings: $clientExtras,
        );
        $serverConnection = new Http2Connection(
            new StreamByteTransport($serverStream),
            true,
            $serverSettings,
            extraSettings: $serverExtras,
        );

        return [new Http2WebTransportAdapter($clientConnection), new Http2WebTransportAdapter($serverConnection)];
    }

    /**
     * @param array<int, int> $extras
     */
    private function wtSettingsFrame(array $extras): Frame
    {
        $payload = (new Settings(maxConcurrentStreams: 100))->toFrame()->payload;

        foreach ($extras as $id => $value) {
            $payload .= \pack('nN', $id, $value);
        }

        return Frame::settings($payload);
    }

    /**
     * @param array{0: Http2WebTransportAdapter, 1: Http2WebTransportAdapter} $pair
     * @return array{0: Http2WebTransportSession, 1: Http2WebTransportSession}
     */
    private function establishSession(array $pair, int $initialMaxData = 1_048_576): array
    {
        [$clientAdapter, $serverAdapter] = $pair;
        $this->pumpUntil(
            $pair,
            static fn (): bool => $clientAdapter->connection()->isHandshakeComplete()
                && $serverAdapter->connection()->isHandshakeComplete(),
        );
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
     * @param array<int, Http2Connection|Http2WebTransportAdapter> $targets
     */
    private function pumpUntil(array $targets, callable $condition, float $timeout = 2.0): void
    {
        $deadline = \hrtime(true) + (int) ($timeout * 1_000_000_000);

        do {
            $activity = false;

            foreach ($targets as $target) {
                if ($target->pump()) {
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

        self::fail('Timed out waiting for HTTP/2 hardening condition');
    }

    #[Test]
    public function standardSettingsUpdatesReconfigureFrameParserAndHpackDecoder(): void
    {
        $transport = new TestByteTransport();
        $connection = new Http2Connection($transport, true, new Settings(
            headerTableSize: 4096,
            enablePush: false,
            maxConcurrentStreams: 64,
            initialWindowSize: 65535,
            maxFrameSize: 16384,
            maxHeaderListSize: 65536,
        ));
        $this->handshakeRawServer($connection, $transport);
        $transport->outbound = '';
        $transport->inbound .= FrameCodec::encode(Frame::settings('', true));
        $connection->pump();

        $connection->updateLocalSettings([
            Settings::MAX_FRAME_SIZE => 32768,
            Settings::HEADER_TABLE_SIZE => 8192,
        ]);
        $transport->inbound .= FrameCodec::encode(Frame::settings('', true));
        $connection->pump();
        self::assertSame(32768, $connection->ackedLocalSetting(Settings::MAX_FRAME_SIZE));
        self::assertSame(8192, $connection->ackedLocalSetting(Settings::HEADER_TABLE_SIZE));

        $payload = \str_repeat("\0", 20000);
        $raw = \chr(0) . \chr(0x4E) . \chr(0x20) . \chr(0xFA) . \chr(0) . \pack('N', 0) . $payload;
        $before = $connection->stats()['frames_received'];
        $transport->inbound .= $raw;
        $connection->pump();
        $failureCode = $connection->failureCode();
        self::assertFalse($connection->isFailed(), (string) $connection->failureMessage() . ' ' . ($failureCode === null ? 'none' : $failureCode->name));
        self::assertSame($before + 1, $connection->stats()['frames_received']);

        $encoder = new HpackEncoder(8192);
        $block = $encoder->encode([[':method', 'GET'], [':scheme', 'https'], [':authority', 'a'], [':path', '/'], ['x-dynamic', 'value']]);
        $received = null;
        $connection->onHeaders(static function (int $streamId, array $headers) use (&$received): void {
            $received = $headers;
        });
        $transport->inbound .= FrameCodec::encode(Frame::headers(
            1,
            $block,
            Flags::END_HEADERS | Flags::END_STREAM,
        ));
        $connection->pump();
        self::assertFalse($connection->isFailed());
        self::assertNotNull($received);
        self::assertContains(['x-dynamic', 'value'], $received);
    }

    #[Test]
    public function priorityUpdateFrameIsValidatedAndStoredForServerOnly(): void
    {
        $transport = new TestByteTransport();
        $connection = new Http2Connection($transport, true, new Settings(maxConcurrentStreams: 64));
        $this->handshakeRawServer($connection, $transport);
        $transport->outbound = '';

        $transport->inbound .= FrameCodec::encode(new Frame(0x10, 0, 0, \pack('N', 1) . 'u=1, i'));
        $connection->pump();
        self::assertFalse($connection->isFailed());
        $updates = $connection->priorityUpdates();
        self::assertArrayHasKey(1, $updates);
        self::assertSame(1, $updates[1]->urgency);
        self::assertTrue($updates[1]->incremental);

        $transport->inbound .= FrameCodec::encode(new Frame(0x10, 0, 0, \pack('N', 0) . 'u=1'));
        $connection->pump();
        self::assertTrue($connection->isFailed());
        self::assertSame(ErrorCode::PROTOCOL_ERROR, $connection->failureCode());

        $clientTransport = new TestByteTransport();
        $client = new Http2Connection($clientTransport, false);
        $clientTransport->outbound = '';
        $clientTransport->inbound .= FrameCodec::encode((new Settings())->toFrame());
        $client->pump();
        $clientTransport->inbound .= FrameCodec::encode(new Frame(0x10, 0, 0, \pack('N', 1) . 'u=1'));
        $client->pump();
        self::assertTrue($client->isFailed());
        self::assertSame(ErrorCode::PROTOCOL_ERROR, $client->failureCode());
    }

    #[Test]
    public function incompleteCapsuleOnEndStreamClosesSessionWithError(): void
    {
        $transport = new TestByteTransport();
        $connection = new Http2Connection($transport, true, new Settings(maxConcurrentStreams: 64));
        $adapter = new Http2WebTransportAdapter($connection);
        $this->handshakeRawServer($connection, $transport);
        $transport->outbound = '';
        $encoder = new HpackEncoder();

        $transport->inbound .= FrameCodec::encode(Frame::headers(
            1,
            $encoder->encode(Http2WebTransportSession::connectHeaders('example.test', '/wt')),
            Flags::END_HEADERS,
        ));
        $adapter->pump();
        $session = $adapter->acceptSession(1);
        self::assertTrue($session->isEstablished());

        $capsule = CapsuleCodec::encode(new Capsule(WebTransportCapsule::MAX_DATA, VarInt::encode(100)));
        $transport->inbound .= FrameCodec::encode(Frame::data(1, \substr($capsule, 0, -2), true));
        $adapter->pump();

        self::assertTrue($session->isClosed());
        self::assertSame(WebTransportHttp2Settings::WT_ERROR, $session->closeErrorCode());
        self::assertFalse($connection->isFailed());
    }

    #[Test]
    public function responseHeaderValidationLocalSupportAndSessionLimitRejections(): void
    {
        $transport = new TestByteTransport();
        $connection = new Http2Connection($transport, true, new Settings(maxConcurrentStreams: 64));
        $adapter = new Http2WebTransportAdapter($connection);
        $this->handshakeRawServer($connection, $transport);
        $transport->outbound = '';
        $encoder = new HpackEncoder();

        $transport->inbound .= FrameCodec::encode(Frame::headers(
            1,
            $encoder->encode(Http2WebTransportSession::connectHeaders('example.test', '/wt')),
            Flags::END_HEADERS,
        ));
        $adapter->pump();
        $transport->outbound = '';

        foreach ([101, 200] as $invalidStatus) {
            try {
                $adapter->rejectSession(1, $invalidStatus);
                self::fail('Invalid rejection status must fail');
            } catch (Http3Exception) {
                $this->addToAssertionCount(1);
            }
        }

        try {
            $adapter->rejectSession(1, 403, ['connection' => 'close']);
            self::fail('Forbidden rejection response header must fail');
        } catch (Http3Exception) {
            $this->addToAssertionCount(1);
        }

        $transport->inbound .= FrameCodec::encode(Frame::headers(
            3,
            $encoder->encode(Http2WebTransportSession::connectHeaders('example.test', '/second')),
            Flags::END_HEADERS,
        ));
        $adapter->pump();
        $transport->outbound = '';

        try {
            $adapter->acceptSession(3, ['connection' => 'close']);
            self::fail('Forbidden response header must fail');
        } catch (Http3Exception) {
            $this->addToAssertionCount(1);
        }

        try {
            $adapter->acceptSession(3, [':status' => '200']);
            self::fail('Duplicate status pseudo-header must fail');
        } catch (Http3Exception) {
            $this->addToAssertionCount(1);
        }

        $adapter->rejectSession(3, 403, ['x-reason' => 'no']);
        $rejected = $this->findFrame($transport->outbound, FrameType::HEADERS, 3);
        self::assertNotNull($rejected);
        $transport->outbound = '';

        $connection->updateLocalSettings([WebTransportHttp2Settings::WT_ENABLED => 0]);
        $transport->outbound = '';
        $transport->inbound .= FrameCodec::encode(Frame::headers(
            5,
            $encoder->encode(Http2WebTransportSession::connectHeaders('example.test', '/disabled')),
            Flags::END_HEADERS,
        ));
        $adapter->pump();
        $disabledRejection = $this->findFrame($transport->outbound, FrameType::HEADERS, 5);
        self::assertNotNull($disabledRejection);
        self::assertTrue($disabledRejection->hasFlag(Flags::END_STREAM));

        $limitTransport = new TestByteTransport();
        $limitConnection = new Http2Connection($limitTransport, true, new Settings(maxConcurrentStreams: 64));
        $limitAdapter = new Http2WebTransportAdapter($limitConnection, 1);
        $this->handshakeRawServer($limitConnection, $limitTransport);
        $limitTransport->outbound = '';
        $limitEncoder = new HpackEncoder();
        $limitTransport->inbound .= FrameCodec::encode(Frame::headers(
            1,
            $limitEncoder->encode(Http2WebTransportSession::connectHeaders('example.test', '/first')),
            Flags::END_HEADERS,
        ));
        $limitAdapter->pump();
        $firstSession = $limitAdapter->acceptSession(1);
        self::assertTrue($firstSession->isEstablished());
        $limitTransport->outbound = '';
        $limitTransport->inbound .= FrameCodec::encode(Frame::headers(
            3,
            $limitEncoder->encode(Http2WebTransportSession::connectHeaders('example.test', '/over-limit')),
            Flags::END_HEADERS,
        ));
        $limitAdapter->pump();
        $overLimit = $this->findFrame($limitTransport->outbound, FrameType::HEADERS, 3);
        self::assertNotNull($overLimit);
        self::assertTrue($overLimit->hasFlag(Flags::END_STREAM));
        self::assertCount(1, $limitAdapter->sessions());
    }

    private function handshakeRawServer(Http2Connection $connection, TestByteTransport $transport): void
    {
        $transport->inbound .= ConnectionPreface::BYTES
            . FrameCodec::encode((new Settings())->toFrame());
        $connection->pump();
    }

    /**
     * @return list<Frame>
     */
    private function decodeFrames(string $bytes): array
    {
        $frames = [];
        $offset = 0;
        $total = \strlen($bytes);

        while ($offset + FrameCodec::HEADER_SIZE <= $total) {
            $length = (\ord($bytes[$offset]) << 16)
                | (\ord($bytes[$offset + 1]) << 8)
                | \ord($bytes[$offset + 2]);

            if ($offset + FrameCodec::HEADER_SIZE + $length > $total) {
                break;
            }

            $frames[] = FrameCodec::decode(
                \substr($bytes, $offset, FrameCodec::HEADER_SIZE + $length),
            );
            $offset += FrameCodec::HEADER_SIZE + $length;
        }

        return $frames;
    }

    private function findFrame(string $bytes, FrameType $type, ?int $streamId = null): ?Frame
    {
        foreach ($this->decodeFrames($bytes) as $frame) {
            if ($frame->type === $type->value && ($streamId === null || $frame->streamId === $streamId)) {
                return $frame;
            }
        }

        return null;
    }

    /**
     * @return list<Frame>
     */
    private function findFrames(string $bytes, FrameType $type): array
    {
        $matches = [];

        foreach ($this->decodeFrames($bytes) as $frame) {
            if ($frame->type === $type->value) {
                $matches[] = $frame;
            }
        }

        return $matches;
    }
}

final class TestByteTransport implements ByteTransport
{
    public string $inbound = '';

    public string $outbound = '';

    public bool $eof = false;

    public bool $closed = false;

    public bool $failWrite = false;

    public bool $zeroWrite = false;

    public function read(): string
    {
        if ($this->closed || $this->eof) {
            return '';
        }

        $chunk = $this->inbound;
        $this->inbound = '';

        return $chunk;
    }

    public function write(string $data): int
    {
        if ($this->closed || $this->eof) {
            return 0;
        }

        if ($this->failWrite) {
            $this->eof = true;

            return 0;
        }

        if ($this->zeroWrite) {
            return 0;
        }

        $this->outbound .= $data;

        return \strlen($data);
    }

    public function isEof(): bool
    {
        return $this->eof;
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    public function close(): void
    {
        $this->closed = true;
    }
}
