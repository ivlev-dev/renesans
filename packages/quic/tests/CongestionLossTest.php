<?php

declare(strict_types=1);

namespace Renesans\Quic\Tests;

use OpenSSLAsymmetricKey;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Quic\Congestion\Pacer;
use Renesans\Quic\QuicConnection;

final class CongestionLossTest extends TestCase
{
    #[Test]
    public function pacerUsesTokenBucketAndRateDelay(): void
    {
        $pacer = new Pacer(2000.0, 1.25, 10.0);
        self::assertTrue($pacer->canSend(10.0, 1000, 10000.0));
        $pacer->onPacketSent(1000);
        self::assertFalse($pacer->canSend(10.0, 1500, 10000.0));
        self::assertEqualsWithDelta(0.05, $pacer->delay(10.0, 1500, 10000.0), 0.0001);
        self::assertTrue($pacer->canSend(10.05, 1500, 10000.0));
        $pacer->setCapacity(1200.0);
        self::assertLessThanOrEqual(1200.0, $pacer->tokens());
        $pacer->onAck(400);
        self::assertGreaterThan(1000.0, $pacer->tokens());
    }

    #[Test]
    public function detectsPacketThresholdLossAndRetransmitsLostStreamFrame(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $client = QuicConnection::client(insecure: true);
        $server = QuicConnection::server($certificatePem, $privateKey);
        $this->exchange($client, $server, $client->start());

        $received = '';
        $server->onStreamData(static function (int $id, string $data, bool $fin) use (&$received): void {
            $received .= $data;
        });
        $initialWindow = $client->congestionWindow();
        $streamId = $client->openBidirectionalStream();
        $payload = \str_repeat('abcd', 1000);
        $client->writeStream($streamId, $payload, true);
        $datagrams = $client->flush();
        self::assertGreaterThanOrEqual(4, \count($datagrams));

        // Drop the first packet and deliver the next three so the peer ACKs packet 3.
        $retransmissions = [];

        for ($index = 1; $index <= 3; $index++) {
            $server->receiveDatagram($datagrams[$index]);
        }

        foreach ($server->onTimeout(\microtime(true) + 1.0) as $ack) {
            $retransmissions = [...$retransmissions, ...$client->receiveDatagram($ack)];
        }

        self::assertLessThan($initialWindow, $client->congestionWindow());
        self::assertNotEmpty($retransmissions);

        foreach ($retransmissions as $datagram) {
            $server->receiveDatagram($datagram);
        }

        foreach ($server->onTimeout(\microtime(true) + 1.0) as $ack) {
            $client->receiveDatagram($ack);
        }

        self::assertSame($payload, $received);
        self::assertSame($payload, $server->receivedStreamData($streamId));
        self::assertTrue($server->isStreamFinished($streamId));
        self::assertSame(0, $client->bytesInFlight());

        $metrics = $client->metrics();
        self::assertTrue($metrics->connected);
        self::assertFalse($metrics->closed);
        self::assertGreaterThan(0, $metrics->packetsSent);
        self::assertGreaterThan(0, $metrics->packetsReceived);
        self::assertGreaterThan(0, $metrics->packetsLost);
        self::assertGreaterThan(0, $metrics->retransmissions);
        self::assertSame(0, $metrics->bytesInFlight);
        self::assertSame($client->congestionWindow(), $metrics->congestionWindow);
        self::assertSame($metrics->toArray()['packets_lost'], $metrics->packetsLost);
    }

    #[Test]
    public function detectsTimeThresholdLossWithSmallRtt(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $client = QuicConnection::client(insecure: true);
        $server = QuicConnection::server($certificatePem, $privateKey);
        $this->exchange($client, $server, $client->start());

        $server->onStreamData(static function (int $id, string $data, bool $fin): void {
        });
        $streamId = $client->openBidirectionalStream();
        $client->writeStream($streamId, \str_repeat('a', 1000));
        $first = $client->flush();
        self::assertNotEmpty($first);
        \usleep(30_000);
        $client->writeStream($streamId, \str_repeat('b', 1000));
        $second = $client->flush();
        self::assertNotEmpty($second);

        // Deliver only the second packet; its ACK creates a fresh tiny RTT sample.
        $retransmissions = [];

        foreach ($second as $datagram) {
            $server->receiveDatagram($datagram);
        }

        foreach ($server->onTimeout(\microtime(true) + 1.0) as $ack) {
            $retransmissions = [...$retransmissions, ...$client->receiveDatagram($ack)];
        }

        self::assertNotEmpty($retransmissions);

        foreach ($retransmissions as $datagram) {
            $server->receiveDatagram($datagram);
        }

        self::assertSame(\str_repeat('a', 1000) . \str_repeat('b', 1000), $server->receivedStreamData($streamId));
    }

    #[Test]
    public function congestionWindowLimitsInFlightAndDrainsAfterAcks(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $client = QuicConnection::client(insecure: true);
        $server = QuicConnection::server($certificatePem, $privateKey);
        $this->exchange($client, $server, $client->start());

        $received = '';
        $server->onStreamData(static function (int $id, string $data, bool $fin) use (&$received): void {
            $received .= $data;
        });
        $streamId = $client->openBidirectionalStream();
        $payload = \str_repeat('0123456789', 3000);
        $client->writeStream($streamId, $payload, true);
        $firstBatch = $client->flush();
        self::assertNotEmpty($firstBatch);
        self::assertLessThan(30, \count($firstBatch));
        self::assertGreaterThan(0, $client->bytesInFlight());
        self::assertLessThanOrEqual($client->congestionWindow(), $client->bytesInFlight());

        $toServer = $firstBatch;
        $toClient = [];

        for ($round = 0; $round < 200; $round++) {
            $nextToServer = [];
            $nextToClient = [];

            foreach ($toServer as $datagram) {
                $nextToClient = [...$nextToClient, ...$server->receiveDatagram($datagram)];
            }

            if ($toServer !== []) {
                $nextToClient = [...$nextToClient, ...$server->onTimeout(\microtime(true) + 1.0)];
            }

            foreach ($toClient as $datagram) {
                $nextToServer = [...$nextToServer, ...$client->receiveDatagram($datagram)];
            }

            $nextToServer = [...$nextToServer, ...$client->flush()];
            $nextToClient = [...$nextToClient, ...$server->flush()];

            if ($nextToServer === [] && $nextToClient === []) {
                break;
            }

            $toServer = $nextToServer;
            $toClient = $nextToClient;
        }

        self::assertSame($payload, $received);
        self::assertSame($payload, $server->receivedStreamData($streamId));
        self::assertSame(0, $client->bytesInFlight());
    }

    /**
     * @param list<string> $initial
     */
    private function exchange(QuicConnection $client, QuicConnection $server, array $initial): void
    {
        $toServer = [...$initial, ...$client->flush()];

        for ($round = 0; $round < 100; $round++) {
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
