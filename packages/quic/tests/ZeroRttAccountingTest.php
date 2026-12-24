<?php

declare(strict_types=1);

namespace Renesans\Quic\Tests;

use OpenSSLAsymmetricKey;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Quic\Packet\ZeroRttPacket;
use Renesans\Quic\PacketCodec;
use Renesans\Quic\QuicConnection;
use Renesans\Quic\Tls\ClientResumptionTicket;
use Renesans\Quic\Tls\ServerTicketStore;

final class ZeroRttAccountingTest extends TestCase
{
    #[Test]
    public function lostZeroRttStreamIsRetransmittedInOneRttExactlyOnce(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $store = new ServerTicketStore();
        $ticket = $this->establishResumptionTicket($store, $privateKey, $certificatePem, 4096);

        $client = QuicConnection::client(resumptionTicket: $ticket, insecure: true);
        $server = QuicConnection::server($certificatePem, $privateKey, ticketStore: $store);
        $received = [];
        $server->onStreamData(static function (int $streamId, string $data, bool $fin) use (&$received): void {
            $received[] = [$streamId, $data, $fin];
        });

        $initial = $client->start();
        $streamId = $client->openBidirectionalStream();
        $client->writeStream($streamId, 'lost-early-stream', true);
        $earlyDatagrams = $client->flush();
        self::assertNotEmpty($earlyDatagrams);
        self::assertInstanceOf(ZeroRttPacket::class, PacketCodec::decode($earlyDatagrams[0]));
        self::assertGreaterThan(0, $client->bytesInFlight());

        $toClient = [];

        foreach ($initial as $datagram) {
            $toClient = [...$toClient, ...$server->receiveDatagram($datagram)];
        }

        self::assertTrue($server->isEarlyDataAccepted());

        // Drop all 0-RTT packets and finish the handshake without them.
        $this->pump($client, $server, $toClient);
        self::assertTrue($client->isConnected());
        self::assertTrue($server->isConnected());
        self::assertTrue($client->isHandshakeConfirmed());
        self::assertSame([], $received);
        self::assertSame('', $server->receivedStreamData($streamId));

        // PTO loss recovery must retransmit the lost 0-RTT STREAM in 1-RTT.
        $retransmissions = $client->onTimeout(\microtime(true) + 5.0);
        self::assertNotEmpty($retransmissions);

        foreach ($retransmissions as $datagram) {
            self::assertNotInstanceOf(ZeroRttPacket::class, PacketCodec::decode($datagram));
        }

        foreach ($retransmissions as $datagram) {
            $server->receiveDatagram($datagram);
        }

        // Late duplicate of the original 0-RTT packet must not deliver again.
        foreach ($earlyDatagrams as $datagram) {
            $server->receiveDatagram($datagram);
        }

        self::assertSame('lost-early-stream', $server->receivedStreamData($streamId));
        self::assertTrue($server->isStreamFinished($streamId));
        self::assertSame('lost-early-stream', \implode('', \array_column($received, 1)));
        self::assertCount(1, \array_filter($received, static fn (array $item): bool => $item[1] !== ''));

        $this->deliverServerAcks($client, $server);
        self::assertSame(0, $client->bytesInFlight());
    }

    #[Test]
    public function zeroRttAcksReleaseCongestionBytesAndRetransmitGapInOneRtt(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $store = new ServerTicketStore();
        $ticket = $this->establishResumptionTicket($store, $privateKey, $certificatePem, 8192);

        $client = QuicConnection::client(resumptionTicket: $ticket, insecure: true);
        $server = QuicConnection::server($certificatePem, $privateKey, ticketStore: $store);
        $initial = $client->start();
        $streamId = $client->openBidirectionalStream();
        $payload = \str_repeat('0123456789', 500);
        $client->writeStream($streamId, $payload, true);
        $earlyDatagrams = $client->flush();
        self::assertGreaterThanOrEqual(5, \count($earlyDatagrams));
        self::assertGreaterThan(0, $client->bytesInFlight());
        self::assertLessThanOrEqual($client->congestionWindow(), $client->bytesInFlight());

        $toClient = [];

        foreach ($initial as $datagram) {
            $toClient = [...$toClient, ...$server->receiveDatagram($datagram)];
        }

        self::assertTrue($server->isEarlyDataAccepted());

        // Deliver all but the second 0-RTT packet; packet-threshold loss
        // detection after the handshake ACK must retransmit the gap.
        $dropped = $earlyDatagrams[1];

        foreach ($earlyDatagrams as $index => $datagram) {
            if ($index === 1) {
                continue;
            }

            $toClient = [...$toClient, ...$server->receiveDatagram($datagram)];
        }

        $this->pump($client, $server, $toClient);

        self::assertSame($payload, $server->receivedStreamData($streamId));
        self::assertTrue($server->isStreamFinished($streamId));

        // The dropped early packet arriving late must be idempotent.
        $server->receiveDatagram($dropped);
        self::assertSame($payload, $server->receivedStreamData($streamId));

        $this->deliverServerAcks($client, $server);
        self::assertSame(0, $client->bytesInFlight());
    }

    #[Test]
    public function acceptedZeroRttIsAcknowledgedInApplicationDataSpace(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $store = new ServerTicketStore();
        $ticket = $this->establishResumptionTicket($store, $privateKey, $certificatePem, 4096);

        $client = QuicConnection::client(resumptionTicket: $ticket, insecure: true);
        $server = QuicConnection::server($certificatePem, $privateKey, ticketStore: $store);
        $initial = $client->start();
        $streamId = $client->openBidirectionalStream();
        $client->writeStream($streamId, 'hello-early', true);
        $earlyDatagrams = $client->flush();
        self::assertNotEmpty($earlyDatagrams);
        self::assertGreaterThan(0, $client->bytesInFlight());

        $toClient = [];

        foreach ($initial as $datagram) {
            $toClient = [...$toClient, ...$server->receiveDatagram($datagram)];
        }

        self::assertTrue($server->isEarlyDataAccepted());

        foreach ($earlyDatagrams as $datagram) {
            $toClient = [...$toClient, ...$server->receiveDatagram($datagram)];
        }

        $this->pump($client, $server, $toClient);
        self::assertTrue($client->isConnected());
        self::assertTrue($client->isEarlyDataAccepted());
        self::assertSame('hello-early', $server->receivedStreamData($streamId));
        self::assertSame(0, $client->bytesInFlight());
    }

    private function establishResumptionTicket(
        ServerTicketStore $store,
        OpenSSLAsymmetricKey|string $privateKey,
        string $certificatePem,
        int $maxEarlyData,
    ): ClientResumptionTicket {
        $client = QuicConnection::client(insecure: true);
        $server = QuicConnection::server($certificatePem, $privateKey, ticketStore: $store);
        $this->exchange($client, $server, $client->start());
        self::assertTrue($client->isConnected());
        self::assertTrue($server->isConnected());

        $ticketDatagrams = $server->issueNewSessionTicket(3600, 0, $maxEarlyData);
        self::assertNotEmpty($ticketDatagrams);

        foreach ($ticketDatagrams as $datagram) {
            $client->receiveDatagram($datagram);
        }

        $ticket = $client->resumptionTicket();
        self::assertNotNull($ticket);

        return $ticket;
    }

    /**
     * @param list<string> $toClient
     */
    private function pump(QuicConnection $client, QuicConnection $server, array $toClient): void
    {
        $toServer = [];

        for ($round = 0; $round < 100; $round++) {
            $nextToServer = [];

            foreach ($toClient as $datagram) {
                $nextToServer = [...$nextToServer, ...$client->receiveDatagram($datagram)];
            }

            $nextToClient = [];

            foreach ($toServer as $datagram) {
                $nextToClient = [...$nextToClient, ...$server->receiveDatagram($datagram)];
            }

            $nextToServer = [...$nextToServer, ...$client->flush()];
            $nextToClient = [...$nextToClient, ...$server->flush()];

            if ($nextToServer === [] && $nextToClient === []) {
                return;
            }

            $toServer = $nextToServer;
            $toClient = $nextToClient;
        }

        self::fail('Handshake/exchange did not converge');
    }

    private function deliverServerAcks(QuicConnection $client, QuicConnection $server): void
    {
        foreach ($server->onTimeout(\microtime(true) + 5.0) as $datagram) {
            $client->receiveDatagram($datagram);
        }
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
        $certificate = @\openssl_csr_sign($csr, null, $key, 365, ['digest_alg' => 'sha256'], 12345);
        self::assertNotFalse($certificate);
        $pem = '';
        self::assertTrue(\openssl_x509_export($certificate, $pem));

        return [$key, $pem];
    }
}
