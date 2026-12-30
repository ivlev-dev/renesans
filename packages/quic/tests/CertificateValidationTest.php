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
use Renesans\Quic\Tls\Internal\CertificateData;
use Renesans\Quic\Tls\Internal\OcspResponse;
use Renesans\Quic\Tls\Internal\CertificateRevocationList;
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
    public function enforcesKeyUsageEkuPoliciesPathLenAndNameConstraints(): void
    {
        [$rootKey, $rootPem] = self::generateSelfSignedCa();
        [$serverKey, $serverPem] = self::generateLeafWithExtensions(
            $rootPem,
            $rootKey,
            "subjectAltName=DNS:localhost\nbasicConstraints=CA:FALSE\nkeyUsage=keyEncipherment\nextendedKeyUsage=serverAuth",
        );
        $serverMessage = new CertificateMessage([new CertificateEntry(X509::derFromPem($serverPem))]);
        $validator = CertificateValidator::fromPem($rootPem);

        try {
            $validator->validate($serverMessage, 'localhost');
            self::fail('keyUsage without digitalSignature must fail');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        [, $clientEkuPem] = self::generateLeafWithExtensions(
            $rootPem,
            $rootKey,
            "subjectAltName=DNS:localhost\nbasicConstraints=CA:FALSE\nkeyUsage=digitalSignature\nextendedKeyUsage=clientAuth",
        );
        $clientMessage = new CertificateMessage([new CertificateEntry(X509::derFromPem($clientEkuPem))]);

        try {
            $validator->validate($clientMessage, 'localhost', purpose: 'server');
            self::fail('clientAuth EKU must fail server purpose');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }
        $validator->validate($clientMessage, 'localhost', purpose: 'client');

        [, $policyLeafPem] = self::generateLeafWithExtensions(
            $rootPem,
            $rootKey,
            "subjectAltName=DNS:localhost\nbasicConstraints=CA:FALSE\nkeyUsage=digitalSignature\nextendedKeyUsage=serverAuth\ncertificatePolicies=1.2.3.4",
        );
        $policyMessage = new CertificateMessage([new CertificateEntry(X509::derFromPem($policyLeafPem))]);
        CertificateValidator::fromPem($rootPem, [], ['1.2.3.4'])->validate($policyMessage, 'localhost');

        try {
            CertificateValidator::fromPem($rootPem, [], ['9.9.9.9'])->validate($policyMessage, 'localhost');
            self::fail('Disallowed certificate policy must be rejected');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        [$limitedRootKey, $limitedRootPem] = self::generateSelfSignedCa("basicConstraints=CA:TRUE,pathlen:0\nkeyUsage=keyCertSign,cRLSign");
        [$intermediateKey, $intermediatePem] = self::generateIntermediate($limitedRootPem, $limitedRootKey, 'Limited Intermediate');
        [, $deepLeafPem] = self::generateLeaf($intermediatePem, $intermediateKey, ['DNS:deep.example.test']);
        $deepMessage = new CertificateMessage([
            new CertificateEntry(X509::derFromPem($deepLeafPem)),
            new CertificateEntry(X509::derFromPem($intermediatePem)),
        ]);

        try {
            CertificateValidator::fromPem($limitedRootPem)->validate($deepMessage, 'deep.example.test');
            self::fail('pathLenConstraint violation must be rejected');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        [$ncKey, $ncPem] = self::generateSelfSignedCa("basicConstraints=CA:TRUE\nnameConstraints=permitted;DNS:.example.test,excluded;DNS:.bad.example.test");
        [, $allowedLeaf] = self::generateLeaf($ncPem, $ncKey, ['DNS:api.example.test']);
        $ncValidator = CertificateValidator::fromPem($ncPem);
        $ncValidator->validate(new CertificateMessage([new CertificateEntry(X509::derFromPem($allowedLeaf))]), 'api.example.test');

        foreach (['other.test', 'x.bad.example.test'] as $badHost) {
            [, $badLeaf] = self::generateLeaf($ncPem, $ncKey, ['DNS:' . $badHost]);

            try {
                $ncValidator->validate(new CertificateMessage([new CertificateEntry(X509::derFromPem($badLeaf))]), $badHost);
                self::fail('Name constraint violation must be rejected: ' . $badHost);
            } catch (QuicException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function checksCrlAndOcspRevocationResponses(): void
    {
        [$caKey, $caPem] = self::generateSelfSignedCa();
        [, $leafPem] = self::generateLeaf($caPem, $caKey, ['DNS:localhost']);
        $leafDer = X509::derFromPem($leafPem);
        $parsed = \openssl_x509_parse(\Renesans\Quic\Tls\X509::pemFromDer($leafDer));
        self::assertIsArray($parsed);
        $serialHex = (string) ($parsed['serialNumberHex'] ?? '01');
        $serialBytes = \hex2bin(\strlen($serialHex) % 2 === 0 ? $serialHex : '0' . $serialHex);
        self::assertIsString($serialBytes);
        $serialBytes = \ltrim($serialBytes, "\x00");
        if ($serialBytes === '') {
            $serialBytes = "\x00";
        }

        $alg = self::der(0x30, self::der(0x06, (string) \hex2bin('2a8648ce3d040302')));
        $tbs = self::der(
            0x30,
            $alg
            . self::der(0x30, '')
            . self::der(0x17, '260101000000Z')
            . self::der(0x17, '270101000000Z')
            . self::der(0x30, self::der(0x30, self::der(0x02, $serialBytes) . self::der(0x17, '260101000000Z'))),
        );
        $signature = '';
        self::assertTrue(\openssl_sign($tbs, $signature, $caKey, 'sha256'));
        $crlDer = self::der(0x30, $tbs . $alg . self::der(0x03, "\x00" . $signature));
        $crlPem = "-----BEGIN X509 CRL-----\n" . \chunk_split(\base64_encode($crlDer), 64, "\n") . "-----END X509 CRL-----\n";
        $crl = CertificateRevocationList::fromPem($crlPem);
        self::assertTrue($crl->revokes((string) $parsed['serialNumberHex'] ? \ltrim((string) $parsed['serialNumberHex'], '0') : '0'));

        $message = new CertificateMessage([new CertificateEntry($leafDer)]);

        try {
            new CertificateValidator([$caPem], [$crlPem])->validate($message, 'localhost');
            self::fail('Revoked certificate by CRL must be rejected');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        // OCSP good response signed by issuer.
        $goodOcsp = self::createOcspResponse($caKey, $caPem, $serialBytes, 0x80);
        new CertificateValidator([$caPem])->validate($message, 'localhost', null, 'server', $goodOcsp);

        $ocsp = OcspResponse::fromDer($goodOcsp);
        self::assertSame(0, $ocsp->certStatus);

        $revokedOcsp = self::createOcspResponse($caKey, $caPem, $serialBytes, 0x81);

        try {
            new CertificateValidator([$caPem])->validate($message, 'localhost', null, 'server', $revokedOcsp);
            self::fail('Revoked certificate by OCSP must be rejected');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        $tampered = $goodOcsp;
        $tampered[\strlen($tampered) - 1] = \pack('C', \ord($tampered[\strlen($tampered) - 1]) ^ 0x01);

        try {
            new CertificateValidator([$caPem])->validate($message, 'localhost', null, 'server', $tampered);
            self::fail('Tampered OCSP signature must be rejected');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }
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
    public function requiresExplicitInsecureOptInToSkipCertificateValidation(): void
    {
        try {
            QuicConnection::client();
            self::fail('Client without validator, server name or insecure flag must fail');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('Server name is required', $exception->getMessage());
        }

        [$caKey, $caPem] = self::generateSelfSignedCa();
        [, $leafPem] = self::generateLeaf($caPem, $caKey, ['DNS:localhost']);
        $validator = CertificateValidator::fromPem($caPem);

        try {
            QuicConnection::client(
                null,
                'h3',
                $validator,
                'localhost',
                insecure: true,
            );
            self::fail('Insecure flag must not be combined with a certificate validator');
        } catch (\InvalidArgumentException $exception) {
            self::assertSame('Insecure mode cannot be combined with a certificate validator', $exception->getMessage());
        }

        [$privateKey, $certificatePem] = self::generateLeaf($caPem, $caKey, ['DNS:localhost']);
        $insecureClient = QuicConnection::client(insecure: true);
        $server = QuicConnection::server($certificatePem, $privateKey);
        $this->pump($insecureClient, $server, $insecureClient->start());
        self::assertTrue($insecureClient->isConnected());
        self::assertTrue($server->isConnected());

        try {
            $secureClient = QuicConnection::client(serverName: 'localhost');
            $secureServer = QuicConnection::server($certificatePem, $privateKey);
            $this->pump($secureClient, $secureServer, $secureClient->start());
            self::fail('Self-signed server certificate must not be accepted by default');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }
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

    /**
     * @param list<string> $initial
     */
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
    private static function generateSelfSignedCa(?string $extensions = null): array
    {
        $key = self::newEcKey();

        if ($extensions === null) {
            $csr = @\openssl_csr_new(['commonName' => 'Test CA'], $key, ['digest_alg' => 'sha256']);
            self::assertInstanceOf(\OpenSSLCertificateSigningRequest::class, $csr);
            $certificate = @\openssl_csr_sign($csr, null, $key, 365, ['digest_alg' => 'sha256'], 1);
        } else {
            $config = self::writeOpenSslConfig($extensions);
            $csr = @\openssl_csr_new(['commonName' => 'Test CA'], $key, ['digest_alg' => 'sha256']);
            self::assertInstanceOf(\OpenSSLCertificateSigningRequest::class, $csr);
            $certificate = @\openssl_csr_sign(
                $csr,
                null,
                $key,
                365,
                ['digest_alg' => 'sha256', 'config' => $config, 'x509_extensions' => 'ext'],
                1,
            );
            @\unlink($config);
        }

        self::assertNotFalse($certificate);
        $pem = '';
        self::assertTrue(\openssl_x509_export($certificate, $pem));

        return [$key, $pem];
    }

    /**
     * @return array{0: OpenSSLAsymmetricKey, 1: string}
     */
    private static function generateLeafWithExtensions(string $caPem, OpenSSLAsymmetricKey $caKey, string $extensions): array
    {
        $caCertificate = \openssl_x509_read($caPem);
        self::assertInstanceOf(OpenSSLCertificate::class, $caCertificate);
        $config = self::writeOpenSslConfig($extensions);
        $key = self::newEcKey();

        try {
            $csr = @\openssl_csr_new(
                ['commonName' => 'ignored'],
                $key,
                ['digest_alg' => 'sha256', 'config' => $config, 'req_extensions' => 'ext'],
            );
            self::assertInstanceOf(\OpenSSLCertificateSigningRequest::class, $csr);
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

    private static function der(int $tag, string $value): string
    {
        $length = \strlen($value);

        if ($length < 128) {
            return \chr($tag & 0xFF) . \chr($length) . $value;
        }

        $lengthBytes = \ltrim(\pack('N', $length), "\0");

        return \chr($tag & 0xFF) . \chr((0x80 | \strlen($lengthBytes)) & 0xFF) . $lengthBytes . $value;
    }

    private static function createOcspResponse(OpenSSLAsymmetricKey $issuerKey, string $caPem, string $serialBytes, int $statusTag): string
    {
        $caData = CertificateData::fromPem($caPem);
        $sha1Alg = self::der(0x30, self::der(0x06, (string) \hex2bin('2b0e03021a')) . self::der(0x05, ''));
        $certId = self::der(
            0x30,
            $sha1Alg
            . self::der(0x04, \sha1($caData->subjectDer, true))
            . self::der(0x04, \sha1($caData->publicKeyBits, true))
            . self::der(0x02, $serialBytes),
        );
        $alg = self::der(0x30, self::der(0x06, (string) \hex2bin('2a8648ce3d040302')));
        $status = $statusTag === 0x80 ? self::der(0x80, '') : self::der(0x81, self::der(0x18, '20250101000000Z'));
        $single = self::der(0x30, $certId . $status . self::der(0x18, '20260101000000Z'));
        $tbs = self::der(
            0x30,
            self::der(0xA1, self::der(0x30, ''))
            . self::der(0x18, '20260101000000Z')
            . self::der(0x30, $single),
        );
        $signature = '';
        self::assertTrue(\openssl_sign($tbs, $signature, $issuerKey, 'sha256'));
        $basic = self::der(0x30, $tbs . $alg . self::der(0x03, "\0" . $signature));
        $responseBytes = self::der(
            0x30,
            self::der(0x06, (string) \hex2bin('2b0601050507300101')) . self::der(0x04, $basic),
        );

        return self::der(0x30, self::der(0x0A, "\0") . self::der(0xA0, $responseBytes));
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
            self::assertInstanceOf(\OpenSSLCertificateSigningRequest::class, $csr);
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
            self::assertInstanceOf(\OpenSSLCertificateSigningRequest::class, $csr);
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
            self::assertInstanceOf(\OpenSSLCertificateSigningRequest::class, $csr);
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
