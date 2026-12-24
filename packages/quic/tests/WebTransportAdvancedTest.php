<?php

declare(strict_types=1);

namespace Renesans\Quic\Tests;

use OpenSSLAsymmetricKey;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Quic\Http3\Capsule;
use Renesans\Quic\Http3\CapsuleCodec;
use Renesans\Quic\Http3\Http3Connection;
use Renesans\Quic\Http3\Http3Exception;
use Renesans\Quic\Http3\Http3Request;
use Renesans\Quic\Http3\Http3Setting;
use Renesans\Quic\QuicConnection;
use Renesans\Quic\WebTransport\WebTransportCapsule;
use Renesans\Quic\WebTransport\WebTransportSession;
use Renesans\Quic\WebTransport\WebTransportStream;
use Renesans\Quic\VarInt;

final class WebTransportAdvancedTest extends TestCase
{
    #[Test]
    public function capsulesEncodeDecodeAndHandlePartialBuffers(): void
    {
        $capsule = new Capsule(WebTransportCapsule::MAX_DATA, VarInt::encode(1024));
        $wire = CapsuleCodec::encode($capsule);
        $offset = 0;
        $decoded = CapsuleCodec::decodeFrom($wire, $offset);

        self::assertNotNull($decoded);
        self::assertSame(WebTransportCapsule::MAX_DATA, $decoded->type);
        self::assertSame(VarInt::encode(1024), $decoded->value);
        self::assertSame(\strlen($wire), $offset);

        $offset = 0;
        self::assertNull(CapsuleCodec::decodeFrom(\substr($wire, 0, -1), $offset));
        self::assertSame(0, $offset);
    }

    #[Test]
    public function appliesFlowControlCapsulesAndEnforcesLimits(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $clientQuic = QuicConnection::client(insecure: true);
        $serverQuic = QuicConnection::server($certificatePem, $privateKey);
        $serverSettings = [
            Http3Setting::ENABLE_CONNECT_PROTOCOL => 1,
            Http3Setting::H3_DATAGRAM => 1,
            Http3Setting::WT_ENABLED => 1,
            Http3Setting::WT_INITIAL_MAX_STREAMS_UNI => 2,
            Http3Setting::WT_INITIAL_MAX_STREAMS_BIDI => 1,
            Http3Setting::WT_INITIAL_MAX_DATA => 4,
        ];
        $server = new Http3Connection($serverQuic, true, $serverSettings);
        $client = new Http3Connection($clientQuic, false);
        $serverSession = null;
        $server->onRequest(static function (Http3Request $request) use ($server, &$serverSession): void {
            $serverSession = $server->acceptWebTransport($request);
        });

        $this->pump($clientQuic, $serverQuic, $clientQuic->start());
        $session = $client->openWebTransportSession('localhost', '/wt');
        $this->pump($clientQuic, $serverQuic);
        self::assertTrue($session->isEstablished());
        self::assertNotNull($serverSession);

        $stream = $session->openBidirectionalStream();

        try {
            $session->openBidirectionalStream();
            self::fail('Second bidi stream must hit session stream limit');
        } catch (Http3Exception) {
            $this->addToAssertionCount(1);
        }

        try {
            $stream->write('12345', true);
            self::fail('Oversized session write must fail before WT_MAX_DATA capsule');
        } catch (Http3Exception) {
            $this->addToAssertionCount(1);
        }

        $stream->write('1234', true);
        $serverSession->grantMaxData(12);
        $serverSession->grantMaxStreams(true, 2);
        $this->pump($clientQuic, $serverQuic);

        $stream2 = $session->openBidirectionalStream();
        self::assertSame(8, $stream2->streamId);
        $stream2->write('abcdefgh', true);
        $this->pump($clientQuic, $serverQuic);

        self::assertSame(VarInt::encode(0x41) . VarInt::encode(0) . 'abcdefgh', $serverQuic->receivedStreamData($stream2->streamId));
    }

    #[Test]
    public function buffersEarlyStreamsAndDatagramsBeforeSessionIsRegistered(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $clientQuic = QuicConnection::client(insecure: true);
        $serverQuic = QuicConnection::server($certificatePem, $privateKey);
        $server = new Http3Connection($serverQuic, true);
        $client = new Http3Connection($clientQuic, false);
        $serverSession = null;
        $earlyStreamData = [];
        $earlyDatagrams = [];
        $server->onRequest(static function (Http3Request $request) use ($server, &$serverSession, &$earlyStreamData, &$earlyDatagrams): void {
            $serverSession = $server->acceptWebTransport($request);
            $serverSession->onStream(static function (WebTransportStream $stream) use (&$earlyStreamData): void {
                $stream->onData(static function (string $data, bool $fin) use ($stream, &$earlyStreamData): void {
                    $earlyStreamData[] = [$stream->id(), $data, $fin];
                });
            });
            $serverSession->onDatagram(static function (string $data) use (&$earlyDatagrams): void {
                $earlyDatagrams[] = $data;
            });
        });

        $this->pump($clientQuic, $serverQuic, $clientQuic->start());
        $session = $client->openWebTransportSession('localhost', '/wt');
        // Optimistically send early stream/datagram before server sees CONNECT request.
        $stream = $session->openBidirectionalStream();
        $stream->write('early-data', true);
        $session->sendDatagram('early-datagram');
        $clientDatagrams = $clientQuic->flush();
        self::assertGreaterThanOrEqual(2, \count($clientDatagrams));

        // Deliver all but the first (CONNECT request) datagram first to exercise buffering.
        for ($i = 1; $i < \count($clientDatagrams); $i++) {
            $serverQuic->receiveDatagram($clientDatagrams[$i]);
        }

        $serverQuic->receiveDatagram($clientDatagrams[0]);
        $this->pump($clientQuic, $serverQuic);

        self::assertNotNull($serverSession);
        self::assertTrue($serverSession->isEstablished());
        self::assertContains([4, 'early-data', true], $earlyStreamData);
        self::assertContains('early-datagram', $earlyDatagrams);
    }

    #[Test]
    public function resetStreamSendsResetStreamAtFrameAndReachesPeer(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $clientQuic = QuicConnection::client(insecure: true);
        $serverQuic = QuicConnection::server($certificatePem, $privateKey);
        $server = new Http3Connection($serverQuic, true);
        $client = new Http3Connection($clientQuic, false);
        $serverSession = null;
        $server->onRequest(static function (Http3Request $request) use ($server, &$serverSession): void {
            $serverSession = $server->acceptWebTransport($request);
        });

        $this->pump($clientQuic, $serverQuic, $clientQuic->start());
        $session = $client->openWebTransportSession('localhost', '/wt');
        $this->pump($clientQuic, $serverQuic);
        $stream = $session->openBidirectionalStream();
        $stream->write('partial');
        $stream->reset(7);
        $this->pump($clientQuic, $serverQuic);

        self::assertTrue($serverQuic->isStreamReset($stream->streamId));
        self::assertTrue($serverSession instanceof WebTransportSession);
    }

    #[Test]
    public function sendsBlockedCapsulesAndExposesIncomingBlockedState(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $clientQuic = QuicConnection::client(insecure: true);
        $serverQuic = QuicConnection::server($certificatePem, $privateKey);
        $serverSettings = [
            Http3Setting::ENABLE_CONNECT_PROTOCOL => 1,
            Http3Setting::H3_DATAGRAM => 1,
            Http3Setting::WT_ENABLED => 1,
            Http3Setting::WT_INITIAL_MAX_STREAMS_UNI => 1,
            Http3Setting::WT_INITIAL_MAX_STREAMS_BIDI => 1,
            Http3Setting::WT_INITIAL_MAX_DATA => 4,
        ];
        $server = new Http3Connection($serverQuic, true, $serverSettings);
        $client = new Http3Connection($clientQuic, false);
        $serverSession = null;
        $server->onRequest(static function (Http3Request $request) use ($server, &$serverSession): void {
            $serverSession = $server->acceptWebTransport($request);
        });

        $this->pump($clientQuic, $serverQuic, $clientQuic->start());
        $session = $client->openWebTransportSession('localhost', '/wt');
        $this->pump($clientQuic, $serverQuic);
        self::assertTrue($session->isEstablished());
        self::assertInstanceOf(WebTransportSession::class, $serverSession);

        $blockedEvents = [];
        $serverSession->onBlocked(static function (string $kind, int $limit) use (&$blockedEvents): void {
            $blockedEvents[] = [$kind, $limit];
        });

        $bidi = $session->openBidirectionalStream();
        $uni = $session->openUnidirectionalStream();

        try {
            $session->openBidirectionalStream();
            self::fail('Bidi stream limit must be enforced');
        } catch (Http3Exception) {
            $this->addToAssertionCount(1);
        }

        // Duplicate blocked signal at the same limit is deduplicated.
        try {
            $session->openBidirectionalStream();
            self::fail('Bidi stream limit must still be enforced');
        } catch (Http3Exception) {
            $this->addToAssertionCount(1);
        }

        try {
            $session->openUnidirectionalStream();
            self::fail('Uni stream limit must be enforced');
        } catch (Http3Exception) {
            $this->addToAssertionCount(1);
        }

        try {
            $bidi->write('12345', false);
            self::fail('Data limit must be enforced');
        } catch (Http3Exception) {
            $this->addToAssertionCount(1);
        }

        $this->pump($clientQuic, $serverQuic);

        self::assertSame(3, \count($blockedEvents));
        self::assertContains([WebTransportSession::BLOCKED_STREAMS_BIDI, 1], $blockedEvents);
        self::assertContains([WebTransportSession::BLOCKED_STREAMS_UNI, 1], $blockedEvents);
        self::assertContains([WebTransportSession::BLOCKED_DATA, 4], $blockedEvents);
        self::assertSame(4, $serverSession->blockedDataLimit());
        self::assertSame(1, $serverSession->blockedStreamsBidiLimit());
        self::assertSame(1, $serverSession->blockedStreamsUniLimit());
        self::assertSame(1, $serverSession->blockedStreamsLimit(false));
        self::assertSame(1, $serverSession->blockedStreamsLimit(true));
        self::assertInstanceOf(WebTransportStream::class, $uni);
        self::assertSame(4, $bidi->streamId);
    }

    #[Test]
    public function distinguishesDrainAndCloseSessions(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $clientQuic = QuicConnection::client(insecure: true);
        $serverQuic = QuicConnection::server($certificatePem, $privateKey);
        $server = new Http3Connection($serverQuic, true);
        $client = new Http3Connection($clientQuic, false);
        $serverSession = null;
        $serverReceived = [];
        $server->onRequest(static function (Http3Request $request) use ($server, &$serverSession, &$serverReceived): void {
            $serverSession = $server->acceptWebTransport($request);
            $serverSession->onStream(static function (WebTransportStream $stream) use (&$serverReceived): void {
                $stream->onData(static function (string $data, bool $fin) use (&$serverReceived): void {
                    $serverReceived[] = [$data, $fin];
                });
            });
        });

        $this->pump($clientQuic, $serverQuic, $clientQuic->start());
        $clientSession = $client->openWebTransportSession('localhost', '/wt');
        $this->pump($clientQuic, $serverQuic);
        self::assertTrue($clientSession->isEstablished());
        self::assertInstanceOf(WebTransportSession::class, $serverSession);

        $existing = $clientSession->openBidirectionalStream();

        $clientDraining = 0;
        $clientClosed = 0;
        $clientSession->onDraining(static function () use (&$clientDraining): void {
            $clientDraining++;
        });
        $clientSession->onClosed(static function () use (&$clientClosed): void {
            $clientClosed++;
        });

        $serverSession->drain();
        self::assertTrue($serverSession->isDraining());
        self::assertFalse($serverSession->isClosed());
        $this->pump($clientQuic, $serverQuic);

        self::assertTrue($clientSession->isDraining());
        self::assertFalse($clientSession->isClosed());
        self::assertSame(1, $clientDraining);
        self::assertSame(0, $clientClosed);

        try {
            $clientSession->openBidirectionalStream();
            self::fail('Draining session must not open new streams');
        } catch (Http3Exception) {
            $this->addToAssertionCount(1);
        }

        // Existing streams and datagrams remain usable while draining.
        $existing->write('after-drain', true);
        $clientSession->sendDatagram('during-drain');

        // Direct capsule handling parses optional drain payload as error code + reason.
        $clientSession->handleCapsule(new Capsule(WebTransportCapsule::DRAIN_SESSION, \pack('N', 9) . 'grace'));
        self::assertSame(9, $clientSession->drainErrorCode());
        self::assertSame('grace', $clientSession->drainReason());

        // Ensure the stream data written after drain is delivered before closing.
        $this->pump($clientQuic, $serverQuic);
        self::assertContains(['after-drain', true], $serverReceived);

        $serverSession->close(42, 'done');
        $this->pump($clientQuic, $serverQuic);

        self::assertTrue($clientSession->isClosed());
        self::assertTrue($clientSession->isClosedByPeer());
        self::assertSame(42, $clientSession->closeErrorCode());
        self::assertSame('done', $clientSession->closeReason());
        self::assertSame(1, $clientClosed);
        self::assertTrue($serverSession->isClosed());
        self::assertSame(42, $serverSession->closeErrorCode());
        self::assertSame('done', $serverSession->closeReason());
    }

    #[Test]
    public function propagatesStreamResetsToWebTransportStreamCallbacks(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $clientQuic = QuicConnection::client(insecure: true);
        $serverQuic = QuicConnection::server($certificatePem, $privateKey);
        $server = new Http3Connection($serverQuic, true);
        $client = new Http3Connection($clientQuic, false);
        $serverSession = null;
        $serverStreams = [];
        $server->onRequest(static function (Http3Request $request) use ($server, &$serverSession, &$serverStreams): void {
            $serverSession = $server->acceptWebTransport($request);
            $serverSession->onStream(static function (WebTransportStream $stream) use (&$serverStreams): void {
                $serverStreams[$stream->id()] = $stream;
            });
        });

        $this->pump($clientQuic, $serverQuic, $clientQuic->start());
        $session = $client->openWebTransportSession('localhost', '/wt');
        $this->pump($clientQuic, $serverQuic);
        self::assertInstanceOf(WebTransportSession::class, $serverSession);

        $stream = $session->openBidirectionalStream();
        $stream->write('partial');
        $stream->reset(7);
        $this->pump($clientQuic, $serverQuic);

        $serverStream = $serverStreams[$stream->streamId] ?? null;
        self::assertInstanceOf(WebTransportStream::class, $serverStream);
        self::assertTrue($serverStream->isReset());
        self::assertTrue($serverStream->isRemoteFinished());
        self::assertSame(7, $serverStream->resetErrorCode());
        self::assertSame(10, $serverStream->resetReliableSize());
        self::assertSame(10, $serverQuic->resetReliableSize($stream->streamId));

        $resetEvents = [];
        $serverStream->onReset(static function (int $errorCode, int $reliableSize) use (&$resetEvents): void {
            $resetEvents[] = [$errorCode, $reliableSize];
        });

        $server->pollStreamCancellations();
        self::assertCount(1, $resetEvents);
        self::assertSame([7, 10], $resetEvents[0]);

        $stream2 = $session->openBidirectionalStream();
        $stream2->write('partial-2');
        $this->pump($clientQuic, $serverQuic);
        $serverStream2 = $serverStreams[$stream2->streamId] ?? null;
        self::assertInstanceOf(WebTransportStream::class, $serverStream2);
        $delivered = [];
        $serverStream2->onReset(static function (int $errorCode, int $reliableSize) use (&$delivered): void {
            $delivered[] = [$errorCode, $reliableSize];
        });
        $server->handleStreamReset($stream2->streamId, 33, 7);
        self::assertSame(33, $serverStream2->resetErrorCode());
        self::assertSame(7, $serverStream2->resetReliableSize());
        self::assertSame([[33, 7]], $delivered);
    }

    #[Test]
    public function keepsWebTransportSessionWorkingAcrossCidRotationAndPathValidation(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $clientQuic = QuicConnection::client(insecure: true);
        $serverQuic = QuicConnection::server($certificatePem, $privateKey);
        $server = new Http3Connection($serverQuic, true);
        $client = new Http3Connection($clientQuic, false);
        $serverSession = null;
        $serverMessages = [];
        $serverDatagrams = [];
        $server->onRequest(static function (Http3Request $request) use ($server, &$serverSession, &$serverMessages, &$serverDatagrams): void {
            $serverSession = $server->acceptWebTransport($request);
            $serverSession->onStream(static function (WebTransportStream $stream) use (&$serverMessages): void {
                if (!$stream->canWrite()) {
                    return;
                }

                $stream->onData(static function (string $data, bool $fin) use ($stream, &$serverMessages): void {
                    $serverMessages[] = [$data, $fin];
                    $stream->write('echo:' . $data, $fin);
                });
            });
            $serverSession->onDatagram(static function (string $data) use ($serverSession, &$serverDatagrams): void {
                $serverDatagrams[] = $data;
                $serverSession->sendDatagram('echo:' . $data);
            });
        });

        $this->pump($clientQuic, $serverQuic, $clientQuic->start());
        $session = $client->openWebTransportSession('localhost', '/wt');
        $this->pump($clientQuic, $serverQuic);
        self::assertTrue($session->isEstablished());

        $serverQuic->issueNewConnectionId();
        $this->pump($clientQuic, $serverQuic);
        $retireDatagrams = $clientQuic->rotatePeerConnectionId();

        foreach ($retireDatagrams as $datagram) {
            $serverQuic->receiveDatagram($datagram);
        }

        $this->pump($clientQuic, $serverQuic);

        $challengeDatagrams = $clientQuic->initiatePathChallenge('abcdefgh');
        $responses = [];

        foreach ($challengeDatagrams as $datagram) {
            $responses = [...$responses, ...$serverQuic->receiveDatagram($datagram)];
        }

        foreach ($responses as $datagram) {
            $clientQuic->receiveDatagram($datagram);
        }

        $this->pump($clientQuic, $serverQuic);
        self::assertTrue($clientQuic->isPathValidated());

        $clientDatagrams = [];
        $session->onDatagram(static function (string $data) use (&$clientDatagrams): void {
            $clientDatagrams[] = $data;
        });

        $stream = $session->openBidirectionalStream();
        $received = [];
        $stream->onData(static function (string $data, bool $fin) use (&$received): void {
            $received[] = [$data, $fin];
        });
        $stream->write('after-migration', true);
        $session->sendDatagram('migrated-datagram');
        $this->pump($clientQuic, $serverQuic);

        self::assertContains(['after-migration', true], $serverMessages);
        self::assertContains(['echo:after-migration', true], $received);
        self::assertContains('migrated-datagram', $serverDatagrams);
        self::assertContains('echo:migrated-datagram', $clientDatagrams);
    }

    /**
     * @param list<string> $initial
     */
    private function pump(QuicConnection $client, QuicConnection $server, array $initial = []): void
    {
        $toServer = [...$initial, ...$client->flush()];
        $toClient = $server->flush();

        for ($round = 0; $round < 200; $round++) {
            $nextToServer = [];
            $nextToClient = [];

            foreach ($toServer as $datagram) {
                $nextToClient = [...$nextToClient, ...$server->receiveDatagram($datagram)];
            }

            foreach ($toClient as $datagram) {
                $nextToServer = [...$nextToServer, ...$client->receiveDatagram($datagram)];
            }

            $nextToServer = [...$nextToServer, ...$client->flush()];
            $nextToClient = [...$nextToClient, ...$server->flush()];

            if ($nextToServer === [] && $nextToClient === []) {
                return;
            }

            $toServer = $nextToServer;
            $toClient = $nextToClient;
        }

        self::fail('Datagram pump did not converge');
    }

    /**
     * @return array{0: OpenSSLAsymmetricKey, 1: string}
     */
    private static function generateCertificate(): array
    {
        $key = @\openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name' => 'prime256v1',
        ]);
        self::assertInstanceOf(OpenSSLAsymmetricKey::class, $key);
        $csr = @\openssl_csr_new(['commonName' => 'localhost'], $key, ['digest_alg' => 'sha256']);
        self::assertInstanceOf(\OpenSSLCertificateSigningRequest::class, $csr);
        $certificate = @\openssl_csr_sign($csr, null, $key, 365, ['digest_alg' => 'sha256'], 12345);
        self::assertNotFalse($certificate);
        $pem = '';
        self::assertTrue(\openssl_x509_export($certificate, $pem));

        return [$key, $pem];
    }
}
