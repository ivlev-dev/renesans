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
        self::assertContains([':authority', 'example.test'], $headers);
        self::assertContains([':path', '/wt'], $headers);
        self::assertContains(['x-test', '1'], $headers);
        Http2WebTransportSession::validateConnectHeaders($headers);

        foreach ([
            [[':method', 'GET'], [':protocol', 'webtransport']],
            [[':method', 'CONNECT']],
            [[':method', 'CONNECT'], [':protocol', 'webtransport-h3']],
        ] as $invalid) {
            try {
                Http2WebTransportSession::validateConnectHeaders($invalid);
                self::fail('Non-WebTransport extended CONNECT must be rejected');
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
        self::assertFalse($rejectedAfterInformational->isEstablished());

        $switchingProtocols = new Http2WebTransportSession(new InMemoryStreamTransport(), 1, false);
        $switchingProtocols->handleResponseHeaders([[':status', '101']]);
        self::assertTrue($switchingProtocols->isClosed());
        self::assertFalse($switchingProtocols->isEstablished());
    }

    #[Test]
    public function roundTripsStreamsDatagramsCapsulesAndSessionLifecycleOverInMemoryHttp2Transport(): void
    {
        $clientTransport = new InMemoryStreamTransport(1);
        $serverTransport = new InMemoryStreamTransport(2);
        $clientSession = null;
        $serverSession = null;
        $connectHeaders = null;
        $responseHeaders = null;

        $clientTransport->onHeaders(static function (int $streamId, array $headers) use ($serverTransport, &$serverSession, &$connectHeaders): void {
            $connectHeaders = $headers;
            $serverSession = Http2WebTransportSession::acceptServer(
                $serverTransport,
                $streamId,
                $headers,
                ['x-accepted' => 'yes'],
                200,
                100,
                1,
                1,
            );
        });
        $serverTransport->onHeaders(static function (int $streamId, array $headers) use (&$responseHeaders): void {
            $responseHeaders = ['streamId' => $streamId, 'headers' => $headers];
        });
        $clientTransport->onOpenStream(static function (int $sessionId, int $streamId, bool $bidirectional) use (&$serverSession): void {
            if ($serverSession !== null) {
                $serverSession->acceptRemoteStream($streamId, $bidirectional, '', false);
            }
        });
        $serverTransport->onOpenStream(static function (int $sessionId, int $streamId, bool $bidirectional) use (&$clientSession): void {
            if ($clientSession !== null) {
                $clientSession->acceptRemoteStream($streamId, $bidirectional, '', false);
            }
        });
        $clientTransport->onData(static function (int $sessionId, int $streamId, string $data, bool $fin) use (&$serverSession): void {
            if ($serverSession === null) {
                return;
            }

            if ($streamId === $serverSession->sessionId) {
                $serverSession->receiveCapsuleData($data);
            } else {
                $serverSession->receiveStreamData($streamId, $data, $fin);
            }
        });
        $serverTransport->onData(static function (int $sessionId, int $streamId, string $data, bool $fin) use (&$clientSession): void {
            if ($clientSession === null) {
                return;
            }

            if ($streamId === $clientSession->sessionId) {
                $clientSession->receiveCapsuleData($data);
            } else {
                $clientSession->receiveStreamData($streamId, $data, $fin);
            }
        });
        $clientTransport->onDatagram(static function (int $sessionId, string $payload) use (&$serverSession): void {
            $serverSession?->deliverDatagram($payload);
        });
        $serverTransport->onDatagram(static function (int $sessionId, string $payload) use (&$clientSession): void {
            $clientSession?->deliverDatagram($payload);
        });
        $clientTransport->onReset(static function (int $sessionId, int $streamId, int $errorCode) use (&$serverSession): void {
            $serverSession?->handleStreamReset($streamId, $errorCode);
        });
        $serverTransport->onReset(static function (int $sessionId, int $streamId, int $errorCode) use (&$clientSession): void {
            $clientSession?->handleStreamReset($streamId, $errorCode);
        });

        $clientSession = Http2WebTransportSession::openClient($clientTransport, 'example.test', '/wt', [], 8, 1, 1);
        self::assertFalse($clientSession->isEstablished());
        self::assertNotNull($connectHeaders);
        self::assertNotNull($responseHeaders);
        self::assertSame($clientSession->sessionId, $responseHeaders['streamId']);
        self::assertContains([':status', '200'], $responseHeaders['headers']);
        self::assertContains(['x-accepted', 'yes'], $responseHeaders['headers']);
        self::assertInstanceOf(Http2WebTransportSession::class, $serverSession);
        self::assertTrue($serverSession->isEstablished());

        $clientSession->handleResponseHeaders($responseHeaders['headers']);
        self::assertTrue($clientSession->isEstablished());
        self::assertSame('webtransport', $this->headerValue($clientSession->lastConnectHeaders(), ':protocol'));
        self::assertTrue(Http2WebTransportSession::isWebTransportConnect($connectHeaders));

        $serverStreams = [];
        $serverData = [];
        $serverSession->onStream(static function (Http2WebTransportStream $stream) use (&$serverStreams, &$serverData): void {
            $serverStreams[$stream->id()] = $stream;
            $stream->onData(static function (string $data, bool $fin) use ($stream, &$serverData): void {
                $serverData[] = [$stream->id(), $data, $fin];

                if ($stream->canWrite()) {
                    $stream->write('echo:' . $data, $fin);
                }
            });
        });

        $clientData = [];
        $bidi = $clientSession->openBidirectionalStream();
        $bidi->onData(static function (string $data, bool $fin) use (&$clientData): void {
            $clientData[] = [$data, $fin];
        });
        $bidi->write('hello', true);

        self::assertContains([$bidi->id(), 'hello', true], $serverData);
        self::assertSame([['echo:hello', true]], $clientData);
        self::assertTrue($bidi->isRemoteFinished());
        self::assertArrayHasKey($bidi->id(), $serverStreams);
        self::assertTrue($serverStreams[$bidi->id()]->canWrite());
        self::assertFalse($serverStreams[$bidi->id()]->canWrite() === false);

        $uni = $clientSession->openUnidirectionalStream();
        self::assertFalse($uni->canRead());
        self::assertTrue($uni->canWrite());
        $uni->write('uni', true);
        self::assertContains([$uni->id(), 'uni', true], $serverData);
        self::assertFalse($serverStreams[$uni->id()]->canWrite());
        self::assertTrue($serverStreams[$uni->id()]->canRead());

        // Per-session flow control: limit is 4 bytes, larger write is rejected and emits DATA_BLOCKED.
        $blocked = [];
        $serverSession->onBlocked(static function (string $kind, int $limit) use (&$blocked): void {
            $blocked[] = [$kind, $limit];
        });

        try {
            $bidi->write('12345');
            self::fail('WebTransport data limit must be enforced');
        } catch (Http3Exception) {
            $this->addToAssertionCount(1);
        }

        self::assertSame([['data', 8]], $blocked);
        self::assertSame(8, $serverSession->blockedDataLimit());
        self::assertSame(8, $clientSession->sendMaxData());

        $serverSession->grantMaxData(32);
        $serverSession->grantMaxStreams(true, 2);
        self::assertSame(32, $clientSession->sendMaxData());
        $second = $clientSession->openBidirectionalStream();
        $second->write('1234567890', true);
        self::assertContains([$second->id(), '1234567890', true], $serverData);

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

        // Reset propagation across the transport.
        $uni2 = $serverSession->openUnidirectionalStream();
        $uni2->write('x');
        $resetCodes = [];
        $serverClientStream = $clientSession->receivedStream($uni2->id());
        self::assertNotNull($serverClientStream);
        $serverClientStream->onReset(static function (int $errorCode, int $reliableSize) use (&$resetCodes): void {
            $resetCodes[] = [$errorCode, $reliableSize];
        });
        $uni2->reset(77);
        self::assertSame([[77, 0]], $resetCodes);

        // Coalesced capsules with an unknown capsule are parsed; drain/close propagate.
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
        self::assertSame(9, $clientSession->drainErrorCode());
        self::assertSame('grace', $clientSession->drainReason());

        try {
            $clientSession->openBidirectionalStream();
            self::fail('Draining session must reject new streams');
        } catch (Http3Exception) {
            $this->addToAssertionCount(1);
        }

        $clientSession->receiveCapsuleData(
            CapsuleCodec::encode(new Capsule(0xABCDEF, 'ignored'))
            . CapsuleCodec::encode(new Capsule(WebTransportCapsule::STREAMS_BLOCKED_BIDI, VarInt::encode(1))),
        );
        self::assertSame(1, $clientSession->blockedStreamsBidiLimit());
        self::assertFalse($clientSession->isClosed());

        $serverSession->close(42, 'done');
        self::assertTrue($clientSession->isClosed());
        self::assertTrue($clientSession->isClosedByPeer());
        self::assertSame(42, $clientSession->closeErrorCode());
        self::assertSame('done', $clientSession->closeReason());
        self::assertSame(1, $clientClosed);
    }

    #[Test]
    public function transportWithoutDatagramsRejectsSendDatagram(): void
    {
        $transport = new class () implements StreamTransport {
            public function openStream(int $sessionId, bool $bidirectional = true): int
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
        };

        $session = new Http2WebTransportSession($transport, 1, true);

        try {
            $session->sendDatagram('nope');
            self::fail('Transport without DatagramTransport must reject datagrams');
        } catch (Http3Exception) {
            $this->addToAssertionCount(1);
        }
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
