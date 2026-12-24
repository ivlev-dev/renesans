<?php

declare(strict_types=1);

namespace Renesans\Quic\Tests;

use OpenSSLAsymmetricKey;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Quic\ConnectionId;
use Renesans\Quic\Packet\RetryPacket;
use Renesans\Quic\Packet\VersionNegotiationPacket;
use Renesans\Quic\PacketCodec;
use Renesans\Quic\QuicConnection;
use Renesans\Quic\QuicException;
use Renesans\Quic\Tls\CertificateVerify;

final class QuicConnectionTest extends TestCase
{
    #[Test]
    public function completesHandshakeAndExchangesStreamDataOverDatagrams(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $client = QuicConnection::client(insecure: true);
        $server = QuicConnection::server($certificatePem, $privateKey);
        $events = [];
        $client->onConnected(static function () use (&$events): void {
            $events[] = 'client-connected';
        });
        $server->onConnected(static function () use (&$events): void {
            $events[] = 'server-connected';
        });
        $server->onStreamData(static function (int $id, string $data, bool $fin) use (&$events): void {
            $events[] = "server-stream:$id:$data:" . ($fin ? '1' : '0');
        });

        $this->exchange($client, $server);

        self::assertTrue($client->isConnected());
        self::assertTrue($server->isConnected());
        self::assertTrue($client->isHandshakeConfirmed());
        self::assertTrue($server->isHandshakeConfirmed());
        self::assertContains('client-connected', $events);
        self::assertContains('server-connected', $events);
        self::assertNotNull($client->peerTransportParameters());
        self::assertNotNull($server->peerTransportParameters());
        self::assertSame(65_527, $client->peerTransportParameters()->maxDatagramFrameSize);
        self::assertSame(65_527, $server->peerTransportParameters()->maxDatagramFrameSize);
        self::assertNotNull($client->serverCertificate());
        $clientLocalParameters = $client->localTransportParameters();
        self::assertNotNull($clientLocalParameters);
        self::assertNotNull($clientLocalParameters->initialSourceConnectionId);
        $serverLocalParameters = $server->localTransportParameters();
        self::assertNotNull($serverLocalParameters);
        self::assertNotNull($serverLocalParameters->originalDestinationConnectionId);

        $streamId = $client->openBidirectionalStream();
        self::assertSame(0, $streamId);
        $client->writeStream($streamId, 'hello-quic', true);
        $this->exchangeOutgoing($client, $server);

        self::assertSame('hello-quic', $server->receivedStreamData($streamId));
        self::assertTrue($server->isStreamFinished($streamId));
        self::assertContains('server-stream:0:hello-quic:1', $events);

        $serverStream = $server->openBidirectionalStream();
        self::assertSame(1, $serverStream);
        $server->writeStream($serverStream, 'hello-back', true);
        $this->exchangeOutgoing($server, $client);
        self::assertSame('hello-back', $client->receivedStreamData($serverStream));
        self::assertTrue($client->isStreamFinished($serverStream));

        $uni = $server->openUnidirectionalStream();
        self::assertSame(3, $uni);
        $server->writeStream($uni, 'one-way', true);
        $this->exchangeOutgoing($server, $client);
        self::assertSame('one-way', $client->receivedStreamData($uni));
        self::assertTrue($client->isStreamFinished($uni));

        try {
            $client->writeStream($uni, 'forbidden');
            self::fail('Client must not write on server-initiated unidirectional stream');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        $closeDatagrams = $client->close(42, 'bye');
        self::assertTrue($client->isClosed());
        self::assertNotEmpty($closeDatagrams);

        foreach ($closeDatagrams as $datagram) {
            $server->receiveDatagram($datagram);
        }

        self::assertTrue($server->isClosed());
    }

    #[Test]
    public function reassemblesOutOfOrderAndDuplicateStreamDatagrams(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $client = QuicConnection::client(insecure: true);
        $server = QuicConnection::server($certificatePem, $privateKey);
        $this->exchange($client, $server);

        $streamId = $client->openBidirectionalStream();
        $payload = \str_repeat('0123456789', 250);
        $client->writeStream($streamId, $payload, true);
        $datagrams = $client->flush();
        self::assertGreaterThan(1, \count($datagrams));

        $reordered = \array_reverse($datagrams);
        foreach ($reordered as $datagram) {
            $server->receiveDatagram($datagram);
        }

        self::assertSame($payload, $server->receivedStreamData($streamId));
        self::assertTrue($server->isStreamFinished($streamId));

        // Duplicate datagram must be idempotent.
        $server->receiveDatagram($datagrams[0]);
        self::assertSame($payload, $server->receivedStreamData($streamId));
    }

    #[Test]
    public function exchangesQuicDatagramFrames(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $client = QuicConnection::client(insecure: true);
        $server = QuicConnection::server($certificatePem, $privateKey);
        $this->exchange($client, $server);

        $serverDatagrams = [];
        $clientDatagrams = [];
        $server->onDatagram(static function (string $data) use (&$serverDatagrams): void {
            $serverDatagrams[] = $data;
        });
        $client->onDatagram(static function (string $data) use (&$clientDatagrams): void {
            $clientDatagrams[] = $data;
        });

        $client->sendDatagram('client-datagram');
        $outgoing = $client->flush();
        self::assertCount(1, $outgoing);
        $server->receiveDatagram($outgoing[0]);
        self::assertSame(['client-datagram'], $serverDatagrams);

        $server->sendDatagram('server-datagram');
        $outgoing = $server->flush();
        self::assertCount(1, $outgoing);
        $client->receiveDatagram($outgoing[0]);
        self::assertSame(['server-datagram'], $clientDatagrams);

        $client->close();
    }

    #[Test]
    public function performsRetryAndContinuesHandshakeWithToken(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $client = QuicConnection::client(insecure: true);
        $server = QuicConnection::server($certificatePem, $privateKey, requireRetry: true);
        $initial = $client->start();
        self::assertCount(1, $initial);

        $retryDatagrams = $server->receiveDatagram($initial[0]);
        self::assertCount(1, $retryDatagrams);
        $retryPacket = PacketCodec::decode($retryDatagrams[0]);
        self::assertInstanceOf(RetryPacket::class, $retryPacket);
        self::assertNotSame('', $retryPacket->retryToken);
        $serverConnected = $server->isConnected();
        self::assertFalse($serverConnected);

        $clientRetryOutput = $client->receiveDatagram($retryDatagrams[0]);
        self::assertNotEmpty($clientRetryOutput);

        $toServer = $clientRetryOutput;

        for ($round = 0; $round < 20 && (!$client->isConnected() || !$server->isConnected()); $round++) {
            $toClient = [];

            foreach ($toServer as $datagram) {
                $toClient = [...$toClient, ...$server->receiveDatagram($datagram)];
            }

            $toServer = [];

            foreach ($toClient as $datagram) {
                $toServer = [...$toServer, ...$client->receiveDatagram($datagram)];
            }
        }

        self::assertTrue($client->isConnected());
        self::assertTrue($server->isConnected());
        self::assertTrue($client->isHandshakeConfirmed());
        self::assertTrue($server->isHandshakeConfirmed());
        $clientParams = $client->peerTransportParameters();
        $serverParams = $server->localTransportParameters();
        self::assertNotNull($clientParams);
        self::assertNotNull($serverParams);
        self::assertTrue($retryPacket->sourceConnectionId->equals($clientParams->retrySourceConnectionId ?? new ConnectionId('')));
        self::assertTrue($retryPacket->sourceConnectionId->equals($serverParams->retrySourceConnectionId ?? new ConnectionId('')));
        self::assertNotNull($clientParams->originalDestinationConnectionId);
        self::assertSame(8, $clientParams->originalDestinationConnectionId->length());
    }

    #[Test]
    public function rejectsTamperedRetryPacket(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $client = QuicConnection::client(insecure: true);
        $server = QuicConnection::server($certificatePem, $privateKey, requireRetry: true);
        $initial = $client->start();
        $retryWire = $server->receiveDatagram($initial[0])[0];
        $last = \strlen($retryWire) - 1;
        $retryWire[$last] = \pack('C', \ord($retryWire[$last]) ^ 0x01);

        $this->expectException(QuicException::class);
        $client->receiveDatagram($retryWire);
    }

    #[Test]
    public function sendsVersionNegotiationForUnsupportedVersion(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $server = QuicConnection::server($certificatePem, $privateKey);
        $dcid = ConnectionId::fromHex('0102030405060708');
        $scid = ConnectionId::fromHex('1112131415161718');
        $raw = "\xc0" . \pack('N', 0x0A0A_0A0A)
            . \pack('C', $dcid->length()) . $dcid->bytes
            . \pack('C', $scid->length()) . $scid->bytes
            . \str_repeat("\0", 20);

        $outgoing = $server->receiveDatagram($raw);
        self::assertCount(1, $outgoing);
        $packet = PacketCodec::decode($outgoing[0]);
        self::assertInstanceOf(VersionNegotiationPacket::class, $packet);
        self::assertSame([PacketCodec::VERSION_1], $packet->versions);
        self::assertTrue($packet->destinationConnectionId->equals($scid));
        self::assertTrue($packet->sourceConnectionId->equals($dcid));
    }

    #[Test]
    public function rejectsTamperedInitialDatagram(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $client = QuicConnection::client(insecure: true);
        $server = QuicConnection::server($certificatePem, $privateKey);
        $datagrams = $client->start();
        self::assertCount(1, $datagrams);
        self::assertGreaterThanOrEqual(1200, \strlen($datagrams[0]));

        $tampered = $datagrams[0];
        $last = \strlen($tampered) - 1;
        $tampered[$last] = \pack('C', \ord($tampered[$last]) ^ 0x01);

        $this->expectException(QuicException::class);
        $server->receiveDatagram($tampered);
    }

    #[Test]
    public function receiveDatagramProcessesCoalescedInitialAndHandshakePackets(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $client = QuicConnection::client(insecure: true);
        $server = QuicConnection::server($certificatePem, $privateKey);

        $toServer = $client->start();
        $toClient = [];

        foreach ($toServer as $datagram) {
            $toClient = [...$toClient, ...$server->receiveDatagram($datagram)];
        }

        self::assertGreaterThanOrEqual(2, \count($toClient));

        foreach ($toClient as $datagram) {
            self::assertNotSame(0, \ord($datagram[0]) & 0x80);
        }

        $coalesced = \implode('', $toClient);
        $split = PacketCodec::splitDatagram($coalesced, $client->localConnectionId()->length());
        self::assertCount(\count($toClient), $split);

        $clientOutgoing = $client->receiveDatagram($coalesced);
        self::assertTrue($client->isConnected());

        foreach ($clientOutgoing as $datagram) {
            $server->receiveDatagram($datagram);
        }

        self::assertTrue($server->isConnected());
    }

    private function exchange(QuicConnection $client, QuicConnection $server): void
    {
        $toServer = $client->start();
        $rounds = 0;

        while ($toServer !== [] && $rounds < 20) {
            $toClient = [];

            foreach ($toServer as $datagram) {
                $toClient = [...$toClient, ...$server->receiveDatagram($datagram)];
            }

            $toServer = [];

            foreach ($toClient as $datagram) {
                $toServer = [...$toServer, ...$client->receiveDatagram($datagram)];
            }

            $rounds++;
        }

        self::assertLessThan(20, $rounds, 'Handshake did not converge');
    }

    private function exchangeOutgoing(QuicConnection $from, QuicConnection $to): void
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
