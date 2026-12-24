<?php

declare(strict_types=1);

namespace Renesans\Quic\Tests;

use OpenSSLAsymmetricKey;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Quic\ConnectionId;
use Renesans\Quic\Transport\TransportParameters;
use Renesans\Quic\Crypto\PacketCipher;
use Renesans\Quic\Packet\ShortPacket;
use Renesans\Quic\QuicException;
use Renesans\Quic\Tls\CertificateMessage;
use Renesans\Quic\Tls\CertificateSigner;
use Renesans\Quic\Tls\CertificateVerifier;
use Renesans\Quic\Tls\CertificateVerify;
use Renesans\Quic\Tls\EncryptionLevel;
use Renesans\Quic\Tls\Finished;
use Renesans\Quic\Tls\HandshakeMessage;
use Renesans\Quic\Tls\HandshakeOutput;
use Renesans\Quic\Tls\HandshakeType;
use Renesans\Quic\Tls\Tls13Client;
use Renesans\Quic\Tls\Tls13Server;
use Renesans\Quic\Tls\X509;

final class TlsHandshakeTest extends TestCase
{
    #[Test]
    public function completesOneRttHandshakeAndDerivesMatchingQuicKeys(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate('prime256v1', null, 'sha256');
        $serverParameters = TransportParameters::defaults(new ConnectionId('server'))->encode();
        $clientParameters = TransportParameters::defaults(new ConnectionId('client'))->encode();
        $server = new Tls13Server(
            $privateKey,
            $certificatePem,
            CertificateVerify::ECDSA_SECP256R1_SHA256,
            'h3',
            $serverParameters,
        );
        $client = new Tls13Client('h3', $clientParameters, insecure: true);

        $clientHello = $client->start();
        self::assertSame(EncryptionLevel::INITIAL, $clientHello->level);
        self::assertCount(1, $clientHello->messages);
        self::assertSame(HandshakeType::CLIENT_HELLO, $clientHello->messages[0]->type);

        $serverOutputs = $server->receive($clientHello->encode());
        self::assertCount(2, $serverOutputs);
        self::assertSame(EncryptionLevel::INITIAL, $serverOutputs[0]->level);
        self::assertSame(EncryptionLevel::HANDSHAKE, $serverOutputs[1]->level);
        self::assertSame([HandshakeType::SERVER_HELLO], \array_map(
            static fn (HandshakeMessage $message): HandshakeType => $message->type,
            $serverOutputs[0]->messages,
        ));
        self::assertSame([
            HandshakeType::ENCRYPTED_EXTENSIONS,
            HandshakeType::CERTIFICATE,
            HandshakeType::CERTIFICATE_VERIFY,
            HandshakeType::FINISHED,
        ], \array_map(
            static fn (HandshakeMessage $message): HandshakeType => $message->type,
            $serverOutputs[1]->messages,
        ));
        self::assertFalse($server->isComplete());
        self::assertNotNull($server->handshakeSecrets());
        self::assertNotNull($server->applicationSecrets());
        self::assertNotNull($server->masterSecret());

        self::assertSame([], $client->receive($serverOutputs[0]->encode()));
        self::assertNotNull($client->handshakeSecrets());
        $clientApplicationSecretsBefore = $client->applicationSecrets();
        self::assertNull($clientApplicationSecretsBefore);

        $clientOutputs = $client->receive($serverOutputs[1]->encode());
        self::assertCount(1, $clientOutputs);
        self::assertSame(EncryptionLevel::HANDSHAKE, $clientOutputs[0]->level);
        self::assertCount(1, $clientOutputs[0]->messages);
        self::assertSame(HandshakeType::FINISHED, $clientOutputs[0]->messages[0]->type);
        self::assertTrue($client->isComplete());
        self::assertNotNull($client->serverCertificate());
        self::assertNotNull($client->applicationSecrets());
        self::assertSame($server->masterSecret(), $client->masterSecret());

        self::assertSame([], $server->receive($clientOutputs[0]->encode()));
        self::assertTrue($server->isComplete());
        self::assertSame($client->transcriptHash(), $server->transcriptHash());

        self::assertEquals($server->handshakeSecrets(), $client->handshakeSecrets());
        self::assertEquals($server->applicationSecrets(), $client->applicationSecrets());

        $applicationSecrets = $client->applicationSecrets();
        $serverSecrets = $server->applicationSecrets();

        $dcid = ConnectionId::fromHex('01020304');
        $packet = new ShortPacket($dcid, 42, \str_repeat('x', 32), 4, true, false, 0);
        $protected = PacketCipher::protect($packet, $applicationSecrets->serverKeys);
        $opened = PacketCipher::open($protected, $serverSecrets->serverKeys, 4);
        self::assertEquals($packet, $opened);
    }

    #[Test]
    public function handlesHandshakeMessagesFragmentedAcrossCryptoStreamChunks(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate('prime256v1', null, 'sha256');
        $server = new Tls13Server($privateKey, $certificatePem);
        $client = new Tls13Client(insecure: true);

        $clientHello = $client->start()->encode();
        $serverOutputs = [];

        foreach (\str_split($clientHello, 11) as $index => $chunk) {
            $outputs = $server->receive($chunk);

            if ($index < \strlen($clientHello) / 11 - 1) {
                self::assertSame([], $outputs);
            }

            $serverOutputs = [...$serverOutputs, ...$outputs];
        }

        self::assertCount(2, $serverOutputs);

        foreach ($serverOutputs[0]->encode() === '' ? [] : \str_split($serverOutputs[0]->encode(), 7) as $chunk) {
            self::assertSame([], $client->receive($chunk));
        }

        $clientOutputs = [];

        foreach (\str_split($serverOutputs[1]->encode(), 13) as $chunk) {
            $received = $client->receive($chunk);
            $clientOutputs = [...$clientOutputs, ...$received];
        }

        self::assertCount(1, $clientOutputs);
        self::assertTrue($client->isComplete());

        $clientFinished = $clientOutputs[0]->encode();
        $serverReceived = [];

        foreach (\str_split($clientFinished, 5) as $chunk) {
            $serverReceived = [...$serverReceived, ...$server->receive($chunk)];
        }

        self::assertSame([], $serverReceived);
        self::assertTrue($server->isComplete());
    }

    #[Test]
    public function rejectsTamperedCertificateVerifyFinishedAndClientFinished(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate('prime256v1', null, 'sha256');

        // Tampered CertificateVerify.
        $server = new Tls13Server($privateKey, $certificatePem);
        $client = new Tls13Client(insecure: true);
        $serverOutputs = $server->receive($client->start()->encode());
        $client->receive($serverOutputs[0]->encode());
        $messages = $serverOutputs[1]->messages;
        $certificateVerify = CertificateVerify::fromMessage($messages[2]);
        $signature = $certificateVerify->signature;
        $signature[\strlen($signature) - 1] = \pack('C', \ord($signature[\strlen($signature) - 1]) ^ 0x01);
        $badCertificateVerify = new HandshakeOutput(EncryptionLevel::HANDSHAKE, [
            $messages[0],
            $messages[1],
            new CertificateVerify($certificateVerify->signatureScheme, $signature)->toMessage(),
            $messages[3],
        ]);

        try {
            $client->receive($badCertificateVerify->encode());
            self::fail('Tampered CertificateVerify must fail');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        // Tampered server Finished.
        $server = new Tls13Server($privateKey, $certificatePem);
        $client = new Tls13Client(insecure: true);
        $serverOutputs = $server->receive($client->start()->encode());
        $client->receive($serverOutputs[0]->encode());
        $messages = $serverOutputs[1]->messages;
        $finished = Finished::fromMessage($messages[3]);
        $verifyData = $finished->verifyData;
        $verifyData[0] = \pack('C', \ord($verifyData[0]) ^ 0x01);
        $badFinished = new HandshakeOutput(EncryptionLevel::HANDSHAKE, [
            $messages[0],
            $messages[1],
            $messages[2],
            new Finished($verifyData)->toMessage(),
        ]);

        try {
            $client->receive($badFinished->encode());
            self::fail('Tampered server Finished must fail');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        // Tampered client Finished.
        $server = new Tls13Server($privateKey, $certificatePem);
        $client = new Tls13Client(insecure: true);
        $serverOutputs = $server->receive($client->start()->encode());
        $client->receive($serverOutputs[0]->encode());
        $clientOutputs = $client->receive($serverOutputs[1]->encode());
        $clientFinished = Finished::fromMessage($clientOutputs[0]->messages[0]);
        $verifyData = $clientFinished->verifyData;
        $verifyData[0] = \pack('C', \ord($verifyData[0]) ^ 0x01);
        $badClientFinished = new HandshakeOutput(
            EncryptionLevel::HANDSHAKE,
            [new Finished($verifyData)->toMessage()],
        );

        $this->expectException(QuicException::class);
        $server->receive($badClientFinished->encode());
    }

    #[Test]
    public function verifiesEcdsaP256P384AndEd25519CertificateSignatures(): void
    {
        $cases = [
            [CertificateVerify::ECDSA_SECP256R1_SHA256, 'prime256v1', null, 'sha256'],
            [CertificateVerify::ECDSA_SECP384R1_SHA384, 'secp384r1', null, 'sha384'],
            [CertificateVerify::ED25519, null, OPENSSL_KEYTYPE_ED25519, 'null'],
            [CertificateVerify::RSA_PSS_RSAE_SHA256, null, OPENSSL_KEYTYPE_RSA, 'sha256'],
            [CertificateVerify::RSA_PSS_RSAE_SHA384, null, OPENSSL_KEYTYPE_RSA, 'sha384'],
        ];
        $hash = \str_repeat("\x42", 32);

        foreach ($cases as [$scheme, $curve, $keyType, $certDigest]) {
            [$privateKey, $certificatePem] = self::generateCertificate($curve, $keyType, $certDigest);
            $der = X509::derFromPem($certificatePem);
            $message = new CertificateMessage([new \Renesans\Quic\Tls\CertificateEntry($der)]);
            $verify = CertificateSigner::sign($hash, $privateKey, $scheme, true);

            self::assertTrue(CertificateVerifier::verify($message, $verify, $hash, true), 'scheme ' . $scheme);
            self::assertFalse(CertificateVerifier::verify($message, $verify, \str_repeat("\x24", 32), true));

            $badSignature = $verify->signature;
            $badSignature[0] = \pack('C', \ord($badSignature[0]) ^ 0x01);
            self::assertFalse(
                CertificateVerifier::verify($message, new CertificateVerify($scheme, $badSignature), $hash, true),
            );
        }

        $this->expectException(QuicException::class);
        CertificateSigner::sign($hash, $privateKey, 0x0401, true);
    }

    #[Test]
    public function x509PemAndDerConversionsRoundTrip(): void
    {
        [, $certificatePem] = self::generateCertificate('prime256v1', null, 'sha256');
        $der = X509::derFromPem($certificatePem);
        self::assertSame($der, X509::derFromPem(X509::pemFromDer($der)));
        self::assertNotSame('', $der);
    }

    /**
     * @return array{0: OpenSSLAsymmetricKey, 1: string}
     */
    private static function generateCertificate(?string $curve, ?int $keyType, string $digest): array
    {
        $options = $keyType !== null
            ? ['private_key_type' => $keyType] + ($keyType === OPENSSL_KEYTYPE_RSA ? ['private_key_bits' => 2048] : [])
            : ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => $curve];

        $key = @\openssl_pkey_new($options);
        self::assertInstanceOf(OpenSSLAsymmetricKey::class, $key, 'Failed to generate key');
        $csr = @\openssl_csr_new(['commonName' => 'localhost'], $key, ['digest_alg' => $digest]);
        self::assertInstanceOf(\OpenSSLCertificateSigningRequest::class, $csr, 'Failed to generate CSR');
        $certificate = @\openssl_csr_sign($csr, null, $key, 30, ['digest_alg' => $digest], 12345);
        self::assertNotFalse($certificate, 'Failed to sign certificate');
        $pem = '';
        self::assertTrue(\openssl_x509_export($certificate, $pem));

        return [$key, $pem];
    }
}
