<?php

declare(strict_types=1);

namespace Renesans\Quic\Tests;

use OpenSSLAsymmetricKey;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Quic\QuicConnection;
use Renesans\Quic\Transport\TransportParameters;

final class QuicIdleAndPtoTest extends TestCase
{
    #[Test]
    public function idleTimeoutClosesConnectionSilentlyAndUsesAdvertisedMinimum(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $clientParameters = TransportParameters::defaults();
        $clientParameters->maxIdleTimeout = 5000;
        $serverParameters = TransportParameters::defaults();
        $serverParameters->maxIdleTimeout = 1000;

        $client = QuicConnection::client($clientParameters, insecure: true);
        $server = QuicConnection::server($certificatePem, $privateKey, $serverParameters, requireRetry: false);
        $this->exchange($client, $server, $client->start());

        self::assertTrue($client->isConnected());
        $now = \microtime(true);
        $timeout = $client->nextTimeout($now);
        self::assertNotNull($timeout);
        self::assertGreaterThan(0.5, $timeout);
        self::assertLessThanOrEqual(1.1, $timeout);

        $outgoing = $client->onTimeout($now + 2.0);
        self::assertSame([], $outgoing);
        self::assertTrue($client->isClosed());
        self::assertNull($client->nextTimeout($now + 2.0));
    }

    #[Test]
    public function repeatedPtoTimeoutsTerminateConnectionWithNoViablePath(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $client = QuicConnection::client(insecure: true);
        $server = QuicConnection::server($certificatePem, $privateKey, requireRetry: false);
        $this->exchange($client, $server, $client->start());

        $streamId = $client->openBidirectionalStream();
        $client->writeStream($streamId, 'lost-payload', true);
        self::assertNotEmpty($client->flush());

        $now = \microtime(true);

        for ($attempt = 1; $attempt <= 8; $attempt++) {
            $client->onTimeout($now + $attempt * 100.0);

            if ($client->isClosed()) {
                break;
            }
        }

        self::assertTrue($client->isClosed());
        self::assertSame([], $client->onTimeout($now + 1000.0));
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
