<?php

declare(strict_types=1);

namespace Renesans\Quic\Tests;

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
use Renesans\Quic\Http3\Http3Exception;
use Renesans\Quic\WebTransport\Http2\ByteTransport;
use Renesans\Quic\WebTransport\Http2\Http2Connection;
use Renesans\Quic\WebTransport\Http2\Http2WebTransportAdapter;
use Renesans\Quic\WebTransport\Http2\Http2WebTransportSession;
use Renesans\Quic\WebTransport\Http2\Http2WebTransportStream;
use Renesans\Quic\WebTransport\Http2\InMemoryStreamTransport;
use Renesans\Quic\WebTransport\Http2\StreamByteTransport;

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
        self::assertSame(ErrorCode::REFUSED_STREAM->value, \unpack('N', $reset->payload)[1]);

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
        self::assertSame(ErrorCode::STREAM_CLOSED->value, \unpack('N', $reset->payload)[1]);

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
        self::assertSame(1, $headersSeen);

        $serverTransport->inbound .= FrameCodec::encode(Frame::headers(1, '', Flags::END_HEADERS));
        $server->pump();

        self::assertSame(1, $headersSeen);
        self::assertFalse($server->isFailed());
        $reset = $this->findFrame($serverTransport->outbound, FrameType::RST_STREAM, 1);
        self::assertNotNull($reset);
        self::assertSame(ErrorCode::STREAM_CLOSED->value, \unpack('N', $reset->payload)[1]);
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
        self::assertSame(ErrorCode::FLOW_CONTROL_ERROR->value, \unpack('N', $reset->payload)[1]);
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
        self::assertSame(ErrorCode::FRAME_SIZE_ERROR->value, \unpack('N', $reset->payload)[1]);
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
            self::assertSame(ErrorCode::PROTOCOL_ERROR->value, \unpack('N', $reset->payload)[1]);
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
        [$clientAdapter, $serverAdapter] = $pair;
        [$clientSession, $serverSession] = $this->establishSession($pair);

        $serverStream = null;
        $serverSession->onStream(
            static function (Http2WebTransportStream $stream) use (&$serverStream): void {
                $serverStream = $stream;
            },
        );

        $payload = \str_repeat('0123456789abcdef', 2500);
        self::assertSame(40000, \strlen($payload));
        $clientStream = $clientSession->openBidirectionalStream();
        $clientStream->write($payload, false);

        $this->pumpUntil(
            $pair,
            static function () use ($serverAdapter): bool {
                return $serverAdapter->connection()->stats()['data_payload_bytes_received'] >= 40000;
            },
        );

        self::assertNotNull($serverStream);
        self::assertFalse($serverStream->isRemoteFinished());
        self::assertSame(0, $serverAdapter->connection()->stats()['window_updates_sent']);
        self::assertSame(65535 - 40000, $serverAdapter->connection()->streamReceiveWindow($serverStream->id()));

        $received = '';
        $finished = false;
        $serverStream->onData(
            static function (string $data, bool $fin) use (&$received, &$finished): void {
                $received .= $data;
                $finished = $finished || $fin;
            },
        );

        self::assertSame($payload, $received);
        self::assertFalse($finished);
        self::assertSame(65535, $serverAdapter->connection()->streamReceiveWindow($serverStream->id()));
        self::assertGreaterThan(0, $serverAdapter->connection()->stats()['window_updates_sent']);
    }

    #[Test]
    public function adapterBoundsPendingDatagramsWhenNoHandlerIsRegistered(): void
    {
        $pair = $this->createLoopbackPair();
        [$clientAdapter, $serverAdapter] = $pair;
        [$clientSession, $serverSession] = $this->establishSession($pair);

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
    public function adapterRejectsNon2xxResponseOnChildStreamAndNotifiesStream(): void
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
        $clientAdapter = new Http2WebTransportAdapter($clientConnection);

        $serverConnection->onHeaders(
            static function (int $streamId, array $headers) use ($serverConnection): void {
                $map = [];

                foreach ($headers as [$name, $value]) {
                    $map[\strtolower($name)] = $value;
                }

                if (isset($map[Http2WebTransportAdapter::HEADER_SESSION_ID])) {
                    $serverConnection->sendHeaders($streamId, [[':status', '403']], false);

                    return;
                }

                if (($map[':protocol'] ?? null) === Http2WebTransportSession::PROTOCOL) {
                    $serverConnection->sendHeaders($streamId, [[':status', '200']], false);
                }
            },
        );

        $clientSession = $clientAdapter->openSession('example.test', '/wt', [], 1_048_576, 10, 10);
        $targets = [$clientAdapter, $serverConnection];
        $this->pumpUntil(
            $targets,
            static fn (): bool => $clientSession->isEstablished(),
        );

        $clientStream = $clientSession->openBidirectionalStream();
        $resets = [];
        $clientStream->onReset(
            static function (int $code, int $reliableSize) use (&$resets): void {
                $resets[] = [$code, $reliableSize];
            },
        );

        $this->pumpUntil(
            $targets,
            static fn (): bool => $clientStream->isReset(),
        );

        self::assertSame([[ErrorCode::CANCEL->value, 0]], $resets);
        self::assertSame(ErrorCode::CANCEL->value, $clientStream->resetErrorCode());
        self::assertFalse($clientConnection->isFailed());
        $property = new ReflectionProperty(Http2WebTransportAdapter::class, 'streamSessions');
        self::assertSame([], $property->getValue($clientAdapter));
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
        $session = new Http2WebTransportSession($transport, 1, true);
        $stream = $session->acceptRemoteStream(3, true);
        $chunk = \str_repeat('a', 600000);
        self::assertFalse($stream->receive($chunk, false));

        try {
            $stream->receive($chunk, false);
            self::fail('Pending WebTransport stream buffer must be bounded');
        } catch (Http3Exception) {
            $this->addToAssertionCount(1);
        }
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
     * @param array<int, ByteTransport|Http2Connection|Http2WebTransportAdapter> $targets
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
