<?php

declare(strict_types=1);

namespace Renesans\Quic\Tests;

use OpenSSLAsymmetricKey;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Quic\QuicConnection;
use Renesans\Quic\QuicException;
use Renesans\Quic\Tls\KeyUpdate;

final class KeyUpdateTest extends TestCase
{
    #[Test]
    public function keyUpdateMessageRoundTripsAndRejectsInvalidValues(): void
    {
        $update = new KeyUpdate(true);
        $decoded = KeyUpdate::fromMessage(\Renesans\Quic\Tls\HandshakeMessage::decode($update->encode()));
        self::assertTrue($decoded->requestPeerUpdate);
        self::assertFalse((new KeyUpdate())->requestPeerUpdate);

        foreach (["\x00\x00", "\x02", "\x01\x00"] as $invalidBody) {
            try {
                KeyUpdate::fromMessage(new \Renesans\Quic\Tls\HandshakeMessage(
                    \Renesans\Quic\Tls\HandshakeType::KEY_UPDATE,
                    $invalidBody,
                ));
                self::fail('Invalid KeyUpdate body must fail');
            } catch (QuicException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function rotatesKeysInBothDirectionsAndAnswersRequestedUpdate(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $client = QuicConnection::client(insecure: true);
        $server = QuicConnection::server($certificatePem, $privateKey);
        $this->exchange($client, $server, $client->start());

        // Client-initiated KeyUpdate: next client packet uses rotated keys.
        $clientUpdate = $client->sendKeyUpdate();
        self::assertNotEmpty($clientUpdate);

        foreach ($clientUpdate as $datagram) {
            $server->receiveDatagram($datagram);
        }

        $clientStream = $client->openBidirectionalStream();
        $client->writeStream($clientStream, 'new-client-keys', true);
        $this->deliver($client, $server);
        self::assertSame('new-client-keys', $server->receivedStreamData($clientStream));

        // Server requests key update; client must answer with its own KeyUpdate.
        $serverUpdate = $server->sendKeyUpdate(true);
        self::assertNotEmpty($serverUpdate);
        $clientResponse = [];

        foreach ($serverUpdate as $datagram) {
            $clientResponse = [...$clientResponse, ...$client->receiveDatagram($datagram)];
        }

        self::assertNotEmpty($clientResponse);

        foreach ($clientResponse as $datagram) {
            $server->receiveDatagram($datagram);
        }

        $serverStream = $server->openBidirectionalStream();
        $server->writeStream($serverStream, 'new-server-keys', true);
        $this->deliver($server, $client);
        self::assertSame('new-server-keys', $client->receivedStreamData($serverStream));

        $clientStream2 = $client->openBidirectionalStream();
        $client->writeStream($clientStream2, 'second-client-update', true);
        $this->deliver($client, $server);
        self::assertSame('second-client-update', $server->receivedStreamData($clientStream2));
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

    private function deliver(QuicConnection $from, QuicConnection $to): void
    {
        foreach ($from->flush() as $datagram) {
            $to->receiveDatagram($datagram);
        }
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
