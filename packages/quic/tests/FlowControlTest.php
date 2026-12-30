<?php

declare(strict_types=1);

namespace Renesans\Quic\Tests;

use OpenSSLAsymmetricKey;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Quic\ConnectionId;
use Renesans\Quic\QuicConnection;
use Renesans\Quic\QuicException;
use Renesans\Quic\Transport\TransportParameters;

final class FlowControlTest extends TestCase
{
    #[Test]
    public function enforcesConnectionAndStreamLimitsAndAppliesMaxDataUpdates(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $serverParameters = new TransportParameters(
            initialMaxData: 4,
            initialMaxStreamDataBidiLocal: 100,
            initialMaxStreamDataBidiRemote: 100,
            initialMaxStreamDataUni: 100,
            initialMaxStreamsBidi: 1,
            initialMaxStreamsUni: 1,
            initialSourceConnectionId: new ConnectionId('server-init'),
        );
        $client = QuicConnection::client(insecure: true);
        $server = QuicConnection::server($certificatePem, $privateKey, $serverParameters);
        $this->exchange($client, $server, $client->start());

        $streamId = $client->openBidirectionalStream();
        self::assertSame(0, $streamId);

        try {
            $client->openBidirectionalStream();
            self::fail('Second bidirectional stream must exceed peer stream limit');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        $uni = $client->openUnidirectionalStream();
        self::assertSame(2, $uni);

        try {
            $client->openUnidirectionalStream();
            self::fail('Second unidirectional stream must exceed peer stream limit');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        $client->writeStream($streamId, '1234');
        $this->deliver($client, $server);
        self::assertSame('1234', $server->receivedStreamData($streamId));
        self::assertSame(4, $server->bufferedStreamBytes());

        try {
            $client->writeStream($streamId, '5');
            self::fail('Connection send limit must be enforced before MAX_DATA update');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        self::assertSame('1234', $server->consumeStreamData($streamId));
        self::assertSame('', $server->receivedStreamData($streamId));
        self::assertSame(0, $server->bufferedStreamBytes());
        $server->writeStream($streamId, 'ok');
        $this->deliver($server, $client);

        $client->writeStream($streamId, '5678');
        $this->deliver($client, $server);
        self::assertSame('5678', $server->receivedStreamData($streamId));
        self::assertSame('5678', $server->consumeStreamData($streamId));
        self::assertSame(0, $server->bufferedStreamBytes());
    }

    #[Test]
    public function resetsAndStopSendingFramesAreApplied(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $client = QuicConnection::client(insecure: true);
        $server = QuicConnection::server($certificatePem, $privateKey);
        $this->exchange($client, $server, $client->start());

        $streamId = $client->openBidirectionalStream();
        $client->writeStream($streamId, 'partial');
        $this->deliver($client, $server);

        $client->resetStream($streamId, 7);
        $this->deliver($client, $server);
        self::assertTrue($server->isStreamReset($streamId));

        try {
            $client->writeStream($streamId, 'after-reset');
            self::fail('Writing to reset stream must fail');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        $otherStream = $server->openBidirectionalStream();
        self::assertSame(1, $otherStream);
        $client->writeStream($otherStream, 'before-stop');
        $server->stopSending($otherStream, 9);
        $this->deliver($server, $client);

        try {
            $client->writeStream($otherStream, 'after-stop');
            self::fail('Writing to stopped stream must fail');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }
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
