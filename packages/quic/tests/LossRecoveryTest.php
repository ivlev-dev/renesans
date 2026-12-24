<?php

declare(strict_types=1);

namespace Renesans\Quic\Tests;

use OpenSSLAsymmetricKey;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Quic\QuicConnection;

final class LossRecoveryTest extends TestCase
{
    #[Test]
    public function retransmitsLostStreamPacketOnPtoAndStopsAfterAck(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $client = QuicConnection::client(insecure: true);
        $server = QuicConnection::server($certificatePem, $privateKey);
        $this->exchange($client, $server, $client->start());

        $streamId = $client->openBidirectionalStream();
        $serverCallbacks = [];
        $server->onStreamData(static function (int $id, string $data, bool $fin) use (&$serverCallbacks): void {
            $serverCallbacks[] = [$id, $data, $fin];
        });

        self::assertNull($client->nextTimeout());
        $client->writeStream($streamId, 'lost-payload', true);
        $lostDatagrams = $client->flush();
        self::assertNotEmpty($lostDatagrams);

        $now = \microtime(true);
        $timeout = $client->nextTimeout($now);
        self::assertNotNull($timeout);
        self::assertGreaterThan(0.0, $timeout);
        self::assertLessThanOrEqual(0.25, $timeout);

        $retransmitted = $client->onTimeout($now + 1.0);
        self::assertNotEmpty($retransmitted);

        // Deliver the original lost packet too: duplicate STREAM data must be idempotent.
        foreach ([...$lostDatagrams, ...$retransmitted] as $datagram) {
            $server->receiveDatagram($datagram);
        }

        self::assertSame([[0, 'lost-payload', true]], $serverCallbacks);
        self::assertSame('lost-payload', $server->receivedStreamData($streamId));
        self::assertTrue($server->isStreamFinished($streamId));

        // Server response carries ACK for both client packets.
        $server->writeStream($streamId, 'ack', true);

        foreach ($server->flush() as $datagram) {
            $client->receiveDatagram($datagram);
        }

        // The peer response is ack-eliciting, so the client has a delayed ACK timer.
        $client->onTimeout($now + 1.0);
        self::assertNull($client->nextTimeout());
        self::assertSame([], $client->onTimeout($now + 10.0));
    }

    /**
     * @param list<string> $initial
     */
    private function exchange(QuicConnection $client, QuicConnection $server, array $initial): void
    {
        $toServer = [...$initial, ...$client->flush()];

        for ($round = 0; $round < 50; $round++) {
            $toClient = [];

            foreach ($toServer as $datagram) {
                $toClient = [...$toClient, ...$server->receiveDatagram($datagram)];
            }

            $toServer = [];

            foreach ($toClient as $datagram) {
                $toServer = [...$toServer, ...$client->receiveDatagram($datagram)];
            }

            $toServer = [...$toServer, ...$client->flush()];

            if ($toServer === []) {
                return;
            }
        }

        self::fail('Handshake did not converge');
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
