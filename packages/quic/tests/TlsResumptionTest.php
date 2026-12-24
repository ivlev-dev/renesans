<?php

declare(strict_types=1);

namespace Renesans\Quic\Tests;

use OpenSSLAsymmetricKey;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Quic\ConnectionId;
use Renesans\Quic\QuicException;
use Renesans\Quic\Tls\CertificateVerify;
use Renesans\Quic\Tls\ClientResumptionTicket;
use Renesans\Quic\Tls\NewSessionTicket;
use Renesans\Quic\Tls\ServerTicketStore;
use Renesans\Quic\Tls\Tls13Client;
use Renesans\Quic\Tls\Tls13KeySchedule;
use Renesans\Quic\Tls\Tls13Server;
use Renesans\Quic\Transport\TransportParameters;

final class TlsResumptionTest extends TestCase
{
    #[Test]
    public function issuesSessionTicketAndResumesHandshakeWithPsk(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $store = new ServerTicketStore();
        $serverParameters = TransportParameters::defaults(new ConnectionId('server'))->encode();
        $clientParameters = TransportParameters::defaults(new ConnectionId('client'))->encode();

        $server = new Tls13Server($privateKey, $certificatePem, CertificateVerify::ECDSA_SECP256R1_SHA256, 'h3', $serverParameters, null, $store);
        $client = new Tls13Client('h3', $clientParameters, insecure: true);
        $this->handshake($client, $server);
        self::assertTrue($client->isComplete());
        self::assertTrue($server->isComplete());

        $ticketMessage = $server->issueNewSessionTicket(3600, 123, 4096);
        self::assertSame(4096, $ticketMessage->maxEarlyDataSize());

        $decodedTicket = NewSessionTicket::fromMessage(\Renesans\Quic\Tls\HandshakeMessage::decode($ticketMessage->encode()));
        self::assertSame($ticketMessage->ticket, $decodedTicket->ticket);
        self::assertSame($ticketMessage->nonce, $decodedTicket->nonce);

        self::assertSame([], $client->receive($ticketMessage->encode()));
        $resumption = $client->resumptionTicket();
        self::assertNotNull($resumption);
        self::assertSame(4096, $resumption->maxEarlyDataSize);

        $resumedServer = new Tls13Server($privateKey, $certificatePem, CertificateVerify::ECDSA_SECP256R1_SHA256, 'h3', $serverParameters, null, $store);
        $resumedClient = new Tls13Client('h3', $clientParameters, resumptionTicket: $resumption, insecure: true);
        $serverOutputs = $this->exchangeWithServerOutputs($resumedClient, $resumedServer);

        self::assertTrue($resumedClient->isComplete());
        self::assertTrue($resumedServer->isComplete());
        $handshakeMessages = self::resumedMessages($serverOutputs[1]->messages ?? []);
        self::assertNotContains('CERTIFICATE', $handshakeMessages);
        self::assertEquals($resumedClient->applicationSecrets(), $resumedServer->applicationSecrets());
        self::assertEquals($resumedClient->handshakeSecrets(), $resumedServer->handshakeSecrets());
    }

    #[Test]
    public function rejectsInvalidPskBinderAndFallsBackWhenTicketUnknown(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $store = new ServerTicketStore();
        $serverParameters = TransportParameters::defaults(new ConnectionId('server'))->encode();
        $clientParameters = TransportParameters::defaults(new ConnectionId('client'))->encode();

        $server = new Tls13Server($privateKey, $certificatePem, CertificateVerify::ECDSA_SECP256R1_SHA256, 'h3', $serverParameters, null, $store);
        $client = new Tls13Client('h3', $clientParameters, insecure: true);
        $this->handshake($client, $server);
        $issued = $server->issueNewSessionTicket();
        $client->receive($issued->encode());
        $resumption = $client->resumptionTicket();
        self::assertNotNull($resumption);

        $badTicket = new ClientResumptionTicket($issued->ticket, \str_repeat("\xAA", 32));
        $badServer = new Tls13Server($privateKey, $certificatePem, CertificateVerify::ECDSA_SECP256R1_SHA256, 'h3', $serverParameters, null, $store);
        $badClient = new Tls13Client('h3', $clientParameters, resumptionTicket: $badTicket, insecure: true);

        try {
            $this->handshake($badClient, $badServer);
            self::fail('Invalid PSK binder must be rejected');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        $unknownTicket = new ClientResumptionTicket('unknown-ticket', \str_repeat("\xBB", 32));
        $fallbackServer = new Tls13Server($privateKey, $certificatePem, CertificateVerify::ECDSA_SECP256R1_SHA256, 'h3', $serverParameters, null, $store);
        $fallbackClient = new Tls13Client('h3', $clientParameters, resumptionTicket: $unknownTicket, insecure: true);
        $outputs = $this->exchangeWithServerOutputs($fallbackClient, $fallbackServer);
        self::assertTrue($fallbackClient->isComplete());
        self::assertTrue($fallbackServer->isComplete());
        self::assertContains('CERTIFICATE', self::resumedMessages($outputs[1]->messages ?? []));
    }

    #[Test]
    public function derivesResumptionMasterSecretAndEarlyTrafficSecretDeterministically(): void
    {
        $master = \str_repeat("\x11", 32);
        $hash = \str_repeat("\x22", 32);
        $rms = Tls13KeySchedule::resumptionMasterSecret($master, $hash);
        $psk = Tls13KeySchedule::resumptionPsk($rms, "\x00\x00\x00\x01");
        $early = Tls13KeySchedule::earlyTrafficSecret($psk, $hash);

        self::assertSame(32, \strlen($rms));
        self::assertSame(32, \strlen($psk));
        self::assertSame(32, \strlen($early));
        self::assertSame($psk, Tls13KeySchedule::resumptionPsk($rms, "\x00\x00\x00\x01"));
        self::assertNotSame($psk, Tls13KeySchedule::resumptionPsk($rms, "\x00\x00\x00\x02"));
    }

    /**
     * @return list<\Renesans\Quic\Tls\HandshakeOutput>
     */
    private function exchangeWithServerOutputs(Tls13Client $client, Tls13Server $server): array
    {
        $initial = $client->start();
        $outputs = $server->receive($initial->encode());

        if ($outputs === []) {
            throw new \RuntimeException('Server produced no handshake output');
        }

        $clientOutputs = [];

        foreach ($outputs as $output) {
            $clientOutputs = [...$clientOutputs, ...$client->receive($output->encode())];
        }

        foreach ($clientOutputs as $output) {
            $server->receive($output->encode());
        }

        return $outputs;
    }

    private function handshake(Tls13Client $client, Tls13Server $server): void
    {
        $this->exchangeWithServerOutputs($client, $server);
    }

    /**
     * @param list<\Renesans\Quic\Tls\HandshakeMessage> $messages
     * @return list<string>
     */
    private static function resumedMessages(array $messages): array
    {
        return \array_map(static fn (\Renesans\Quic\Tls\HandshakeMessage $message): string => $message->type->name, $messages);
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
