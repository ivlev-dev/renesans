<?php

declare(strict_types=1);

namespace Renesans\Quic\Tests;

use OpenSSLAsymmetricKey;
use OpenSSLCertificate;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Quic\QuicException;
use Renesans\Quic\Tls\CertificateEntry;
use Renesans\Quic\Tls\CertificateMessage;
use Renesans\Quic\Tls\CertificateValidator;
use Renesans\Quic\Tls\Internal\CertificateData;
use Renesans\Quic\Tls\Internal\RevocationFetcher;
use Renesans\Quic\Tls\X509;

final class CertificateValidationRfc5280Test extends TestCase
{
    #[Test]
    public function enforcesIpEmailUriAndDirectoryNameConstraints(): void
    {
        $extensions = <<<'CNF'
basicConstraints=critical,CA:TRUE
keyUsage=critical,keyCertSign,cRLSign
nameConstraints=critical,permitted;IP:10.0.0.0/255.0.0.0,excluded;IP:10.0.1.0/255.255.255.0,permitted;email:.example.test,excluded;email:.bad.example.test,permitted;URI:.example.test,permitted;dirName:alloweddir,excluded;dirName:baddir
[alloweddir]
C=US
O=Example
[baddir]
C=US
O=Bad
CNF;
        [$caKey, $caPem] = self::generateSelfSignedCa($extensions);
        $validator = CertificateValidator::fromPem($caPem);

        [$leafKey, $leafPem] = self::generateSignedCertificate(
            $caPem,
            $caKey,
            self::leafExtensions(
                'DNS:api.example.test,IP:10.1.2.3,email:user@sub.example.test,URI:https://api.example.test/path',
            ),
            ['countryName' => 'US', 'organizationName' => 'Example', 'commonName' => 'api.example.test'],
        );
        $message = new CertificateMessage([new CertificateEntry(X509::derFromPem($leafPem))]);
        $validator->validate($message, 'api.example.test');
        $validator->validate($message, '10.1.2.3');

        $deniedCertificates = [
            'excluded IP' => [
                self::leafExtensions('DNS:localhost,IP:10.0.1.5'),
                ['countryName' => 'US', 'organizationName' => 'Example', 'commonName' => 'leaf'],
                'localhost',
            ],
            'unpermitted IP' => [
                self::leafExtensions('DNS:localhost,IP:192.168.1.10'),
                ['countryName' => 'US', 'organizationName' => 'Example', 'commonName' => 'leaf'],
                'localhost',
            ],
            'excluded email' => [
                self::leafExtensions('DNS:localhost,email:user@host.bad.example.test'),
                ['countryName' => 'US', 'organizationName' => 'Example', 'commonName' => 'leaf'],
                'localhost',
            ],
            'unpermitted email' => [
                self::leafExtensions('DNS:localhost,email:user@other.test'),
                ['countryName' => 'US', 'organizationName' => 'Example', 'commonName' => 'leaf'],
                'localhost',
            ],
            'unpermitted URI' => [
                self::leafExtensions('DNS:localhost,URI:https://other.test/resource'),
                ['countryName' => 'US', 'organizationName' => 'Example', 'commonName' => 'leaf'],
                'localhost',
            ],
            'excluded dirName' => [
                self::leafExtensions('DNS:localhost'),
                ['countryName' => 'US', 'organizationName' => 'Bad', 'commonName' => 'leaf'],
                'localhost',
            ],
            'unpermitted dirName' => [
                self::leafExtensions('DNS:localhost'),
                ['countryName' => 'DE', 'organizationName' => 'Other', 'commonName' => 'leaf'],
                'localhost',
            ],
        ];

        foreach ($deniedCertificates as $label => [$extensions, $subject, $hostname]) {
            [, $badLeafPem] = self::generateSignedCertificate($caPem, $caKey, $extensions, $subject);
            $badMessage = new CertificateMessage([new CertificateEntry(X509::derFromPem($badLeafPem))]);

            try {
                $validator->validate($badMessage, $hostname);
                self::fail('Name constraint violation must be rejected: ' . $label);
            } catch (QuicException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function processesCertificatePoliciesAnyPolicyMappingsAndConstraints(): void
    {
        [$rootKey, $rootPem] = self::generateSelfSignedCa();
        [$intermediateKey, $intermediatePem] = self::generateSignedCertificate(
            $rootPem,
            $rootKey,
            "basicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign\ncertificatePolicies=1.2.3.4\npolicyMappings=1.2.3.4:1.2.3.5",
            ['commonName' => 'Policy Intermediate CA'],
            365,
        );
        [, $mappedLeafPem] = self::generateSignedCertificate(
            $intermediatePem,
            $intermediateKey,
            self::leafExtensions('DNS:policy.example.test') . "\ncertificatePolicies=1.2.3.5",
        );
        $mappedMessage = new CertificateMessage([
            new CertificateEntry(X509::derFromPem($mappedLeafPem)),
            new CertificateEntry(X509::derFromPem($intermediatePem)),
        ]);

        CertificateValidator::fromPem($rootPem, [], ['1.2.3.4'])->validate($mappedMessage, 'policy.example.test');

        try {
            CertificateValidator::fromPem($rootPem, [], ['9.9.9.9'])->validate($mappedMessage, 'policy.example.test');
            self::fail('Disallowed policy must be rejected');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        [, $anyPolicyLeafPem] = self::generateSignedCertificate(
            $rootPem,
            $rootKey,
            self::leafExtensions('DNS:any.example.test') . "\ncertificatePolicies=2.5.29.32.0",
        );
        $anyPolicyMessage = new CertificateMessage([new CertificateEntry(X509::derFromPem($anyPolicyLeafPem))]);
        CertificateValidator::fromPem($rootPem, [], ['1.2.3.4'])->validate($anyPolicyMessage, 'any.example.test');

        [, $noPolicyLeafPem] = self::generateSignedCertificate(
            $rootPem,
            $rootKey,
            self::leafExtensions('DNS:nopolicy.example.test'),
        );
        $noPolicyMessage = new CertificateMessage([new CertificateEntry(X509::derFromPem($noPolicyLeafPem))]);

        try {
            CertificateValidator::fromPem($rootPem, [], ['1.2.3.4'])->validate($noPolicyMessage, 'nopolicy.example.test');
            self::fail('Missing certificatePolicies must be rejected when explicit policy is required');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        // Empty allowedPolicies preserves the legacy behavior.
        CertificateValidator::fromPem($rootPem)->validate($noPolicyMessage, 'nopolicy.example.test');

        [$inhibitAnyKey, $inhibitAnyPem] = self::generateSelfSignedCa(
            "basicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign\ninhibitAnyPolicy=0",
        );
        [, $inhibitedAnyLeafPem] = self::generateSignedCertificate(
            $inhibitAnyPem,
            $inhibitAnyKey,
            self::leafExtensions('DNS:inhibit.example.test') . "\ncertificatePolicies=2.5.29.32.0",
        );
        $inhibitedAnyMessage = new CertificateMessage([new CertificateEntry(X509::derFromPem($inhibitedAnyLeafPem))]);

        try {
            CertificateValidator::fromPem($inhibitAnyPem, [], ['1.2.3.4'])
                ->validate($inhibitedAnyMessage, 'inhibit.example.test');
            self::fail('Inhibited anyPolicy must be rejected');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        [$inhibitMapKey, $inhibitMapPem] = self::generateSelfSignedCa(
            "basicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign\npolicyConstraints=inhibitPolicyMapping:0",
        );
        [$mappingCaKey, $mappingCaPem] = self::generateSignedCertificate(
            $inhibitMapPem,
            $inhibitMapKey,
            "basicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign\ncertificatePolicies=1.2.3.4\npolicyMappings=1.2.3.4:1.2.3.5",
            ['commonName' => 'Mapping CA'],
            365,
        );
        [, $inhibitedLeafPem] = self::generateSignedCertificate(
            $mappingCaPem,
            $mappingCaKey,
            self::leafExtensions('DNS:mapping.example.test') . "\ncertificatePolicies=1.2.3.5",
        );
        $inhibitedMapMessage = new CertificateMessage([
            new CertificateEntry(X509::derFromPem($inhibitedLeafPem)),
            new CertificateEntry(X509::derFromPem($mappingCaPem)),
        ]);

        try {
            CertificateValidator::fromPem($inhibitMapPem, [], ['1.2.3.4'])
                ->validate($inhibitedMapMessage, 'mapping.example.test');
            self::fail('Inhibited policy mapping must be rejected');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        [$anyCaKey, $anyCaPem] = self::generateSelfSignedCa();
        [$anyIntermediateKey, $anyIntermediatePem] = self::generateSignedCertificate(
            $anyCaPem,
            $anyCaKey,
            "basicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign\ncertificatePolicies=2.5.29.32.0",
            ['commonName' => 'Any Policy CA'],
            365,
        );
        [, $explicitLeafPem] = self::generateSignedCertificate(
            $anyIntermediatePem,
            $anyIntermediateKey,
            self::leafExtensions('DNS:explicit.example.test') . "\ncertificatePolicies=1.2.3.7",
        );
        $explicitMessage = new CertificateMessage([
            new CertificateEntry(X509::derFromPem($explicitLeafPem)),
            new CertificateEntry(X509::derFromPem($anyIntermediatePem)),
        ]);
        CertificateValidator::fromPem($anyCaPem, [], ['1.2.3.7'])->validate($explicitMessage, 'explicit.example.test');
    }

    #[Test]
    public function validatesDelegatedOcspResponder(): void
    {
        $now = \time() + 5;
        [$caKey, $caPem] = self::generateSelfSignedCa(
            "basicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign",
        );
        [, $leafPem] = self::generateSignedCertificate(
            $caPem,
            $caKey,
            self::leafExtensions('DNS:localhost'),
        );
        [$responderKey, $responderPem] = self::generateSignedCertificate(
            $caPem,
            $caKey,
            "basicConstraints=CA:FALSE\nkeyUsage=digitalSignature\nextendedKeyUsage=1.3.6.1.5.5.7.3.9",
            ['commonName' => 'OCSP Responder'],
            365,
        );
        [$badResponderKey, $badResponderPem] = self::generateSignedCertificate(
            $caPem,
            $caKey,
            "basicConstraints=CA:FALSE\nkeyUsage=digitalSignature\nextendedKeyUsage=serverAuth",
            ['commonName' => 'Bad Responder'],
            365,
        );

        $caData = CertificateData::fromPem($caPem);
        $leafData = CertificateData::fromPem($leafPem);
        $responderData = CertificateData::fromPem($responderPem);
        $message = new CertificateMessage([new CertificateEntry(X509::derFromPem($leafPem))]);
        $validator = CertificateValidator::fromPem($caPem);

        foreach (['byName', 'byKey'] as $responderNameType) {
            $good = self::createOcspResponse(
                $responderKey,
                $caData,
                $leafData,
                0x80,
                $responderNameType,
                $responderData,
                X509::derFromPem($responderPem),
            );
            $validator->validate($message, 'localhost', $now, 'server', $good);
        }

        $revoked = self::createOcspResponse(
            $responderKey,
            $caData,
            $leafData,
            0xA1,
            'byName',
            $responderData,
            X509::derFromPem($responderPem),
        );

        try {
            $validator->validate($message, 'localhost', $now, 'server', $revoked);
            self::fail('Revoked delegated OCSP response must be rejected');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        $unknown = self::createOcspResponse(
            $responderKey,
            $caData,
            $leafData,
            0x82,
            'byName',
            $responderData,
            X509::derFromPem($responderPem),
        );

        try {
            $validator->validate($message, 'localhost', $now, 'server', $unknown);
            self::fail('Unknown delegated OCSP status must be rejected');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        $wrongEku = self::createOcspResponse(
            $badResponderKey,
            $caData,
            $leafData,
            0x80,
            'byName',
            CertificateData::fromPem($badResponderPem),
            X509::derFromPem($badResponderPem),
        );

        try {
            $validator->validate($message, 'localhost', $now, 'server', $wrongEku);
            self::fail('Responder without id-kp-OCSPSigning must be rejected');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        $wrongSignature = self::createOcspResponse(
            $badResponderKey,
            $caData,
            $leafData,
            0x80,
            'byName',
            $responderData,
            X509::derFromPem($responderPem),
        );

        try {
            $validator->validate($message, 'localhost', $now, 'server', $wrongSignature);
            self::fail('Delegated OCSP response with wrong signature must be rejected');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        $wrongResponderId = self::createOcspResponse(
            $responderKey,
            $caData,
            $leafData,
            0x80,
            'byName',
            $responderData,
            X509::derFromPem($responderPem),
            idCertificate: $leafData,
        );

        try {
            $validator->validate($message, 'localhost', $now, 'server', $wrongResponderId);
            self::fail('Delegated OCSP responderID mismatch must be rejected');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        $wrongKeyHash = self::createOcspResponse(
            $responderKey,
            $caData,
            $leafData,
            0x80,
            'byKey',
            $responderData,
            X509::derFromPem($responderPem),
            idCertificate: $leafData,
        );

        try {
            $validator->validate($message, 'localhost', $now, 'server', $wrongKeyHash);
            self::fail('Delegated OCSP byKey mismatch must be rejected');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        [$otherCaKey, $otherCaPem] = self::generateSelfSignedCa(
            "basicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign",
        );
        [$foreignResponderKey, $foreignResponderPem] = self::generateSignedCertificate(
            $otherCaPem,
            $otherCaKey,
            "basicConstraints=CA:FALSE\nkeyUsage=digitalSignature\nextendedKeyUsage=1.3.6.1.5.5.7.3.9",
            ['commonName' => 'Foreign Responder'],
            365,
        );
        $foreignResponderData = CertificateData::fromPem($foreignResponderPem);
        $foreign = self::createOcspResponse(
            $foreignResponderKey,
            $caData,
            $leafData,
            0x80,
            'byName',
            $foreignResponderData,
            X509::derFromPem($foreignResponderPem),
        );

        try {
            $validator->validate($message, 'localhost', $now, 'server', $foreign);
            self::fail('Delegated responder issued by another CA must be rejected');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        [$shortResponderKey, $shortResponderPem] = self::generateSignedCertificate(
            $caPem,
            $caKey,
            "basicConstraints=CA:FALSE\nkeyUsage=digitalSignature\nextendedKeyUsage=1.3.6.1.5.5.7.3.9",
            ['commonName' => 'Short Lived Responder'],
            1,
        );
        $shortResponderData = CertificateData::fromPem($shortResponderPem);
        $expiredResponder = self::createOcspResponse(
            $shortResponderKey,
            $caData,
            $leafData,
            0x80,
            'byName',
            $shortResponderData,
            X509::derFromPem($shortResponderPem),
        );

        try {
            $validator->validate($message, 'localhost', $now + 3 * 86400, 'server', $expiredResponder);
            self::fail('Expired responder certificate must be rejected');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        $wrongCertId = self::createOcspResponse(
            $responderKey,
            $caData,
            $leafData,
            0x80,
            'byName',
            $responderData,
            X509::derFromPem($responderPem),
            corruptIssuerHash: true,
        );

        try {
            $validator->validate($message, 'localhost', $now, 'server', $wrongCertId);
            self::fail('Mismatched OCSP CertID issuer hash must be rejected');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        $expiredResponse = self::createOcspResponse(
            $responderKey,
            $caData,
            $leafData,
            0x80,
            'byName',
            $responderData,
            X509::derFromPem($responderPem),
            producedAt: $now - 7200,
            thisUpdate: $now - 7200,
            nextUpdate: $now - 3600,
        );

        try {
            $validator->validate($message, 'localhost', $now, 'server', $expiredResponse);
            self::fail('Expired OCSP response must be rejected');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        $futureResponse = self::createOcspResponse(
            $responderKey,
            $caData,
            $leafData,
            0x80,
            'byName',
            $responderData,
            X509::derFromPem($responderPem),
            producedAt: $now + 3600,
            thisUpdate: $now,
        );

        try {
            $validator->validate($message, 'localhost', $now, 'server', $futureResponse);
            self::fail('OCSP response with future producedAt must be rejected');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        // Direct issuer response with a real SHA-1 CertID and byKey responderID.
        $direct = self::createOcspResponse($caKey, $caData, $leafData, 0x80, 'byKey');
        $validator->validate($message, 'localhost', $now, 'server', $direct);
    }

    #[Test]
    public function validatesCrlAndDeltaCrl(): void
    {
        $now = \time() + 5;
        [$caKey, $caPem] = self::generateSelfSignedCa(
            "basicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign",
        );
        [, $leafPem] = self::generateSignedCertificate(
            $caPem,
            $caKey,
            self::leafExtensions('DNS:localhost'),
        );
        $caData = CertificateData::fromPem($caPem);
        $leafData = CertificateData::fromPem($leafPem);
        $serial = self::normalizedSerial($leafData);
        $message = new CertificateMessage([new CertificateEntry(X509::derFromPem($leafPem))]);

        $base = self::createCrl($caKey, $caData, [], $now - 60, $now + 3600, 10);
        CertificateValidator::fromPem($caPem, [$base])->validate($message, 'localhost');

        $baseRevoked = self::createCrl($caKey, $caData, [['serial' => $serial]], $now - 60, $now + 3600, 10);

        try {
            CertificateValidator::fromPem($caPem, [$baseRevoked])->validate($message, 'localhost');
            self::fail('Certificate revoked by base CRL must be rejected');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        $deltaRevoked = self::createCrl($caKey, $caData, [['serial' => $serial]], $now - 60, $now + 3600, 11, 10);

        try {
            CertificateValidator::fromPem($caPem, [$base, $deltaRevoked])->validate($message, 'localhost');
            self::fail('Certificate revoked by delta CRL must be rejected');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        $deltaRemoved = self::createCrl(
            $caKey,
            $caData,
            [['serial' => $serial, 'reason' => 8]],
            $now - 60,
            $now + 3600,
            11,
            10,
        );
        CertificateValidator::fromPem($caPem, [$baseRevoked, $deltaRemoved])->validate($message, 'localhost');

        try {
            CertificateValidator::fromPem($caPem, [$deltaRemoved])->validate($message, 'localhost');
            self::fail('Delta CRL without base CRL must be rejected');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        $mismatchedDelta = self::createCrl($caKey, $caData, [], $now - 60, $now + 3600, 12, 9);

        try {
            CertificateValidator::fromPem($caPem, [$base, $mismatchedDelta])->validate($message, 'localhost');
            self::fail('Delta CRL with unknown base CRL number must be rejected');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        $expired = self::createCrl($caKey, $caData, [], $now - 7200, $now - 3600, 10);

        try {
            CertificateValidator::fromPem($caPem, [$expired])->validate($message, 'localhost');
            self::fail('Expired CRL must be rejected');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        $noNextUpdate = self::createCrl($caKey, $caData, [], $now - 60, null, 10);
        CertificateValidator::fromPem($caPem, [$noNextUpdate])->validate($message, 'localhost');

        try {
            CertificateValidator::fromPem($caPem, [$noNextUpdate], [], null, true)->validate($message, 'localhost');
            self::fail('CRL without nextUpdate must be rejected in strict mode');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        [$otherKey] = self::generateSelfSignedCa();
        $badSignature = self::createCrl($otherKey, $caData, [], $now - 60, $now + 3600, 10);

        try {
            CertificateValidator::fromPem($caPem, [$badSignature])->validate($message, 'localhost');
            self::fail('CRL with invalid signature must be rejected');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function fetchesCrlOcspAndDeltaCrlThroughFetcherCallable(): void
    {
        $now = \time() + 5;
        [$caKey, $caPem] = self::generateSelfSignedCa(
            "basicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign",
        );
        $leafExtensions = self::leafExtensions('DNS:localhost')
            . "\ncrlDistributionPoints=URI:http://crl.example.test/base.crl"
            . "\nfreshestCRL=URI:http://crl.example.test/delta.crl"
            . "\nauthorityInfoAccess=OCSP;URI:http://ocsp.example.test/";
        [, $leafPem] = self::generateSignedCertificate($caPem, $caKey, $leafExtensions);
        $caData = CertificateData::fromPem($caPem);
        $leafData = CertificateData::fromPem($leafPem);
        $serial = self::normalizedSerial($leafData);
        $message = new CertificateMessage([new CertificateEntry(X509::derFromPem($leafPem))]);

        $base = self::createCrl($caKey, $caData, [], $now - 60, $now + 3600, 10);
        $delta = self::createCrl($caKey, $caData, [], $now - 60, $now + 3600, 11, 10);
        $baseRevoked = self::createCrl($caKey, $caData, [['serial' => $serial]], $now - 60, $now + 3600, 10);
        $deltaRevoked = self::createCrl($caKey, $caData, [['serial' => $serial]], $now - 60, $now + 3600, 11, 10);
        $goodOcsp = self::createOcspResponse(
            $caKey,
            $caData,
            $leafData,
            0x80,
            'byKey',
            producedAt: $now - 60,
            thisUpdate: $now - 60,
            nextUpdate: $now + 3600,
        );
        $revokedOcsp = self::createOcspResponse(
            $caKey,
            $caData,
            $leafData,
            0xA1,
            'byKey',
            producedAt: $now - 60,
            thisUpdate: $now - 60,
            nextUpdate: $now + 3600,
        );

        $requested = [];
        $fetcher = static function (string $url) use (&$requested, $base, $delta, $goodOcsp): ?string {
            $requested[] = $url;

            return match (true) {
                $url === 'http://crl.example.test/base.crl' => $base,
                $url === 'http://crl.example.test/delta.crl' => $delta,
                \str_starts_with($url, 'http://ocsp.example.test/') => $goodOcsp,
                default => null,
            };
        };
        CertificateValidator::fromPem($caPem, [], [], $fetcher, allowInsecureRevocationUrls: true)->validate($message, 'localhost');
        self::assertContains('http://crl.example.test/base.crl', $requested);
        self::assertContains('http://crl.example.test/delta.crl', $requested);
        $ocspRequests = \array_values(\array_filter(
            $requested,
            static fn (string $url): bool => \str_starts_with($url, 'http://ocsp.example.test/'),
        ));
        self::assertCount(1, $ocspRequests);
        $encoded = \substr($ocspRequests[0], \strlen('http://ocsp.example.test/'));
        $decodedRequest = \base64_decode(\rawurldecode($encoded), true);
        self::assertIsString($decodedRequest);
        self::assertStringStartsWith("\x30", $decodedRequest);

        // Offline default: no fetcher means no HTTP requests are made.
        CertificateValidator::fromPem($caPem)->validate($message, 'localhost');

        $revokedFetcher = static function (string $url) use ($base, $deltaRevoked, $goodOcsp): ?string {
            return match (true) {
                $url === 'http://crl.example.test/base.crl' => $base,
                $url === 'http://crl.example.test/delta.crl' => $deltaRevoked,
                \str_starts_with($url, 'http://ocsp.example.test/') => $goodOcsp,
                default => null,
            };
        };

        try {
            CertificateValidator::fromPem($caPem, [], [], $revokedFetcher, allowInsecureRevocationUrls: true)->validate($message, 'localhost');
            self::fail('Certificate revoked by fetched delta CRL must be rejected');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        $revokedBaseFetcher = static function (string $url) use ($baseRevoked, $delta, $goodOcsp): ?string {
            return match (true) {
                $url === 'http://crl.example.test/base.crl' => $baseRevoked,
                $url === 'http://crl.example.test/delta.crl' => $delta,
                \str_starts_with($url, 'http://ocsp.example.test/') => $goodOcsp,
                default => null,
            };
        };

        try {
            CertificateValidator::fromPem($caPem, [], [], $revokedBaseFetcher, allowInsecureRevocationUrls: true)->validate($message, 'localhost');
            self::fail('Certificate revoked by fetched base CRL must be rejected');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        $revokedOcspFetcher = static function (string $url) use ($base, $delta, $revokedOcsp): ?string {
            return match (true) {
                $url === 'http://crl.example.test/base.crl' => $base,
                $url === 'http://crl.example.test/delta.crl' => $delta,
                \str_starts_with($url, 'http://ocsp.example.test/') => $revokedOcsp,
                default => null,
            };
        };

        try {
            CertificateValidator::fromPem($caPem, [], [], $revokedOcspFetcher, allowInsecureRevocationUrls: true)->validate($message, 'localhost');
            self::fail('Certificate revoked by fetched OCSP response must be rejected');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        $failingFetcher = static fn (string $url): ?string => null;
        CertificateValidator::fromPem($caPem, [], [], $failingFetcher, allowInsecureRevocationUrls: true)->validate($message, 'localhost');

        try {
            CertificateValidator::fromPem($caPem, [], [], $failingFetcher, true, allowInsecureRevocationUrls: true)->validate($message, 'localhost');
            self::fail('Strict revocation fetching must fail when no data can be fetched');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        $expiredBase = self::createCrl($caKey, $caData, [], $now - 7200, $now - 3600, 10);
        $expiredFetcher = static function (string $url) use ($expiredBase, $delta, $goodOcsp): ?string {
            return match (true) {
                $url === 'http://crl.example.test/base.crl' => $expiredBase,
                $url === 'http://crl.example.test/delta.crl' => $delta,
                \str_starts_with($url, 'http://ocsp.example.test/') => $goodOcsp,
                default => null,
            };
        };

        try {
            CertificateValidator::fromPem($caPem, [], [], $expiredFetcher, allowInsecureRevocationUrls: true)->validate($message, 'localhost');
            self::fail('Expired fetched CRL must be rejected');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        // A fetched OCSP response takes precedence only when explicit response is absent.
        $malformedFetcher = static function (string $url) use ($base, $delta): ?string {
            return match (true) {
                $url === 'http://crl.example.test/base.crl' => $base,
                $url === 'http://crl.example.test/delta.crl' => $delta,
                \str_starts_with($url, 'http://ocsp.example.test/') => "\x30\x00",
                default => null,
            };
        };

        try {
            CertificateValidator::fromPem($caPem, [], [], $malformedFetcher, allowInsecureRevocationUrls: true)->validate($message, 'localhost');
            self::fail('Malformed fetched OCSP response must be rejected');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        // Default RevocationFetcher supports file:// URLs.
        $crlFile = \tempnam(\sys_get_temp_dir(), 'quic-crl-');
        self::assertIsString($crlFile);
        self::assertNotFalse(\file_put_contents($crlFile, $base));

        try {
            $url = 'file://' . $crlFile;
            self::assertSame($base, RevocationFetcher::insecureForTests()($url));
            self::assertNull(RevocationFetcher::insecureForTests()('ftp://example.test/base.crl'));
        } finally {
            @\unlink($crlFile);
        }
    }

    private static function leafExtensions(string $subjectAltName): string
    {
        return "basicConstraints=CA:FALSE\nkeyUsage=digitalSignature\nextendedKeyUsage=serverAuth\nsubjectAltName="
            . $subjectAltName;
    }

    /**
     * @param array<string, string> $dn
     * @return array{0: OpenSSLAsymmetricKey, 1: string}
     */
    private static function generateSelfSignedCa(?string $extensions = null, array $dn = ['commonName' => 'Test CA']): array
    {
        $key = self::newEcKey();

        if ($extensions === null) {
            $csr = @\openssl_csr_new($dn, $key, ['digest_alg' => 'sha256']);
            self::assertInstanceOf(\OpenSSLCertificateSigningRequest::class, $csr);
            $certificate = @\openssl_csr_sign($csr, null, $key, 365, ['digest_alg' => 'sha256'], 1);
        } else {
            $config = self::writeOpenSslConfig($extensions);
            $csr = @\openssl_csr_new($dn, $key, ['digest_alg' => 'sha256', 'config' => $config, 'req_extensions' => 'ext']);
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
     * @param array<string, string> $dn
     * @return array{0: OpenSSLAsymmetricKey, 1: string}
     */
    private static function generateSignedCertificate(
        string $caPem,
        OpenSSLAsymmetricKey $caKey,
        string $extensions,
        array $dn = ['commonName' => 'ignored'],
        int $days = 30,
    ): array {
        $caCertificate = \openssl_x509_read($caPem);
        self::assertInstanceOf(OpenSSLCertificate::class, $caCertificate);
        $config = self::writeOpenSslConfig($extensions);
        $key = self::newEcKey();

        try {
            $csr = @\openssl_csr_new(
                $dn,
                $key,
                ['digest_alg' => 'sha256', 'config' => $config, 'req_extensions' => 'ext'],
            );
            self::assertInstanceOf(\OpenSSLCertificateSigningRequest::class, $csr);
            $certificate = @\openssl_csr_sign(
                $csr,
                $caCertificate,
                $caKey,
                $days,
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

    private static function normalizedSerial(CertificateData $certificate): string
    {
        $serial = $certificate->parsed['serialNumberHex'] ?? '';
        $hex = \strtolower(\is_string($serial) ? $serial : '');
        $hex = \ltrim($hex, '0');

        return $hex === '' ? '0' : $hex;
    }

    private static function serialBytes(CertificateData $certificate): string
    {
        $hex = self::normalizedSerial($certificate);
        $hex = \strlen($hex) % 2 === 0 ? $hex : '0' . $hex;
        $bytes = \hex2bin($hex);
        self::assertIsString($bytes);
        $bytes = \ltrim($bytes, "\x00");

        if ($bytes === '') {
            $bytes = "\x00";
        }

        if ((\ord($bytes[0]) & 0x80) !== 0) {
            $bytes = "\x00" . $bytes;
        }

        return $bytes;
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

    private static function derInt(int $value): string
    {
        $bytes = '';

        do {
            $bytes = \chr($value & 0xFF) . $bytes;
            $value >>= 8;
        } while ($value > 0);

        if ((\ord($bytes[0]) & 0x80) !== 0) {
            $bytes = "\x00" . $bytes;
        }

        return self::der(0x02, $bytes);
    }

    private static function generalizedTime(int $timestamp): string
    {
        return self::der(0x18, \gmdate('YmdHis', $timestamp) . 'Z');
    }

    /**
     * @param list<array{serial: string, reason?: int}> $entries
     */
    private static function createCrl(
        OpenSSLAsymmetricKey $signerKey,
        CertificateData $issuer,
        array $entries,
        int $thisUpdate,
        ?int $nextUpdate = null,
        ?int $crlNumber = null,
        ?int $deltaBaseCrlNumber = null,
    ): string {
        $algorithm = self::der(0x30, self::der(0x06, (string) \hex2bin('2a8648ce3d040302')));
        $tbsContent = self::derInt(1)
            . $algorithm
            . $issuer->subjectDer
            . self::generalizedTime($thisUpdate);

        if ($nextUpdate !== null) {
            $tbsContent .= self::generalizedTime($nextUpdate);
        }

        if ($entries !== []) {
            $revoked = '';

            foreach ($entries as $entry) {
                $serial = $entry['serial'];
                $hex = \strlen($serial) % 2 === 0 ? $serial : '0' . $serial;
                $serialBytes = \hex2bin($hex);
                self::assertIsString($serialBytes);
                $serialBytes = \ltrim($serialBytes, "\x00");
                if ($serialBytes === '') {
                    $serialBytes = "\x00";
                }
                if ((\ord($serialBytes[0]) & 0x80) !== 0) {
                    $serialBytes = "\x00" . $serialBytes;
                }

                $entryDer = self::der(0x02, $serialBytes) . self::generalizedTime($thisUpdate);

                if (isset($entry['reason'])) {
                    $reason = self::der(0x0A, \chr($entry['reason'] & 0xFF));
                    $extension = self::der(
                        0x30,
                        self::der(0x06, (string) \hex2bin('551d15')) . self::der(0x04, $reason),
                    );
                    $entryDer .= self::der(0x30, $extension);
                }

                $revoked .= self::der(0x30, $entryDer);
            }

            $tbsContent .= self::der(0x30, $revoked);
        }

        $extensions = '';

        if ($crlNumber !== null) {
            $extensions .= self::der(
                0x30,
                self::der(0x06, (string) \hex2bin('551d14')) . self::der(0x04, self::derInt($crlNumber)),
            );
        }

        if ($deltaBaseCrlNumber !== null) {
            $extensions .= self::der(
                0x30,
                self::der(0x06, (string) \hex2bin('551d1b')) . self::der(0x04, self::derInt($deltaBaseCrlNumber)),
            );
        }

        if ($extensions !== '') {
            $tbsContent .= self::der(0xA0, self::der(0x30, $extensions));
        }

        $tbs = self::der(0x30, $tbsContent);
        $signature = '';
        self::assertTrue(\openssl_sign($tbs, $signature, $signerKey, 'sha256'));
        $crlDer = self::der(0x30, $tbs . $algorithm . self::der(0x03, "\x00" . $signature));

        return "-----BEGIN X509 CRL-----\n"
            . \chunk_split(\base64_encode($crlDer), 64, "\n")
            . "-----END X509 CRL-----\n";
    }

    private static function createOcspResponse(
        OpenSSLAsymmetricKey $signerKey,
        CertificateData $issuer,
        CertificateData $leaf,
        int $statusTag,
        string $responderNameType = 'byName',
        ?CertificateData $responderCertificate = null,
        ?string $responderCertificateDer = null,
        ?CertificateData $idCertificate = null,
        ?int $producedAt = null,
        ?int $thisUpdate = null,
        ?int $nextUpdate = null,
        bool $corruptIssuerHash = false,
    ): string {
        $now = \time();
        $producedAt ??= $now;
        $thisUpdate ??= $now;
        $idCertificate ??= $responderCertificate ?? $issuer;

        if ($responderNameType === 'byKey') {
            $keyHash = \sha1($idCertificate->publicKeyBits, true);
            $responderId = self::der(0xA2, self::der(0x04, $keyHash));
        } else {
            $responderId = self::der(0xA1, $idCertificate->subjectDer);
        }

        $sha1Algorithm = self::der(
            0x30,
            self::der(0x06, (string) \hex2bin('2b0e03021a')) . self::der(0x05, ''),
        );
        $issuerNameHash = \sha1($issuer->subjectDer, true);
        $issuerKeyHash = \sha1($issuer->publicKeyBits, true);

        if ($corruptIssuerHash) {
            $issuerNameHash[0] = \chr(\ord($issuerNameHash[0]) ^ 0xFF);
        }

        $certId = self::der(
            0x30,
            $sha1Algorithm
            . self::der(0x04, $issuerNameHash)
            . self::der(0x04, $issuerKeyHash)
            . self::der(0x02, self::serialBytes($leaf)),
        );

        $status = match ($statusTag) {
            0x80 => self::der(0x80, ''),
            0xA1, 0x81 => self::der(0xA1, self::generalizedTime($thisUpdate)),
            default => self::der(0x82, ''),
        };

        $single = $certId
            . $status
            . self::generalizedTime($thisUpdate);

        if ($nextUpdate !== null) {
            $single .= self::der(0xA0, self::generalizedTime($nextUpdate));
        }

        $tbs = self::der(
            0x30,
            $responderId
            . self::generalizedTime($producedAt)
            . self::der(0x30, self::der(0x30, $single)),
        );
        $algorithm = self::der(0x30, self::der(0x06, (string) \hex2bin('2a8648ce3d040302')));
        $signature = '';
        self::assertTrue(\openssl_sign($tbs, $signature, $signerKey, 'sha256'));
        $basic = $tbs . $algorithm . self::der(0x03, "\x00" . $signature);

        if ($responderCertificateDer !== null) {
            $basic .= self::der(0xA0, self::der(0x30, $responderCertificateDer));
        }

        $basicResponse = self::der(0x30, $basic);
        $responseBytes = self::der(
            0x30,
            self::der(0x06, (string) \hex2bin('2b0601050507300101')) . self::der(0x04, $basicResponse),
        );

        return self::der(0x30, self::der(0x0A, "\0") . self::der(0xA0, $responseBytes));
    }
}
