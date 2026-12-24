<?php

declare(strict_types=1);

namespace Renesans\Quic\Tests;

use OpenSSLAsymmetricKey;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Quic\ConnectionId;
use Renesans\Quic\Packet\InitialPacket;
use Renesans\Quic\Packet\ZeroRttPacket;
use Renesans\Quic\PacketCodec;
use Renesans\Quic\QuicConnection;
use Renesans\Quic\QuicException;
use Renesans\Quic\Tls\CertificateVerify;
use Renesans\Quic\Tls\ClientResumptionTicket;
use Renesans\Quic\Tls\EncryptedExtensions;
use Renesans\Quic\Tls\ExtensionType;
use Renesans\Quic\Tls\HandshakeOutput;
use Renesans\Quic\Tls\HandshakeType;
use Renesans\Quic\Tls\ServerTicketStore;
use Renesans\Quic\Tls\Tls13Client;
use Renesans\Quic\Tls\Tls13Server;
use Renesans\Quic\Transport\TransportParameters;

final class ZeroRttTest extends TestCase
{
    #[Test]
    public function resumedConnectionDeliversZeroRttStreamAndDatagram(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $store = new ServerTicketStore();
        $ticket = $this->establishResumptionTicket($store, $privateKey, $certificatePem, 4096);

        $client = QuicConnection::client(resumptionTicket: $ticket, insecure: true);
        $server = QuicConnection::server($certificatePem, $privateKey, ticketStore: $store);

        $streams = [];
        $datagrams = [];
        $server->onStreamData(static function (int $streamId, string $data, bool $fin) use (&$streams): void {
            $streams[] = [$streamId, $data, $fin];
        });
        $server->onDatagram(static function (string $data) use (&$datagrams): void {
            $datagrams[] = $data;
        });

        // Early application data must not be accepted before start()/ClientHello.
        try {
            $client->writeStream(0, 'too-early');
            self::fail('Early write before start() must fail');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        try {
            $client->openBidirectionalStream();
            self::fail('Opening a stream before start() must fail');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        $initial = $client->start();
        self::assertCount(1, $initial);
        self::assertInstanceOf(InitialPacket::class, PacketCodec::decode($initial[0]));

        $streamId = $client->openBidirectionalStream();
        self::assertSame(0, $streamId);
        $client->writeStream($streamId, 'early-stream', true);
        $client->sendDatagram('early-datagram');
        $earlyDatagrams = $client->flush();
        self::assertNotEmpty($earlyDatagrams);

        foreach ($earlyDatagrams as $datagram) {
            self::assertInstanceOf(ZeroRttPacket::class, PacketCodec::decode($datagram));
        }

        $serverOutputs = [];

        foreach ($initial as $datagram) {
            $serverOutputs = [...$serverOutputs, ...$server->receiveDatagram($datagram)];
        }

        self::assertTrue($server->isEarlyDataAccepted());

        foreach ($earlyDatagrams as $datagram) {
            $server->receiveDatagram($datagram);
        }

        self::assertSame([[0, 'early-stream', true]], $streams);
        self::assertSame(['early-datagram'], $datagrams);
        self::assertSame('early-stream', $server->receivedStreamData($streamId));
        self::assertTrue($server->isStreamFinished($streamId));

        $this->pumpServerOutputs($client, $server, $serverOutputs);

        self::assertTrue($client->isConnected());
        self::assertTrue($server->isConnected());
        self::assertTrue($client->isHandshakeConfirmed());
        self::assertTrue($server->isHandshakeConfirmed());
        self::assertTrue($client->isEarlyDataAccepted());
        self::assertTrue($server->isEarlyDataAccepted());
        self::assertSame([[0, 'early-stream', true]], $streams);
        self::assertSame(['early-datagram'], $datagrams);

        $nextStream = $client->openBidirectionalStream();
        self::assertSame(4, $nextStream);
        $client->writeStream($nextStream, 'after-handshake', true);
        $this->deliver($client, $server);
        self::assertSame('after-handshake', $server->receivedStreamData($nextStream));
    }

    #[Test]
    public function replayedZeroRttIsRejectedAndRetransmittedInOneRtt(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $store = new ServerTicketStore();
        $ticket = $this->establishResumptionTicket($store, $privateKey, $certificatePem, 4096);

        // First 0-RTT resumption consumes the ticket's early-data allowance.
        $firstClient = QuicConnection::client(resumptionTicket: $ticket, insecure: true);
        $firstServer = QuicConnection::server($certificatePem, $privateKey, ticketStore: $store);
        $this->exchange($firstClient, $firstServer, $firstClient->start());
        self::assertTrue($firstClient->isConnected());
        self::assertTrue($firstServer->isConnected());
        self::assertTrue($firstClient->isEarlyDataAccepted());

        $client = QuicConnection::client(resumptionTicket: $ticket, insecure: true);
        $server = QuicConnection::server($certificatePem, $privateKey, ticketStore: $store);
        $streams = [];
        $datagrams = [];
        $server->onStreamData(static function (int $streamId, string $data, bool $fin) use (&$streams): void {
            $streams[] = [$streamId, $data, $fin];
        });
        $server->onDatagram(static function (string $data) use (&$datagrams): void {
            $datagrams[] = $data;
        });

        $initial = $client->start();
        $streamId = $client->openBidirectionalStream();
        $client->writeStream($streamId, 'replayed-early', true);
        $client->sendDatagram('replayed-datagram');
        $earlyDatagrams = $client->flush();
        self::assertNotEmpty($earlyDatagrams);

        $serverOutputs = [];

        foreach ($initial as $datagram) {
            $serverOutputs = [...$serverOutputs, ...$server->receiveDatagram($datagram)];
        }

        self::assertFalse($server->isEarlyDataAccepted());

        // Replayed 0-RTT packets must not be delivered to the application.
        foreach ($earlyDatagrams as $datagram) {
            $server->receiveDatagram($datagram);
        }

        self::assertSame([], $streams);
        self::assertSame([], $datagrams);
        self::assertSame('', $server->receivedStreamData($streamId));
        self::assertFalse($server->isStreamFinished($streamId));

        $this->pumpServerOutputs($client, $server, $serverOutputs);

        self::assertTrue($client->isConnected());
        self::assertTrue($server->isConnected());
        self::assertFalse($client->isEarlyDataAccepted());
        self::assertFalse($server->isEarlyDataAccepted());
        self::assertSame([[0, 'replayed-early', true]], $streams);
        self::assertSame(['replayed-datagram'], $datagrams);
        self::assertSame('replayed-early', $server->receivedStreamData($streamId));
        self::assertTrue($server->isStreamFinished($streamId));
    }

    #[Test]
    public function tlsServerAcceptsEarlyDataOnceThenRejectsReplayWhileResumingPsk(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $store = new ServerTicketStore();
        $serverParameters = TransportParameters::defaults(new ConnectionId('server'))->encode();
        $clientParameters = TransportParameters::defaults(new ConnectionId('client'))->encode();

        $server = new Tls13Server(
            $privateKey,
            $certificatePem,
            CertificateVerify::ECDSA_SECP256R1_SHA256,
            'h3',
            $serverParameters,
            null,
            $store,
        );
        $client = new Tls13Client('h3', $clientParameters, insecure: true);
        $this->tlsHandshake($client, $server);
        self::assertTrue($client->isComplete());
        self::assertTrue($server->isComplete());

        $ticketMessage = $server->issueNewSessionTicket(3600, 0, 4096);
        $client->receive($ticketMessage->encode());
        $ticket = $client->resumptionTicket();
        self::assertNotNull($ticket);
        self::assertSame(4096, $ticket->maxEarlyDataSize);

        $resumedServer = new Tls13Server(
            $privateKey,
            $certificatePem,
            CertificateVerify::ECDSA_SECP256R1_SHA256,
            'h3',
            $serverParameters,
            null,
            $store,
        );
        $resumedClient = new Tls13Client('h3', $clientParameters, resumptionTicket: $ticket, insecure: true);
        $clientOutput = $resumedClient->start();
        self::assertNotNull($resumedClient->earlyKeys());

        $serverOutputs = $resumedServer->receive($clientOutput->encode());
        self::assertTrue($resumedServer->isEarlyDataAccepted());
        self::assertNotNull($resumedServer->earlyKeys());
        self::assertEquals($resumedClient->earlyKeys(), $resumedServer->earlyKeys());

        $extensions = self::encryptedExtensions($serverOutputs);
        self::assertCount(1, $extensions);
        self::assertNotNull($extensions[0]->extension(ExtensionType::EARLY_DATA));
        self::assertSame('', $extensions[0]->extension(ExtensionType::EARLY_DATA));

        $resumedClientOutputs = [];

        foreach ($serverOutputs as $output) {
            $resumedClientOutputs = [...$resumedClientOutputs, ...$resumedClient->receive($output->encode())];
        }

        self::assertTrue($resumedClient->earlyDataAccepted());

        foreach ($resumedClientOutputs as $output) {
            $resumedServer->receive($output->encode());
        }

        self::assertTrue($resumedClient->isComplete());
        self::assertTrue($resumedServer->isComplete());
        self::assertNotContains('CERTIFICATE', self::messageTypes($serverOutputs));

        // Replay of the same ticket: PSK resumption continues, but early_data is rejected.
        $replayServer = new Tls13Server(
            $privateKey,
            $certificatePem,
            CertificateVerify::ECDSA_SECP256R1_SHA256,
            'h3',
            $serverParameters,
            null,
            $store,
        );
        $replayClient = new Tls13Client('h3', $clientParameters, resumptionTicket: $ticket, insecure: true);
        $replayStart = $replayClient->start();

        $replayOutputs = $replayServer->receive($replayStart->encode());
        self::assertFalse($replayServer->isEarlyDataAccepted());
        self::assertNull($replayServer->earlyKeys());

        $replayExtensions = self::encryptedExtensions($replayOutputs);
        self::assertCount(1, $replayExtensions);
        self::assertNull($replayExtensions[0]->extension(ExtensionType::EARLY_DATA));

        $replayClientOutputs = [];

        foreach ($replayOutputs as $output) {
            $replayClientOutputs = [...$replayClientOutputs, ...$replayClient->receive($output->encode())];
        }

        self::assertFalse($replayClient->earlyDataAccepted());

        foreach ($replayClientOutputs as $output) {
            $replayServer->receive($output->encode());
        }

        self::assertTrue($replayClient->isComplete());
        self::assertTrue($replayServer->isComplete());
        self::assertNotContains('CERTIFICATE', self::messageTypes($replayOutputs));
    }

    #[Test]
    public function rejectsInvalidPskBinderWhenEarlyDataIsOffered(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $store = new ServerTicketStore();
        $serverParameters = TransportParameters::defaults(new ConnectionId('server'))->encode();
        $clientParameters = TransportParameters::defaults(new ConnectionId('client'))->encode();

        $server = new Tls13Server(
            $privateKey,
            $certificatePem,
            CertificateVerify::ECDSA_SECP256R1_SHA256,
            'h3',
            $serverParameters,
            null,
            $store,
        );
        $client = new Tls13Client('h3', $clientParameters, insecure: true);
        $this->tlsHandshake($client, $server);
        $client->receive($server->issueNewSessionTicket(3600, 0, 4096)->encode());
        $ticket = $client->resumptionTicket();
        self::assertNotNull($ticket);

        $badTicket = new ClientResumptionTicket($ticket->ticket, \str_repeat("\xAA", 32), 4096);
        $badServer = new Tls13Server(
            $privateKey,
            $certificatePem,
            CertificateVerify::ECDSA_SECP256R1_SHA256,
            'h3',
            $serverParameters,
            null,
            $store,
        );
        $badClient = new Tls13Client('h3', $clientParameters, resumptionTicket: $badTicket, insecure: true);
        $start = $badClient->start();

        $this->expectException(QuicException::class);
        $badServer->receive($start->encode());
    }

    #[Test]
    public function enforcesMaxEarlyDataSizeAndDisablesEarlyWritesWithoutTicketAllowance(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $store = new ServerTicketStore();
        $ticket = $this->establishResumptionTicket($store, $privateKey, $certificatePem, 4);

        $client = QuicConnection::client(resumptionTicket: $ticket, insecure: true);
        $server = QuicConnection::server($certificatePem, $privateKey, ticketStore: $store);
        $initial = $client->start();
        $streamId = $client->openBidirectionalStream();

        try {
            $client->writeStream($streamId, '12345', true);
            self::fail('Early data exceeding max_early_data_size must fail');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        $client->writeStream($streamId, '1234', true);
        $earlyDatagrams = $client->flush();
        self::assertNotEmpty($earlyDatagrams);

        $serverOutputs = [];

        foreach ($initial as $datagram) {
            $serverOutputs = [...$serverOutputs, ...$server->receiveDatagram($datagram)];
        }

        foreach ($earlyDatagrams as $datagram) {
            $server->receiveDatagram($datagram);
        }

        $this->pumpServerOutputs($client, $server, $serverOutputs);
        self::assertTrue($client->isConnected());
        self::assertTrue($server->isConnected());
        self::assertTrue($client->isEarlyDataAccepted());
        self::assertSame('1234', $server->receivedStreamData($streamId));

        $noEarlyStore = new ServerTicketStore();
        $noEarlyTicket = $this->establishResumptionTicket($noEarlyStore, $privateKey, $certificatePem, 0);
        $noEarlyClient = QuicConnection::client(resumptionTicket: $noEarlyTicket, insecure: true);
        $noEarlyServer = QuicConnection::server($certificatePem, $privateKey, ticketStore: $noEarlyStore);
        $initial = $noEarlyClient->start();

        try {
            $noEarlyClient->openBidirectionalStream();
            self::fail('Early writes must be disabled when ticket maxEarlyDataSize is zero');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        $this->exchange($noEarlyClient, $noEarlyServer, $initial);
        self::assertTrue($noEarlyClient->isConnected());
        self::assertTrue($noEarlyServer->isConnected());
        self::assertFalse($noEarlyClient->isEarlyDataAccepted());
        self::assertFalse($noEarlyServer->isEarlyDataAccepted());

        $stream = $noEarlyClient->openBidirectionalStream();
        $noEarlyClient->writeStream($stream, 'after-handshake', true);
        $this->deliver($noEarlyClient, $noEarlyServer);
        self::assertSame('after-handshake', $noEarlyServer->receivedStreamData($stream));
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
        self::assertSame($maxEarlyData, $ticket->maxEarlyDataSize);
        self::assertNotNull($ticket->serverTransportParameters);

        return $ticket;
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
     * @param list<string> $toClient
     */
    private function pumpServerOutputs(QuicConnection $client, QuicConnection $server, array $toClient): void
    {
        for ($round = 0; $round < 50; $round++) {
            $toServer = [];

            foreach ($toClient as $datagram) {
                $toServer = [...$toServer, ...$client->receiveDatagram($datagram)];
            }

            $toServer = [...$toServer, ...$client->flush()];

            if ($toServer === []) {
                return;
            }

            $toClient = [];

            foreach ($toServer as $datagram) {
                $toClient = [...$toClient, ...$server->receiveDatagram($datagram)];
            }

            if ($toClient === []) {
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

    private function tlsHandshake(Tls13Client $client, Tls13Server $server): void
    {
        $initial = $client->start();
        $serverOutputs = $server->receive($initial->encode());
        $clientOutputs = [];

        foreach ($serverOutputs as $output) {
            $clientOutputs = [...$clientOutputs, ...$client->receive($output->encode())];
        }

        foreach ($clientOutputs as $output) {
            $server->receive($output->encode());
        }
    }

    /**
     * @param list<HandshakeOutput> $outputs
     * @return list<EncryptedExtensions>
     */
    private static function encryptedExtensions(array $outputs): array
    {
        $extensions = [];

        foreach ($outputs as $output) {
            foreach ($output->messages as $message) {
                if ($message->type === HandshakeType::ENCRYPTED_EXTENSIONS) {
                    $extensions[] = EncryptedExtensions::fromMessage($message);
                }
            }
        }

        return $extensions;
    }

    /**
     * @param list<HandshakeOutput> $outputs
     * @return list<string>
     */
    private static function messageTypes(array $outputs): array
    {
        $types = [];

        foreach ($outputs as $output) {
            foreach ($output->messages as $message) {
                $types[] = $message->type->name;
            }
        }

        return $types;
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
