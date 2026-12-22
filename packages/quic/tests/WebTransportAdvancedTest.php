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
        $clientQuic = QuicConnection::client();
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
        $serverSession?->grantMaxData(12);
        $serverSession?->grantMaxStreams(true, 2);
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
        $clientQuic = QuicConnection::client();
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
        $clientQuic = QuicConnection::client();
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
        self::assertNotFalse($csr);
        $certificate = @\openssl_csr_sign($csr, null, $key, 365, ['digest_alg' => 'sha256'], 12345);
        self::assertNotFalse($certificate);
        $pem = '';
        self::assertTrue(\openssl_x509_export($certificate, $pem));

        return [$key, $pem];
    }
}
