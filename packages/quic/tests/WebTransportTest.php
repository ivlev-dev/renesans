<?php

declare(strict_types=1);

namespace Renesans\Quic\Tests;

use OpenSSLAsymmetricKey;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Quic\Http3\Http3Connection;
use Renesans\Quic\Http3\Http3Request;
use Renesans\Quic\QuicConnection;
use Renesans\Quic\WebTransport\WebTransportSession;
use Renesans\Quic\WebTransport\WebTransportStream;

final class WebTransportTest extends TestCase
{
    #[Test]
    public function establishesSessionAndExchangesBidirectionalUnidirectionalStreamsAndDatagrams(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $clientQuic = QuicConnection::client(insecure: true);
        $serverQuic = QuicConnection::server($certificatePem, $privateKey);
        $server = new Http3Connection($serverQuic, true);
        $client = new Http3Connection($clientQuic, false);
        $serverSession = null;
        $serverStreams = [];
        $serverDatagrams = [];
        $serverClosed = false;
        $clientDatagrams = [];
        $clientStreamData = [];

        $server->onRequest(static function (Http3Request $request) use ($server, &$serverSession, &$serverStreams, &$serverDatagrams, &$serverClosed): void {
            if ($request->protocol !== 'webtransport-h3') {
                $server->respond($request->streamId, 405);

                return;
            }

            $session = $server->acceptWebTransport($request);
            $serverSession = $session;
            $session->onStream(static function (WebTransportStream $stream) use (&$serverStreams): void {
                $stream->onData(static function (string $data, bool $fin) use ($stream, &$serverStreams): void {
                    $serverStreams[] = [$stream->id(), $data, $fin, $stream->canWrite()];

                    if ($stream->canWrite()) {
                        $stream->write('echo:' . $data, $fin);
                    }
                });
            });
            $session->onDatagram(static function (string $data) use ($session, &$serverDatagrams): void {
                $serverDatagrams[] = $data;
                $session->sendDatagram('echo-dg:' . $data);
            });
            $session->onClosed(static function () use (&$serverClosed): void {
                $serverClosed = true;
            });
        });

        $this->pump($clientQuic, $serverQuic, $clientQuic->start());
        self::assertTrue($client->isReady());
        self::assertTrue($server->isReady());
        self::assertTrue($client->supportsWebTransport());
        self::assertTrue($server->supportsWebTransport());

        $clientSession = $client->openWebTransportSession('localhost', '/wt');
        self::assertFalse($clientSession->isEstablished());
        $this->pump($clientQuic, $serverQuic);
        self::assertTrue($clientSession->isEstablished());
        self::assertNotNull($serverSession);
        self::assertTrue($serverSession->isEstablished());
        self::assertSame(0, $clientSession->sessionId);

        $clientSession->onDatagram(static function (string $data) use (&$clientDatagrams): void {
            $clientDatagrams[] = $data;
        });

        $bidi = $clientSession->openBidirectionalStream();
        self::assertSame(4, $bidi->streamId);
        $bidi->onData(static function (string $data, bool $fin) use (&$clientStreamData): void {
            $clientStreamData[] = [$data, $fin];
        });
        $bidi->write('hello', true);
        $this->pump($clientQuic, $serverQuic);

        self::assertContains([4, 'hello', true, true], $serverStreams);
        self::assertSame([['echo:hello', true]], $clientStreamData);
        self::assertTrue($bidi->isRemoteFinished());

        $uni = $clientSession->openUnidirectionalStream();
        self::assertFalse($uni->canRead());
        self::assertTrue($uni->canWrite());
        $uni->write('uni-data', true);
        $this->pump($clientQuic, $serverQuic);
        self::assertContains([$uni->streamId, 'uni-data', true, false], $serverStreams);

        $clientSession->sendDatagram('ping-dg');
        $this->pump($clientQuic, $serverQuic);
        self::assertSame(['ping-dg'], $serverDatagrams);
        self::assertSame(['echo-dg:ping-dg'], $clientDatagrams);

        $clientSession->close(7, 'bye');
        $this->pump($clientQuic, $serverQuic);
        self::assertTrue($clientSession->isClosed());
        self::assertTrue($serverSession->isClosed());
        self::assertTrue($serverClosed);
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

        self::fail('WebTransport datagram pump did not converge');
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
        $certificate = @\openssl_csr_sign($csr, null, $key, 30, ['digest_alg' => 'sha256'], 12345);
        self::assertNotFalse($certificate);
        $pem = '';
        self::assertTrue(\openssl_x509_export($certificate, $pem));

        return [$key, $pem];
    }
}
