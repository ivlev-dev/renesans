<?php

declare(strict_types=1);

namespace Renesans\Quic\Tests;

use OpenSSLAsymmetricKey;
use OpenSSLCertificate;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Quic\QuicConnection;
use Renesans\Quic\QuicException;
use Renesans\Quic\Tls\CertificateEntry;
use Renesans\Quic\Tls\CertificateRequest;
use Renesans\Quic\Tls\CertificateVerify;
use Renesans\Quic\Tls\HandshakeMessage;
use Renesans\Quic\Tls\CertificateMessage;
use Renesans\Quic\Tls\CertificateValidator;
use Renesans\Quic\Tls\ExtensionType;
use Renesans\Quic\Tls\Tls13Extensions;
use Renesans\Quic\Tls\X509;

final class CertificateValidationTest extends TestCase
{
    #[Test]
    public function validatesTrustedChainSanWildcardAndValidityWindow(): void
    {
        [$caKey, $caPem] = self::generateSelfSignedCa();
        [$leafKey, $leafPem] = self::generateLeaf(
            $caPem,
            $caKey,
            ['DNS:api.example.test', 'DNS:*.wild.example.test', 'IP:127.0.0.1'],
        );
        $message = new CertificateMessage([new CertificateEntry(X509::derFromPem($leafPem))]);
        $validator = CertificateValidator::fromPem($caPem);

        $validator->validate($message, 'api.example.test');
        $validator->validate($message, 'API.EXAMPLE.TEST');
        $validator->validate($message, 'foo.wild.example.test');
        $validator->validate($message, '127.0.0.1');

        foreach (['wrong.example.test', 'a.b.wild.example.test', '127.0.0.2'] as $wrongHost) {
            try {
                $validator->validate($message, $wrongHost);
                self::fail('Wrong hostname must be rejected: ' . $wrongHost);
            } catch (QuicException) {
                $this->addToAssertionCount(1);
            }
        }

        try {
            $validator->validate($message, 'api.example.test', \time() + 100_000_000);
            self::fail('Expired validation time must be rejected');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        [$otherCaKey, $otherCaPem] = self::generateSelfSignedCa();
        try {
            CertificateValidator::fromPem($otherCaPem)->validate($message, 'api.example.test');
            self::fail('Untrusted CA must be rejected');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        // Trust anchor itself as a leaf certificate is accepted for its hostname.
        $anchorPem = self::generateSanSelfSigned('self.example.test');
        $anchorMessage = new CertificateMessage([new CertificateEntry(X509::derFromPem($anchorPem['pem']))]);
        CertificateValidator::fromPem($anchorPem['pem'])->validate($anchorMessage, 'self.example.test');
    }

    #[Test]
    public function validatesIntermediateChainAndTrustStoreFile(): void
    {
        [$rootKey, $rootPem] = self::generateSelfSignedCa();
        [$intermediateKey, $intermediatePem] = self::generateIntermediate($rootPem, $rootKey, 'Intermediate CA');
        [, $leafPem] = self::generateLeaf($intermediatePem, $intermediateKey, ['DNS:leaf.example.test']);

        $leafMessage = new CertificateMessage([
            new CertificateEntry(X509::derFromPem($leafPem)),
            new CertificateEntry(X509::derFromPem($intermediatePem)),
        ]);
        $trustFile = \tempnam(\sys_get_temp_dir(), 'quic-ca-');
        self::assertIsString($trustFile);
        self::assertNotFalse(\file_put_contents($trustFile, $rootPem));

        try {
            CertificateValidator::fromFile($trustFile)->validate($leafMessage, 'leaf.example.test');
        } finally {
            @\unlink($trustFile);
        }

        $leafOnly = new CertificateMessage([new CertificateEntry(X509::derFromPem($leafPem))]);

        try {
            CertificateValidator::fromPem($rootPem)->validate($leafOnly, 'leaf.example.test');
            self::fail('Missing intermediate certificate must be rejected');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function performsMutualTlsHandshakeAndRejectsUntrustedClientCertificate(): void
    {
        [$caKey, $caPem] = self::generateSelfSignedCa();
        [$serverKey, $serverPem] = self::generateLeaf($caPem, $caKey, ['DNS:localhost']);
        [$clientKey, $clientPem] = self::generateLeaf($caPem, $caKey, ['DNS:client.example.test']);
        $validator = CertificateValidator::fromPem($caPem);

        $client = QuicConnection::client(
            null,
            'h3',
            $validator,
            'localhost',
            $clientKey,
            $clientPem,
            CertificateVerify::ECDSA_SECP256R1_SHA256,
        );
        $server = QuicConnection::server(
            $serverPem,
            $serverKey,
            null,
            CertificateVerify::ECDSA_SECP256R1_SHA256,
            'h3',
            false,
            null,
            $validator,
        );
        $this->pump($client, $server, $client->start());

        self::assertTrue($client->isConnected());
        self::assertTrue($server->isConnected());
        $clientCertificate = $server->clientCertificate();
        self::assertNotNull($clientCertificate);
        self::assertCount(1, $clientCertificate->entries);

        [$otherCaKey, $otherCaPem] = self::generateSelfSignedCa();
        [$untrustedKey, $untrustedPem] = self::generateLeaf($otherCaPem, $otherCaKey, ['DNS:evil.example.test']);
        $badClient = QuicConnection::client(
            null,
            'h3',
            $validator,
            'localhost',
            $untrustedKey,
            $untrustedPem,
            CertificateVerify::ECDSA_SECP256R1_SHA256,
        );
        $freshServer = QuicConnection::server(
            $serverPem,
            $serverKey,
            null,
            CertificateVerify::ECDSA_SECP256R1_SHA256,
            'h3',
            false,
            null,
            $validator,
        );

        try {
            $this->pump($badClient, $freshServer, $badClient->start());
            self::fail('Untrusted client certificate must be rejected');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function certificateRequestEncodesSupportedSignatureSchemes(): void
    {
        $request = CertificateRequest::default();
        $decoded = CertificateRequest::fromMessage(HandshakeMessage::decode($request->encode()));

        self::assertSame('', $decoded->context);
        self::assertContains(CertificateVerify::ECDSA_SECP256R1_SHA256, $decoded->signatureAlgorithms());
        self::assertContains(CertificateVerify::RSA_PSS_RSAE_SHA256, $decoded->signatureAlgorithms());
    }

    #[Test]
    public function performsQuicHandshakeWithCertificateValidation(): void
    {
        [$caKey, $caPem] = self::generateSelfSignedCa();
        [$leafKey, $leafPem] = self::generateLeaf($caPem, $caKey, ['DNS:localhost']);
        $validator = CertificateValidator::fromPem($caPem);

        $client = QuicConnection::client(null, 'h3', $validator, 'localhost');
        $server = QuicConnection::server($leafPem, $leafKey);
        $this->pump($client, $server, $client->start());
        self::assertTrue($client->isConnected());
        self::assertTrue($server->isConnected());

        $wrongClient = QuicConnection::client(null, 'h3', $validator, 'wrong.example.test');
        $wrongServer = QuicConnection::server($leafPem, $leafKey);
        $this->expectException(QuicException::class);
        $this->pump($wrongClient, $wrongServer, $wrongClient->start());
    }

    #[Test]
    public function encodesParsesSniAndValidatesHostnameInput(): void
    {
        $extension = Tls13Extensions::serverName('example.test');
        self::assertSame(ExtensionType::SERVER_NAME, $extension->type);
        self::assertSame('example.test', Tls13Extensions::parseServerName($extension->data));

        foreach (['', 'bad host', "bad\nhost"] as $invalid) {
            try {
                Tls13Extensions::serverName($invalid);
                self::fail('Invalid SNI hostname must fail');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    private function pump(QuicConnection $client, QuicConnection $server, array $initial): void
    {
        $toServer = [...$initial, ...$client->flush()];
        $toClient = $server->flush();

        for ($round = 0; $round < 100; $round++) {
            $nextToServer = [];
            $nextToClient = [];

            foreach ($toServer as $datagram) {
                $nextToClient = [...$nextToClient, ...$server->receiveDatagram($datagram)];
            }

            foreach ($toClient as $datagram) {
                $nextToServer = [...$nextToServer, ...$client->receiveDatagram($datagram)];
            }

            $nextToServer = [...$nextToServer, ...$client->flush()];
            $nextToClient = [...$nextToClient, ...$server->flush()];

            if ($nextToServer === [] && $nextToClient === []) {
                return;
            }

            $toServer = $nextToServer;
            $toClient = $nextToClient;
        }

        self::fail('QUIC validation handshake did not converge');
    }

    /**
     * @return array{0: OpenSSLAsymmetricKey, 1: string}
     */
    private static function generateSelfSignedCa(): array
    {
        $key = self::newEcKey();
        $csr = @\openssl_csr_new(['commonName' => 'Test CA'], $key, ['digest_alg' => 'sha256']);
        self::assertNotFalse($csr);
        $certificate = @\openssl_csr_sign($csr, null, $key, 365, ['digest_alg' => 'sha256'], 1);
        self::assertNotFalse($certificate);
        $pem = '';
        self::assertTrue(\openssl_x509_export($certificate, $pem));

        return [$key, $pem];
    }

    /**
     * @return array{0: OpenSSLAsymmetricKey, 1: string}
     */
    private static function generateIntermediate(string $rootPem, OpenSSLAsymmetricKey $rootKey, string $commonName): array
    {
        $rootCertificate = \openssl_x509_read($rootPem);
        self::assertInstanceOf(OpenSSLCertificate::class, $rootCertificate);
        $config = self::writeOpenSslConfig("basicConstraints=CA:TRUE\nkeyUsage=keyCertSign,cRLSign");
        $key = self::newEcKey();

        try {
            $csr = @\openssl_csr_new(
                ['commonName' => $commonName],
                $key,
                ['digest_alg' => 'sha256', 'config' => $config, 'req_extensions' => 'ext'],
            );
            self::assertNotFalse($csr);
            $certificate = @\openssl_csr_sign(
                $csr,
                $rootCertificate,
                $rootKey,
                365,
                ['digest_alg' => 'sha256', 'config' => $config, 'x509_extensions' => 'ext'],
                10,
            );
            self::assertNotFalse($certificate);
            $pem = '';
            self::assertTrue(\openssl_x509_export($certificate, $pem));

            return [$key, $pem];
        } finally {
            @\unlink($config);
        }
    }

    /**
     * @param list<string> $sanEntries
     * @return array{0: OpenSSLAsymmetricKey, 1: string}
     */
    private static function generateLeaf(string $caPem, OpenSSLAsymmetricKey $caKey, array $sanEntries): array
    {
        $caCertificate = \openssl_x509_read($caPem);
        self::assertInstanceOf(OpenSSLCertificate::class, $caCertificate);
        $config = self::writeOpenSslConfig('subjectAltName=' . \implode(',', $sanEntries) . "\nbasicConstraints=CA:FALSE\nkeyUsage=digitalSignature");
        $key = self::newEcKey();

        try {
            $csr = @\openssl_csr_new(
                ['commonName' => 'ignored'],
                $key,
                ['digest_alg' => 'sha256', 'config' => $config, 'req_extensions' => 'ext'],
            );
            self::assertNotFalse($csr);
            $certificate = @\openssl_csr_sign(
                $csr,
                $caCertificate,
                $caKey,
                30,
                ['digest_alg' => 'sha256', 'config' => $config, 'x509_extensions' => 'ext'],
                2,
            );
            self::assertNotFalse($certificate);
            $pem = '';
            self::assertTrue(\openssl_x509_export($certificate, $pem));

            return [$key, $pem];
        } finally {
            @\unlink($config);
        }
    }

    /**
     * @return array{key: OpenSSLAsymmetricKey, pem: string}
     */
    private static function generateSanSelfSigned(string $hostname): array
    {
        $config = self::writeOpenSslConfig('subjectAltName=DNS:' . $hostname . "\nbasicConstraints=CA:TRUE");
        $key = self::newEcKey();

        try {
            $csr = @\openssl_csr_new(
                ['commonName' => $hostname],
                $key,
                ['digest_alg' => 'sha256', 'config' => $config, 'req_extensions' => 'ext'],
            );
            self::assertNotFalse($csr);
            $certificate = @\openssl_csr_sign(
                $csr,
                null,
                $key,
                30,
                ['digest_alg' => 'sha256', 'config' => $config, 'x509_extensions' => 'ext'],
                3,
            );
            self::assertNotFalse($certificate);
            $pem = '';
            self::assertTrue(\openssl_x509_export($certificate, $pem));

            return ['key' => $key, 'pem' => $pem];
        } finally {
            @\unlink($config);
        }
    }

    private static function newEcKey(): OpenSSLAsymmetricKey
    {
        $key = @\openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        self::assertInstanceOf(OpenSSLAsymmetricKey::class, $key);

        return $key;
    }

    private static function writeOpenSslConfig(string $extensions): string
    {
        $path = \tempnam(\sys_get_temp_dir(), 'quic-openssl-');
        self::assertIsString($path);
        $content = "[req]\ndistinguished_name=dn\n[dn]\n[ext]\n" . $extensions . "\n";
        self::assertNotFalse(\file_put_contents($path, $content));

        return $path;
    }
}
