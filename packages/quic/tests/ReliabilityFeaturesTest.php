<?php

declare(strict_types=1);

namespace Renesans\Quic\Tests;

use OpenSSLAsymmetricKey;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Quic\Congestion\CongestionController;
use Renesans\Quic\QuicConnection;
use Renesans\Quic\QuicException;

final class ReliabilityFeaturesTest extends TestCase
{
    #[Test]
    public function congestionControllerSlowStartCongestionAvoidanceAndLoss(): void
    {
        $controller = new CongestionController(12_000, 1200);
        self::assertTrue($controller->canSend(11_000));
        $controller->onPacketSent(1200);
        self::assertSame(1200, $controller->bytesInFlight());

        $initialWindow = $controller->window();
        $controller->onPacketsAcked(1200);
        self::assertSame(0, $controller->bytesInFlight());
        self::assertGreaterThan($initialWindow, $controller->window());

        $controller->onCongestionEvent();
        self::assertSame($controller->window(), $controller->slowStartThreshold());
        self::assertSame(6600, $controller->window());

        for ($i = 0; $i < 10; $i++) {
            $before = $controller->window();
            $controller->onPacketsAcked(1200);
            self::assertGreaterThan($before, $controller->window());
        }
    }

    #[Test]
    public function rotatesConnectionIdsAndRetiresOldId(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $client = QuicConnection::client(insecure: true);
        $server = QuicConnection::server($certificatePem, $privateKey);
        $this->exchange($client, $server, $client->start());

        $client->issueNewConnectionId();
        $this->deliver($client, $server);

        $retire = $server->rotatePeerConnectionId();
        self::assertNotEmpty($retire);
        $this->deliverDatagrams($retire, $client);

        // Server now sends using the newly issued client CID; client must still decrypt it.
        $streamId = $server->openBidirectionalStream();
        $server->writeStream($streamId, 'after-cid-rotation', true);
        $this->deliver($server, $client);
        self::assertSame('after-cid-rotation', $client->receivedStreamData($streamId));

        $server->issueNewConnectionId();
        $this->deliver($server, $client);

        $clientRetire = $client->rotatePeerConnectionId();
        $this->deliverDatagrams($clientRetire, $server);
        $clientStream = $client->openBidirectionalStream();
        $client->writeStream($clientStream, 'client-new-cid', true);
        $this->deliver($client, $server);
        self::assertSame('client-new-cid', $server->receivedStreamData($clientStream));
    }

    #[Test]
    public function pathChallengeResponseValidatesMigrationPath(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $client = QuicConnection::client(insecure: true);
        $server = QuicConnection::server($certificatePem, $privateKey);
        $this->exchange($client, $server, $client->start());

        self::assertFalse($server->isPathValidated());
        $challenges = $server->initiatePathChallenge('12345678');
        self::assertNotEmpty($challenges);

        $responses = [];
        foreach ($challenges as $datagram) {
            $responses = [...$responses, ...$client->receiveDatagram($datagram)];
        }

        self::assertNotEmpty($responses);
        foreach ($responses as $datagram) {
            $server->receiveDatagram($datagram);
        }

        self::assertTrue($server->isPathValidated());

        // Client can validate server path symmetrically.
        $clientChallenges = $client->initiatePathChallenge('abcdefgh');
        $serverResponses = [];
        foreach ($clientChallenges as $datagram) {
            $serverResponses = [...$serverResponses, ...$server->receiveDatagram($datagram)];
        }
        foreach ($serverResponses as $datagram) {
            $client->receiveDatagram($datagram);
        }
        self::assertTrue($client->isPathValidated());
    }

    #[Test]
    public function congestionAccountingTracksInFlightAndAcks(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $client = QuicConnection::client(insecure: true);
        $server = QuicConnection::server($certificatePem, $privateKey);
        $this->exchange($client, $server, $client->start());

        $initialWindow = $client->congestionWindow();
        $streamId = $client->openBidirectionalStream();
        $client->writeStream($streamId, 'congestion-data', true);
        self::assertGreaterThan(0, $client->bytesInFlight());

        $this->deliver($client, $server);
        $server->writeStream($streamId, 'ack', true);
        $this->deliver($server, $client);

        self::assertSame(0, $client->bytesInFlight());
        self::assertGreaterThanOrEqual($initialWindow, $client->congestionWindow());
        self::assertGreaterThan(0, $server->bytesInFlight());

        $secondStream = $client->openBidirectionalStream();
        $client->writeStream($secondStream, 'ack-my-response', true);
        $this->deliver($client, $server);
        self::assertSame(0, $server->bytesInFlight());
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
        $this->deliverDatagrams($from->flush(), $to);
    }

    /**
     * @param list<string> $datagrams
     */
    private function deliverDatagrams(array $datagrams, QuicConnection $to): void
    {
        foreach ($datagrams as $datagram) {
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
        $certificate = @\openssl_csr_sign($csr, null, $key, 365, ['digest_alg' => 'sha256'], 12345);
        self::assertNotFalse($certificate);
        $pem = '';
        self::assertTrue(\openssl_x509_export($certificate, $pem));

        return [$key, $pem];
    }
}
