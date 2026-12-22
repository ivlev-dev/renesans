<?php

declare(strict_types=1);

namespace Renesans\Quic\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Quic\Http3\Capsule;
use Renesans\Quic\Http3\CapsuleCodec;
use Renesans\Quic\Http3\Http3Exception;
use Renesans\Quic\VarInt;
use Renesans\Quic\WebTransport\Http2\Http2WebTransportSession;
use Renesans\Quic\WebTransport\Http2\Http2WebTransportStream;
use Renesans\Quic\WebTransport\Http2\InMemoryStreamTransport;
use Renesans\Quic\WebTransport\Http2\StreamTransport;
use Renesans\Quic\WebTransport\Http2\WebTransportHttp2Settings;
use Renesans\Quic\WebTransport\WebTransportCapsule;

final class WebTransportHttp2Test extends TestCase
{
    #[Test]
    public function buildsAndValidatesExtendedConnectHeaders(): void
    {
        $headers = Http2WebTransportSession::connectHeaders('example.test', '/wt', ['x-test' => '1']);
        self::assertTrue(Http2WebTransportSession::isWebTransportConnect($headers));
        self::assertContains([':method', 'CONNECT'], $headers);
        self::assertContains([':protocol', 'webtransport'], $headers);
        self::assertContains([':scheme', 'https'], $headers);
        self::assertContains([':authority', 'example.test'], $headers);
        self::assertContains([':path', '/wt'], $headers);
        self::assertContains(['x-test', '1'], $headers);
        Http2WebTransportSession::validateConnectHeaders($headers);

        foreach ([
            [[':method', 'GET'], [':protocol', 'webtransport']],
            [[':method', 'CONNECT']],
            [[':method', 'CONNECT'], [':protocol', 'webtransport-h3']],
            [
                [':method', 'CONNECT'],
                [':protocol', 'webtransport'],
                [':scheme', 'http'],
                [':authority', 'example.test'],
                [':path', '/wt'],
            ],
            [
                [':method', 'CONNECT'],
                [':protocol', 'webtransport'],
                [':scheme', 'https'],
                [':authority', 'example.test'],
                [':path', '/wt'],
                ['webtransport-init', 'bl=oops'],
            ],
        ] as $invalid) {
            try {
                Http2WebTransportSession::validateConnectHeaders($invalid);
                self::fail('Invalid WebTransport extended CONNECT must be rejected');
            } catch (Http3Exception) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function directResponseHeadersReject101AndKeepOtherInformationalResponsesPending(): void
    {
        $informational = new Http2WebTransportSession(new InMemoryStreamTransport(), 1, false);
        $informational->handleResponseHeaders([[':status', '100']]);
        self::assertFalse($informational->isClosed());
        self::assertFalse($informational->isEstablished());
        self::assertFalse($informational->isRejected());
        $informational->handleResponseHeaders([[':status', '103'], ['link', '</style.css>; rel=preload']]);
        self::assertFalse($informational->isClosed());
        self::assertFalse($informational->isEstablished());
        $informational->handleResponseHeaders([[':status', '200']]);
        self::assertTrue($informational->isEstablished());
        self::assertFalse($informational->isClosed());

        $rejectedAfterInformational = new Http2WebTransportSession(new InMemoryStreamTransport(), 1, false);
        $rejectedAfterInformational->handleResponseHeaders([[':status', '103']]);
        $rejectedAfterInformational->handleResponseHeaders([[':status', '403']]);
        self::assertTrue($rejectedAfterInformational->isClosed());
        self::assertTrue($rejectedAfterInformational->isRejected());
        self::assertFalse($rejectedAfterInformational->isEstablished());

        $switchingProtocols = new Http2WebTransportSession(new InMemoryStreamTransport(), 1, false);
        $switchingProtocols->handleResponseHeaders([[':status', '101']]);
        self::assertTrue($switchingProtocols->isClosed());
        self::assertFalse($switchingProtocols->isEstablished());

        $invalidInitResponse = new Http2WebTransportSession(new InMemoryStreamTransport(), 1, false);
        $invalidInitResponse->handleResponseHeaders([[':status', '200'], ['webtransport-init', 'br=bad']]);
        self::assertTrue($invalidInitResponse->isClosed());
        self::assertSame(WebTransportHttp2Settings::WT_ERROR, $invalidInitResponse->protocolErrorCode());
    }

    #[Test]
    public function roundTripsCapsuleStreamsDatagramsBlockedAndSessionLifecycle(): void
    {
        [$clientSession, $serverSession, $serverTransport] = $this->createPairedSessions(
            maxData: 100,
            maxStreamsBidi: 1,
            maxStreamsUni: 1,
        );

        $serverStreams = [];
        $serverData = [];
        $serverSession->onStream(static function (Http2WebTransportStream $stream) use (&$serverStreams, &$serverData): void {
            $serverStreams[$stream->id()] = $stream;
            $stream->onData(static function (string $data, bool $fin) use ($stream, &$serverData): void {
                $serverData[] = [$stream->id(), $data, $fin];

                if ($data !== '' && $stream->canWrite()) {
                    $stream->write('echo:' . $data, false);
                }

                if ($fin && $stream->canWrite()) {
                    $stream->finish();
                }
            });
        });

        $clientData = [];
        $bidi = $clientSession->openBidirectionalStream();
        self::assertSame(0, $bidi->id());
        $bidi->onData(static function (string $data, bool $fin) use (&$clientData): void {
            $clientData[] = [$data, $fin];
        });
        $bidi->write('hello');

        self::assertSame([0, 'hello', false], $serverData[0]);
        self::assertFalse($bidi->isRemoteFinished());
        self::assertArrayHasKey(0, $serverStreams);
        self::assertTrue($serverStreams[0]->canRead());
        self::assertTrue($serverStreams[0]->canWrite());
        self::assertSame(['echo:hello', false], $clientData[0]);

        // Unidirectional client stream uses QUIC-style ID 2 and is write-only locally.
        $uni = $clientSession->openUnidirectionalStream();
        self::assertSame(2, $uni->id());
        self::assertFalse($uni->canRead());
        self::assertTrue($uni->canWrite());
        $uni->write('uni', true);
        self::assertContains([2, 'uni', false], $serverData);
        self::assertContains([2, '', true], $serverData);
        self::assertFalse($serverStreams[2]->canWrite());
        self::assertTrue($serverStreams[2]->canRead());

        // Session flow-control block emits DATA_BLOCKED and raises an error.
        $blocked = [];
        $serverSession->onBlocked(static function (string $kind, int $limit) use (&$blocked): void {
            $blocked[] = [$kind, $limit];
        });

        try {
            $bidi->write(\str_repeat('x', 100));
            self::fail('WebTransport data limit must be enforced');
        } catch (Http3Exception) {
            $this->addToAssertionCount(1);
        }

        self::assertContains([Http2WebTransportSession::BLOCKED_DATA, 100], $blocked);
        self::assertSame(100, $serverSession->blockedDataLimit());
        self::assertSame(100, $clientSession->sendMaxData());

        $serverSession->grantMaxData(200);
        self::assertSame(200, $clientSession->sendMaxData());
        $bidi->write('1234567890');
        self::assertContains([0, '1234567890', false], $serverData);
        $bidi->finish();
        self::assertContains([0, '', true], $serverData);
        self::assertTrue($bidi->isRemoteFinished());
        self::assertSame(['', true], \end($clientData));

        // Stream-count limit -> STREAMS_BLOCKED, then increased.
        try {
            $clientSession->openBidirectionalStream();
            self::fail('WebTransport stream limit must be enforced');
        } catch (Http3Exception) {
            $this->addToAssertionCount(1);
        }

        self::assertContains([Http2WebTransportSession::BLOCKED_STREAMS_BIDI, 1], $blocked);
        self::assertSame(1, $serverSession->blockedStreamsBidiLimit());

        try {
            $clientSession->openUnidirectionalStream();
            self::fail('WebTransport unidirectional stream limit must be enforced');
        } catch (Http3Exception) {
            $this->addToAssertionCount(1);
        }

        self::assertContains([Http2WebTransportSession::BLOCKED_STREAMS_UNI, 1], $blocked);

        $serverSession->grantMaxStreams(true, 3);
        $serverSession->grantMaxStreams(false, 2);
        self::assertSame(3, $clientSession->sendMaxStreams(true));
        self::assertSame(2, $clientSession->sendMaxStreams(false));
        $second = $clientSession->openBidirectionalStream();
        self::assertSame(4, $second->id());
        $secondUni = $clientSession->openUnidirectionalStream();
        self::assertSame(6, $secondUni->id());

        // Server-initiated stream IDs are odd: 1 (bidi), 3 (uni).
        $serverBidi = $serverSession->openBidirectionalStream();
        self::assertSame(1, $serverBidi->id());
        $serverUni = $serverSession->openUnidirectionalStream();
        self::assertSame(3, $serverUni->id());

        // Datagram roundtrip.
        $clientDatagrams = [];
        $serverDatagrams = [];
        $clientSession->onDatagram(static function (string $payload) use (&$clientDatagrams): void {
            $clientDatagrams[] = $payload;
        });
        $serverSession->onDatagram(static function (string $payload) use ($serverSession, &$serverDatagrams): void {
            $serverDatagrams[] = $payload;
            $serverSession->sendDatagram('echo:' . $payload);
        });
        $clientSession->sendDatagram('ping');
        self::assertSame(['ping'], $serverDatagrams);
        self::assertSame(['echo:ping'], $clientDatagrams);

        // Reset propagation: reliable size equals stream data bytes sent.
        $serverBidi->write('abc');
        $clientReset = [];
        $clientServerStream = null;
        $clientSession->onStream(static function (Http2WebTransportStream $stream) use (&$clientServerStream): void {
            if ($stream->id() === 1) {
                $clientServerStream = $stream;
            }
        });
        $serverBidi->write('open');
        self::assertNotNull($clientServerStream);
        $clientServerStream->onReset(static function (int $errorCode, int $reliableSize) use (&$clientReset): void {
            $clientReset[] = [$errorCode, $reliableSize];
        });
        $serverBidi->reset(77);
        self::assertSame([[77, 7]], $clientReset);
        self::assertTrue($serverBidi->isLocalReset());
        self::assertSame(77, $serverBidi->resetErrorCode());

        // STOP_SENDING causes the peer to respond with WT_RESET_STREAM.
        $serverData2 = [];
        $clientSecond = $second; // id 4, client-initiated bidi
        $clientSecond->write('xyz');
        $serverClientStream = $serverSession->receivedStream(4);
        self::assertNotNull($serverClientStream);
        $serverClientStream->onData(static function (string $data, bool $fin) use (&$serverData2): void {
            $serverData2[] = [$data, $fin];
        });
        $serverResets = [];
        $serverClientStream->onReset(static function (int $errorCode, int $reliableSize) use (&$serverResets): void {
            $serverResets[] = [$errorCode, $reliableSize];
        });
        $clientSecond->write('!');
        self::assertSame('!', $serverData2[0][0]);
        $serverClientStream->stopSending(55);
        self::assertTrue($serverClientStream->hasSentStopSending());
        self::assertTrue($clientSecond->isLocalReset());
        self::assertSame([[55, 4]], $serverResets);

        // Coalesced capsules with unknown/PADDING/capsules split across chunks.
        $clientSession->receiveCapsuleData(
            CapsuleCodec::encode(new Capsule(WebTransportCapsule::PADDING, "\0\0\0"))
            . CapsuleCodec::encode(new Capsule(0xABCDEF, 'ignored'))
            . CapsuleCodec::encode(new Capsule(WebTransportCapsule::STREAMS_BLOCKED_BIDI, VarInt::encode(1))),
        );
        self::assertSame(1, $clientSession->blockedStreamsBidiLimit());
        self::assertFalse($clientSession->isClosed());

        // Drain (zero-length payload in draft-16) keeps the session usable.
        $clientDraining = 0;
        $clientClosed = 0;
        $clientSession->onDraining(static function () use (&$clientDraining): void {
            $clientDraining++;
        });
        $clientSession->onClosed(static function () use (&$clientClosed): void {
            $clientClosed++;
        });
        $serverSession->drain(9, 'grace');
        self::assertTrue($clientSession->isDraining());
        self::assertSame(1, $clientDraining);
        self::assertNull($clientSession->drainErrorCode());
        self::assertSame('', $clientSession->drainReason());

        $afterDrain = $clientSession->openBidirectionalStream();
        self::assertSame(8, $afterDrain->id());

        // Close propagates code/reason and closes both sides.
        $serverSession->close(42, 'done');
        self::assertTrue($clientSession->isClosed());
        self::assertTrue($clientSession->isClosedByPeer());
        self::assertSame(42, $clientSession->closeErrorCode());
        self::assertSame('done', $clientSession->closeReason());
        self::assertSame(1, $clientClosed);
        self::assertTrue($serverSession->isClosed());
    }

    #[Test]
    public function enforcesStreamResetsAndMalformedCloseCapsules(): void
    {
        [$clientSession, $serverSession] = $this->createPairedSessions();

        $serverSession->receiveCapsuleData(
            CapsuleCodec::encode(new Capsule(
                WebTransportCapsule::RESET_STREAM,
                VarInt::encode(0) . VarInt::encode(5) . VarInt::encode(0),
            )),
        );
        self::assertTrue($serverSession->isClosed());
        self::assertSame(WebTransportHttp2Settings::WT_STREAM_STATE_ERROR, $serverSession->protocolErrorCode());

        foreach ([
            \pack('N', 1) . "\xFF",
            \pack('N', 1) . \str_repeat('a', 1025),
            'ab',
        ] as $payload) {
            [$clientSession, $serverSession] = $this->createPairedSessions();
            $clientSession->receiveCapsuleData(
                CapsuleCodec::encode(new Capsule(WebTransportCapsule::CLOSE_SESSION, $payload)),
            );
            self::assertTrue($clientSession->isClosed());
            self::assertSame(WebTransportHttp2Settings::WT_ERROR, $clientSession->protocolErrorCode());
        }

        // Data after FIN on a closed stream is a state error.
        [$clientSession, $serverSession] = $this->createPairedSessions();
        $clientStream = $clientSession->openBidirectionalStream();
        $clientStream->finish();
        $serverSession->receiveCapsuleData(CapsuleCodec::encode(new Capsule(
            WebTransportCapsule::STREAM,
            VarInt::encode(0) . 'late',
        )));
        self::assertSame(WebTransportHttp2Settings::WT_STREAM_STATE_ERROR, $serverSession->protocolErrorCode());

        // Outgoing close reasons are truncated at a UTF-8 boundary.
        [$clientSession, $serverSession] = $this->createPairedSessions();
        $serverSession->close(7, \str_repeat('é', 600));
        self::assertLessThanOrEqual(1024, \strlen($clientSession->closeReason()));
        self::assertSame(1, \preg_match('//u', $clientSession->closeReason()));
        self::assertSame(7, $clientSession->closeErrorCode());

        // Non-increasing flow control capsules are session errors.
        [$clientSession, $serverSession] = $this->createPairedSessions();
        $clientSession->receiveCapsuleData(
            CapsuleCodec::encode(new Capsule(WebTransportCapsule::MAX_DATA, VarInt::encode(0))),
        );
        self::assertSame(WebTransportHttp2Settings::WT_FLOW_CONTROL_ERROR, $clientSession->protocolErrorCode());

        [$clientSession] = $this->createPairedSessions();
        $clientSession->receiveCapsuleData(
            CapsuleCodec::encode(new Capsule(WebTransportCapsule::MAX_STREAMS_BIDI, VarInt::encode(0))),
        );
        self::assertSame(WebTransportHttp2Settings::WT_FLOW_CONTROL_ERROR, $clientSession->protocolErrorCode());
    }

    #[Test]
    public function streamFlowControlAndMaxStreamDataCapsulesAreEnforced(): void
    {
        [$clientSession, $serverSession, $serverTransport] = $this->createPairedSessions(
            maxData: 1_000_000,
            maxStreamsBidi: 10,
            maxStreamsUni: 10,
            localBidiSendLimit: 4,
            localBidiRecvLimit: 4,
        );

        $serverStream = null;
        $serverSession->onStream(static function (Http2WebTransportStream $stream) use (&$serverStream): void {
            $serverStream = $stream;
            $stream->onData(static function (): void {
            });
        });
        $stream = $clientSession->openBidirectionalStream();
        $stream->write('abcd');
        self::assertNotNull($serverStream);
        self::assertSame(4, $stream->sentDataBytes());
        self::assertSame(4, $serverStream->receivedDataBytes());

        $blocked = [];
        $serverSession->onBlocked(static function (string $kind, int $limit) use (&$blocked): void {
            $blocked[] = [$kind, $limit];
        });

        try {
            $stream->write('x');
            self::fail('Stream data limit must be enforced');
        } catch (Http3Exception) {
            $this->addToAssertionCount(1);
        }

        self::assertSame([[Http2WebTransportSession::BLOCKED_STREAM_DATA, 4]], $blocked);
        self::assertSame(4, $serverSession->blockedStreamDataLimit(0));

        $serverSession->grantMaxStreamData(0, 10);
        self::assertSame(10, $stream->sendMaxStreamData());
        self::assertSame(10, $serverStream->receiveMaxStreamData());
        $stream->write('efg', true);
        self::assertSame(7, $serverStream->receivedDataBytes());
        self::assertTrue($serverStream->isRemoteFinished());
    }

    #[Test]
    public function encodesStreamDataAndFinAsDraft16Capsules(): void
    {
        $transport = new InMemoryStreamTransport(1);
        $session = new Http2WebTransportSession($transport, 1, true);
        $stream = $session->openBidirectionalStream();
        self::assertSame(1, $stream->id());
        $stream->write('hello', true);

        $decoder = new \Renesans\Quic\Http3\CapsuleDecoder();
        $capsules = [];
        $dataFrames = 0;

        foreach ($transport->sent() as $entry) {
            if ($entry['kind'] !== 'data') {
                continue;
            }

            $dataFrames++;
            self::assertSame(1, $entry['sessionId']);
            self::assertSame(1, $entry['streamId']);
            self::assertFalse($entry['fin']);
            $capsules = [...$capsules, ...$decoder->push($entry['data'])];
        }

        self::assertGreaterThanOrEqual(2, $dataFrames);
        self::assertCount(2, $capsules);
        self::assertSame(WebTransportCapsule::STREAM, $capsules[0]->type);
        self::assertSame(VarInt::encode(1) . 'hello', $capsules[0]->value);
        self::assertSame(WebTransportCapsule::STREAM_FIN, $capsules[1]->type);
        self::assertSame(VarInt::encode(1), $capsules[1]->value);
        self::assertTrue($stream->isLocalReset() === false);
    }

    #[Test]
    public function transportWithoutDatagramsRejectsSendDatagram(): void
    {
        $transport = new class () implements StreamTransport {
            public function openConnectStream(): int
            {
                return 1;
            }

            public function sendHeaders(int $streamId, array $headers, bool $endStream = false): void
            {
            }

            public function sendData(int $sessionId, int $streamId, string $data, bool $fin = false): void
            {
            }

            public function resetStream(int $sessionId, int $streamId, int $errorCode): void
            {
            }

            public function releaseStreamCredit(int $sessionId, int $bytes): void
            {
            }

            public function isConnectStreamClosed(int $sessionId): bool
            {
                return false;
            }
        };

        $session = new Http2WebTransportSession($transport, 1, true);
        self::assertFalse($session->isEstablished());

        try {
            $session->sendDatagram('nope');
            self::fail('Transport without DatagramTransport must reject datagrams');
        } catch (Http3Exception) {
            $this->addToAssertionCount(1);
        }
    }

    /**
     * @return array{0: Http2WebTransportSession, 1: Http2WebTransportSession, 2: InMemoryStreamTransport, 3: InMemoryStreamTransport}
     */
    private function createPairedSessions(
        int $maxData = 1_048_576,
        int $maxStreamsBidi = 100,
        int $maxStreamsUni = 100,
        ?int $localBidiSendLimit = null,
        ?int $localBidiRecvLimit = null,
    ): array {
        $clientTransport = new InMemoryStreamTransport(1);
        $serverTransport = new InMemoryStreamTransport(2);
        /** @var Http2WebTransportSession|null $clientSession */
        $clientSession = null;
        /** @var Http2WebTransportSession|null $serverSession */
        $serverSession = null;
        $responseHeaders = null;
        $connectHeaders = null;

        $routeToServer = static function (int $sessionId, int $streamId, string $data, bool $fin) use (&$serverSession): void {
            if ($serverSession === null) {
                return;
            }

            $serverClosed = $serverSession->isClosed();

            if ($serverClosed) {
                return;
            }

            if ($data !== '') {
                $serverSession->receiveCapsuleData($data);
            }

            if ($fin && !$serverSession->isClosed()) {
                $serverSession->markRemoteClosed(0, '', false);
            }
        };

        $routeToClient = static function (int $sessionId, int $streamId, string $data, bool $fin) use (&$clientSession): void {
            if ($clientSession === null) {
                return;
            }

            $clientClosed = $clientSession->isClosed();

            if ($clientClosed) {
                return;
            }

            if ($data !== '') {
                $clientSession->receiveCapsuleData($data);
            }

            if ($fin && !$clientSession->isClosed()) {
                $clientSession->markRemoteClosed(0, '', false);
            }
        };

        $clientTransport->onHeaders(static function (int $streamId, array $headers) use (
            $serverTransport,
            &$connectHeaders,
            &$serverSession,
            $maxData,
            $maxStreamsBidi,
            $maxStreamsUni,
            $localBidiSendLimit,
            $localBidiRecvLimit,
        ): void {
            $connectHeaders = $headers;
            $serverSession = Http2WebTransportSession::acceptServer(
                $serverTransport,
                $streamId,
                $headers,
                ['x-accepted' => 'yes', ':status' => '200'],
                200,
                $maxData,
                $maxStreamsBidi,
                $maxStreamsUni,
                null,
                null,
                null,
                null,
                $localBidiSendLimit,
                null,
                null,
                null,
                $localBidiRecvLimit,
            );
        });

        $serverTransport->onHeaders(static function (int $streamId, array $headers) use (&$responseHeaders): void {
            $responseHeaders = ['streamId' => $streamId, 'headers' => $headers];
        });
        $clientTransport->onData($routeToServer);
        $serverTransport->onData($routeToClient);
        $clientTransport->onDatagram(static function (int $sessionId, string $payload) use (&$serverSession): void {
            $serverSession?->deliverDatagram($payload);
        });
        $serverTransport->onDatagram(static function (int $sessionId, string $payload) use (&$clientSession): void {
            $clientSession?->deliverDatagram($payload);
        });
        $clientTransport->onReset(static function (int $sessionId, int $streamId, int $errorCode) use (&$serverSession): void {
            if ($serverSession !== null && !$serverSession->isClosed()) {
                $serverSession->markRemoteClosed($errorCode, 'reset', false);
            }
        });
        $serverTransport->onReset(static function (int $sessionId, int $streamId, int $errorCode) use (&$clientSession): void {
            if ($clientSession !== null && !$clientSession->isClosed()) {
                $clientSession->markRemoteClosed($errorCode, 'reset', false);
            }
        });

        $clientSession = Http2WebTransportSession::openClient(
            $clientTransport,
            'example.test',
            '/wt',
            [],
            $maxData,
            $maxStreamsBidi,
            $maxStreamsUni,
            null,
            null,
            null,
            null,
            null,
            $localBidiSendLimit,
            null,
            null,
            $localBidiRecvLimit,
            null,
        );

        self::assertNotNull($connectHeaders);
        self::assertNotNull($responseHeaders);
        self::assertSame($clientSession->sessionId, $responseHeaders['streamId']);
        self::assertContains([':status', '200'], $responseHeaders['headers']);
        self::assertContains(['x-accepted', 'yes'], $responseHeaders['headers']);
        self::assertInstanceOf(Http2WebTransportSession::class, $serverSession);
        self::assertTrue($serverSession->isEstablished());
        $clientSession->handleResponseHeaders($responseHeaders['headers']);
        self::assertTrue($clientSession->isEstablished());

        return [$clientSession, $serverSession, $serverTransport, $clientTransport];
    }

}
