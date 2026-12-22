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
use Renesans\Quic\Tls\Internal\ArrayRevocationCache;
use Renesans\Quic\Tls\Internal\CertificateData;
use Renesans\Quic\Tls\Internal\Der;
use Renesans\Quic\Tls\Internal\FileRevocationCache;
use Renesans\Quic\Tls\Internal\OcspRequest;
use Renesans\Quic\Tls\Internal\RevocationCache;
use Renesans\Quic\Tls\Internal\RevocationFetcher;
use Renesans\Quic\Tls\Internal\RevocationTransport;
use Renesans\Quic\Tls\X509;

final class CertificateValidationRevocationAdvancedTest extends TestCase
{
    #[Test]
    public function sendsOcspPostRequestsAndValidatesDirectAndDelegatedResponses(): void
    {
        $now = \time() + 5;
        [$caKey, $caPem] = self::generateSelfSignedCa(
            "basicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign",
        );
        $leafExtensions = self::leafExtensions('DNS:localhost')
            . "\nauthorityInfoAccess=OCSP;URI:http://ocsp.example.test/ocsp";
        [, $leafPem] = self::generateSignedCertificate($caPem, $caKey, $leafExtensions);
        [$responderKey, $responderPem] = self::generateSignedCertificate(
            $caPem,
            $caKey,
            "basicConstraints=CA:FALSE\nkeyUsage=digitalSignature\nextendedKeyUsage=1.3.6.1.5.5.7.3.9",
            ['commonName' => 'OCSP Responder'],
            365,
        );

        $caData = CertificateData::fromPem($caPem);
        $leafData = CertificateData::fromPem($leafPem);
        $responderData = CertificateData::fromPem($responderPem);
        $message = new CertificateMessage([new CertificateEntry(X509::derFromPem($leafPem))]);

        $direct = self::createOcspResponse(
            $caKey,
            $caData,
            $leafData,
            0x80,
            'byKey',
            producedAt: $now - 60,
            thisUpdate: $now - 60,
            nextUpdate: $now + 3600,
        );
        $delegated = self::createOcspResponse(
            $responderKey,
            $caData,
            $leafData,
            0x80,
            'byName',
            $responderData,
            X509::derFromPem($responderPem),
            producedAt: $now - 60,
            thisUpdate: $now - 60,
            nextUpdate: $now + 3600,
        );
        $revoked = self::createOcspResponse(
            $caKey,
            $caData,
            $leafData,
            0xA1,
            'byKey',
            producedAt: $now - 60,
            thisUpdate: $now - 60,
            nextUpdate: $now + 3600,
        );

        $transport = new class ($direct) implements RevocationTransport {
            /** @var list<array{url: string, request: string}> */
            public array $ocspRequests = [];

            public int $fetchCalls = 0;

            public function __construct(public ?string $response)
            {
            }

            public function fetch(string $url): ?string
            {
                $this->fetchCalls++;

                return null;
            }

            public function fetchOcsp(string $url, string $requestDer): ?string
            {
                $this->ocspRequests[] = ['url' => $url, 'request' => $requestDer];

                return $this->response;
            }
        };

        $validator = CertificateValidator::fromPem($caPem, [], [], $transport, allowInsecureRevocationUrls: true);
        $validator->validate($message, 'localhost', $now);
        self::assertSame(0, $transport->fetchCalls);
        self::assertCount(1, $transport->ocspRequests);
        self::assertSame('http://ocsp.example.test/ocsp', $transport->ocspRequests[0]['url']);
        self::assertOcspRequest($transport->ocspRequests[0]['request'], $caData, $leafData);

        $transport->response = $delegated;
        $validator->validate($message, 'localhost', $now);
        self::assertSame(0, $transport->fetchCalls);
        self::assertCount(2, $transport->ocspRequests);
        self::assertSame('http://ocsp.example.test/ocsp', $transport->ocspRequests[1]['url']);
        self::assertOcspRequest($transport->ocspRequests[1]['request'], $caData, $leafData);

        $transport->response = $revoked;

        try {
            $validator->validate($message, 'localhost', $now);
            self::fail('Revoked OCSP response fetched over POST must be rejected');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        // The request builder produces a canonical DER OCSPRequest with a SHA-1 CertID.
        $built = OcspRequest::build($caData, $leafData);
        self::assertOcspRequest($built, $caData, $leafData);
        self::assertSame($built, $transport->ocspRequests[0]['request']);
    }

    #[Test]
    public function fetchesIssuerViaAiaFromCallableAndFileFetchers(): void
    {
        [$rootKey, $rootPem] = self::generateSelfSignedCa(
            "basicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign",
        );
        [$intermediateKey, $intermediatePem] = self::generateSignedCertificate(
            $rootPem,
            $rootKey,
            "basicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign",
            ['commonName' => 'AIA Intermediate CA'],
            365,
        );
        $leafExtensions = self::leafExtensions('DNS:aia.example.test')
            . "\nauthorityInfoAccess=caIssuers;URI:http://aia.example.test/intermediate.cer";
        [, $leafPem] = self::generateSignedCertificate($intermediatePem, $intermediateKey, $leafExtensions);
        $message = new CertificateMessage([new CertificateEntry(X509::derFromPem($leafPem))]);

        try {
            CertificateValidator::fromPem($rootPem)->validate($message, 'aia.example.test');
            self::fail('Missing intermediate without AIA fetcher must be rejected');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        $pkcs7Der = self::createPkcs7Der($intermediatePem, $intermediateKey, $rootPem);
        $variants = [
            'pem' => $intermediatePem,
            'der' => X509::derFromPem($intermediatePem),
            'pkcs7-der' => $pkcs7Der,
            'pkcs7-pem' => "-----BEGIN PKCS7-----\n"
                . \chunk_split(\base64_encode($pkcs7Der), 64, "\n")
                . "-----END PKCS7-----\n",
        ];

        foreach ($variants as $label => $payload) {
            $requested = [];
            $fetcher = static function (string $url) use (&$requested, $payload): ?string {
                $requested[] = $url;

                return $url === 'http://aia.example.test/intermediate.cer' ? $payload : null;
            };

            CertificateValidator::fromPem($rootPem, [], [], $fetcher, allowInsecureRevocationUrls: true)->validate($message, 'aia.example.test');
            self::assertSame(['http://aia.example.test/intermediate.cer'], $requested, $label);
        }

        // file:// AIA issuer through the default fetcher with explicit insecure opt-in.
        $intermediateFile = \tempnam(\sys_get_temp_dir(), 'quic-aia-');
        self::assertIsString($intermediateFile);
        self::assertNotFalse(\file_put_contents($intermediateFile, X509::derFromPem($intermediatePem)));

        try {
            $fileLeafExtensions = self::leafExtensions('DNS:file-aia.example.test')
                . "\nauthorityInfoAccess=caIssuers;URI:file://" . $intermediateFile;
            [, $fileLeafPem] = self::generateSignedCertificate($intermediatePem, $intermediateKey, $fileLeafExtensions);
            $fileMessage = new CertificateMessage([new CertificateEntry(X509::derFromPem($fileLeafPem))]);
            CertificateValidator::fromPem($rootPem, [], [], RevocationFetcher::insecureForTests(), allowInsecureRevocationUrls: true)
                ->validate($fileMessage, 'file-aia.example.test');
        } finally {
            @\unlink($intermediateFile);
        }

        // AIA data that does not contain the issuer must not loop or be trusted.
        $calls = 0;
        $selfFetcher = static function (string $url) use (&$calls, $leafPem): string {
            $calls++;

            return $leafPem;
        };

        try {
            CertificateValidator::fromPem($rootPem, [], [], $selfFetcher, allowInsecureRevocationUrls: true)->validate($message, 'aia.example.test');
            self::fail('Non-issuer AIA response must be rejected');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        self::assertSame(1, $calls);

        $aiaUris = [];

        for ($index = 1; $index <= 6; $index++) {
            $aiaUris[] = 'caIssuers;URI:http://aia.example.test/missing-' . $index . '.cer';
        }

        [, $boundedLeafPem] = self::generateSignedCertificate(
            $intermediatePem,
            $intermediateKey,
            self::leafExtensions('DNS:bounded-aia.example.test')
                . "\nauthorityInfoAccess=" . \implode(',', $aiaUris),
        );
        $boundedMessage = new CertificateMessage([new CertificateEntry(X509::derFromPem($boundedLeafPem))]);
        $boundedCalls = 0;
        $boundedFetcher = static function (string $url) use (&$boundedCalls, $leafPem): string {
            $boundedCalls++;

            return $leafPem;
        };

        try {
            CertificateValidator::fromPem($rootPem, [], [], $boundedFetcher, allowInsecureRevocationUrls: true)
                ->validate($boundedMessage, 'bounded-aia.example.test');
            self::fail('AIA fetch bound must reject chain without issuer');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        self::assertSame(5, $boundedCalls);

        $ocspFile = \tempnam(\sys_get_temp_dir(), 'quic-ocsp-file-');
        self::assertIsString($ocspFile);
        self::assertNotFalse(\file_put_contents($ocspFile, 'ocsp-file-response'));

        try {
            self::assertSame(
                'ocsp-file-response',
                RevocationFetcher::insecureForTests()->fetchOcsp('file://' . $ocspFile, "\x30\x00"),
            );
        } finally {
            @\unlink($ocspFile);
        }
    }

    #[Test]
    public function cachesRevocationAndAiaResponsesWithTtlAndIgnoresCorruptCache(): void
    {
        $now = \time() + 5;
        [$caKey, $caPem] = self::generateSelfSignedCa(
            "basicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign",
        );
        $leafExtensions = self::leafExtensions('DNS:localhost')
            . "\ncrlDistributionPoints=URI:http://crl.example.test/ca.crl"
            . "\nauthorityInfoAccess=OCSP;URI:http://ocsp.example.test/";
        [, $leafPem] = self::generateSignedCertificate($caPem, $caKey, $leafExtensions);
        $caData = CertificateData::fromPem($caPem);
        $leafData = CertificateData::fromPem($leafPem);
        $message = new CertificateMessage([new CertificateEntry(X509::derFromPem($leafPem))]);

        $base = self::createCrl($caKey, $caData, [], $now - 60, $now + 3600, 10);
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

        $clockNow = \time();
        $clock = static function () use (&$clockNow): int {
            return $clockNow;
        };
        $cache = new ArrayRevocationCache($clock);
        $counts = ['crl' => 0, 'ocsp' => 0];
        $fetcher = static function (string $url) use (&$counts, $base, $goodOcsp): ?string {
            if ($url === 'http://crl.example.test/ca.crl') {
                $counts['crl']++;

                return $base;
            }

            if (\str_starts_with($url, 'http://ocsp.example.test/')) {
                $counts['ocsp']++;

                return $goodOcsp;
            }

            return null;
        };

        CertificateValidator::fromPem($caPem, [], [], $fetcher, false, $cache, allowInsecureRevocationUrls: true)
            ->validate($message, 'localhost');
        self::assertSame(['crl' => 1, 'ocsp' => 1], $counts);

        CertificateValidator::fromPem($caPem, [], [], $fetcher, false, $cache, allowInsecureRevocationUrls: true)
            ->validate($message, 'localhost');
        self::assertSame(['crl' => 1, 'ocsp' => 1], $counts);

        $clockNow += 100000;
        CertificateValidator::fromPem($caPem, [], [], $fetcher, false, $cache, allowInsecureRevocationUrls: true)
            ->validate($message, 'localhost');
        self::assertSame(['crl' => 2, 'ocsp' => 2], $counts);

        // A cache returning corrupt payloads is ignored and values are refetched.
        $corruptCache = new class () implements RevocationCache {
            public int $puts = 0;

            public function get(string $key): string
            {
                return "\x00corrupt-cache-value";
            }

            public function put(string $key, string $value, int $ttl): void
            {
                $this->puts++;
            }
        };
        $freshCounts = ['crl' => 0, 'ocsp' => 0];
        $freshFetcher = static function (string $url) use (&$freshCounts, $base, $goodOcsp): ?string {
            if ($url === 'http://crl.example.test/ca.crl') {
                $freshCounts['crl']++;

                return $base;
            }

            if (\str_starts_with($url, 'http://ocsp.example.test/')) {
                $freshCounts['ocsp']++;

                return $goodOcsp;
            }

            return null;
        };
        CertificateValidator::fromPem($caPem, [], [], $freshFetcher, false, $corruptCache, allowInsecureRevocationUrls: true)
            ->validate($message, 'localhost');
        self::assertSame(['crl' => 1, 'ocsp' => 1], $freshCounts);
        self::assertGreaterThanOrEqual(2, $corruptCache->puts);

        // AIA issuer fetches are cached as well.
        [$rootKey, $rootPem] = self::generateSelfSignedCa(
            "basicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign",
        );
        [$intermediateKey, $intermediatePem] = self::generateSignedCertificate(
            $rootPem,
            $rootKey,
            "basicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign",
            ['commonName' => 'Cached AIA Intermediate'],
            365,
        );
        [, $aiaLeafPem] = self::generateSignedCertificate(
            $intermediatePem,
            $intermediateKey,
            self::leafExtensions('DNS:cached-aia.example.test')
                . "\nauthorityInfoAccess=caIssuers;URI:http://aia.example.test/cached.cer",
        );
        $aiaMessage = new CertificateMessage([new CertificateEntry(X509::derFromPem($aiaLeafPem))]);
        $aiaClock = \time();
        $aiaCache = new ArrayRevocationCache(static function () use (&$aiaClock): int {
            return $aiaClock;
        });
        $aiaCalls = 0;
        $aiaFetcher = static function (string $url) use (&$aiaCalls, $intermediatePem): ?string {
            if ($url !== 'http://aia.example.test/cached.cer') {
                return null;
            }

            $aiaCalls++;

            return $intermediatePem;
        };
        CertificateValidator::fromPem($rootPem, [], [], $aiaFetcher, false, $aiaCache, allowInsecureRevocationUrls: true)
            ->validate($aiaMessage, 'cached-aia.example.test');
        self::assertSame(1, $aiaCalls);

        CertificateValidator::fromPem($rootPem, [], [], $aiaFetcher, false, $aiaCache, allowInsecureRevocationUrls: true)
            ->validate($aiaMessage, 'cached-aia.example.test');
        self::assertSame(1, $aiaCalls);

        $aiaClock += 10000;
        CertificateValidator::fromPem($rootPem, [], [], $aiaFetcher, false, $aiaCache, allowInsecureRevocationUrls: true)
            ->validate($aiaMessage, 'cached-aia.example.test');
        self::assertSame(2, $aiaCalls);
    }

    #[Test]
    public function persistsRevocationCacheInFilesWithAtomicWritesAndCleanup(): void
    {
        $base = \sys_get_temp_dir() . '/renesans-quic-cache-' . \bin2hex(\random_bytes(6));
        $directory = $base . '/nested/cache';
        $clockNow = 1000000;
        $clock = static function () use (&$clockNow): int {
            return $clockNow;
        };

        try {
            $cache = new FileRevocationCache($directory, 3600, $clock, 0);
            self::assertDirectoryExists($directory);
            $cache->put('key', "value\nwith\nlines", 60);
            self::assertSame("value\nwith\nlines", $cache->get('key'));
            $files = \glob($directory . '/*') ?: [];
            self::assertCount(1, $files);
            self::assertStringEndsWith('.cache', $files[0]);

            // Corrupt cache entries are ignored and removed.
            self::assertNotFalse(\file_put_contents($files[0], 'garbage'));
            self::assertNull($cache->get('key'));
            self::assertSame([], \glob($directory . '/*') ?: []);

            $cache->put('long', 'value', 100);
            $cache->put('short', 'value', 50);
            $clockNow += 60;
            self::assertNull($cache->get('short'));
            self::assertSame('value', $cache->get('long'));
            $clockNow += 200;
            $cache->cleanup();
            self::assertSame([], \glob($directory . '/*') ?: []);

            $clamped = new FileRevocationCache($directory, 10, $clock, 0);
            $clamped->put('clamped', 'value', 100);
            $clockNow += 11;
            self::assertNull($clamped->get('clamped'));
            self::assertSame([], \glob($directory . '/*.tmp') ?: []);
        } finally {
            self::removeDirectory($base);
        }
    }

    #[Test]
    public function persistsRevocationResponsesInFileCacheAcrossValidatorInstances(): void
    {
        $now = \time() + 5;
        [$caKey, $caPem] = self::generateSelfSignedCa(
            "basicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign",
        );
        $leafExtensions = self::leafExtensions('DNS:localhost')
            . "\ncrlDistributionPoints=URI:http://crl.example.test/file.crl"
            . "\nauthorityInfoAccess=OCSP;URI:http://ocsp.example.test/";
        [, $leafPem] = self::generateSignedCertificate($caPem, $caKey, $leafExtensions);
        $caData = CertificateData::fromPem($caPem);
        $leafData = CertificateData::fromPem($leafPem);
        $message = new CertificateMessage([new CertificateEntry(X509::derFromPem($leafPem))]);
        $base = self::createCrl($caKey, $caData, [], $now - 60, $now + 3600, 10);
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
        $directory = \sys_get_temp_dir() . '/renesans-quic-validator-cache-' . \bin2hex(\random_bytes(6));
        $counts = ['crl' => 0, 'ocsp' => 0];
        $fetcher = static function (string $url) use (&$counts, $base, $goodOcsp): ?string {
            if ($url === 'http://crl.example.test/file.crl') {
                $counts['crl']++;

                return $base;
            }

            if (\str_starts_with($url, 'http://ocsp.example.test/')) {
                $counts['ocsp']++;

                return $goodOcsp;
            }

            return null;
        };

        try {
            CertificateValidator::fromPem($caPem, [], [], $fetcher, false, new FileRevocationCache($directory), allowInsecureRevocationUrls: true)
                ->validate($message, 'localhost');
            self::assertSame(['crl' => 1, 'ocsp' => 1], $counts);

            CertificateValidator::fromPem($caPem, [], [], $fetcher, false, new FileRevocationCache($directory), allowInsecureRevocationUrls: true)
                ->validate($message, 'localhost');
            self::assertSame(['crl' => 1, 'ocsp' => 1], $counts);

            $files = \glob($directory . '/*.cache') ?: [];
            self::assertCount(2, $files);

            foreach ($files as $file) {
                self::assertNotFalse(\file_put_contents($file, 'corrupted'));
            }

            CertificateValidator::fromPem($caPem, [], [], $fetcher, false, new FileRevocationCache($directory), allowInsecureRevocationUrls: true)
                ->validate($message, 'localhost');
            self::assertSame(['crl' => 2, 'ocsp' => 2], $counts);
        } finally {
            self::removeDirectory($directory);
        }
    }

    #[Test]
    public function enforcesStrictRevocationPolicyFreshnessAndTamperChecks(): void
    {
        $now = \time() + 5;
        [$caKey, $caPem] = self::generateSelfSignedCa(
            "basicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign",
        );
        [, $leafPem] = self::generateSignedCertificate($caPem, $caKey, self::leafExtensions('DNS:localhost'));
        $caData = CertificateData::fromPem($caPem);
        $leafData = CertificateData::fromPem($leafPem);
        $message = new CertificateMessage([new CertificateEntry(X509::derFromPem($leafPem))]);
        $validOcsp = self::createOcspResponse(
            $caKey,
            $caData,
            $leafData,
            0x80,
            'byKey',
            producedAt: $now - 60,
            thisUpdate: $now - 60,
            nextUpdate: $now + 3600,
        );

        // Freshness: future thisUpdate, expired nextUpdate and tampered signatures.
        $futureCrl = self::createCrl($caKey, $caData, [], $now + 3600, $now + 7200, 10);

        try {
            CertificateValidator::fromPem($caPem, [$futureCrl])->validate($message, 'localhost');
            self::fail('CRL with future thisUpdate must be rejected');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        $expiredCrl = self::createCrl($caKey, $caData, [], $now - 7200, $now - 3600, 10);

        try {
            CertificateValidator::fromPem($caPem, [$expiredCrl])->validate($message, 'localhost');
            self::fail('Expired CRL must be rejected');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        $validCrl = self::createCrl($caKey, $caData, [], $now - 60, $now + 3600, 10);
        $tamperedCrl = $validCrl;
        $tamperedCrl[\strlen($tamperedCrl) - 40] = \chr(\ord($tamperedCrl[\strlen($tamperedCrl) - 40]) ^ 0x01);

        try {
            CertificateValidator::fromPem($caPem, [$tamperedCrl])->validate($message, 'localhost');
            self::fail('Tampered CRL signature must be rejected');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        $noNextUpdateOcsp = self::createOcspResponse(
            $caKey,
            $caData,
            $leafData,
            0x80,
            'byKey',
            producedAt: $now - 60,
            thisUpdate: $now - 60,
            nextUpdate: null,
        );
        CertificateValidator::fromPem($caPem)->validate($message, 'localhost', $now, 'server', $noNextUpdateOcsp);

        try {
            CertificateValidator::fromPem($caPem, [], [], null, true)
                ->validate($message, 'localhost', $now, 'server', $noNextUpdateOcsp);
            self::fail('OCSP response without nextUpdate must be rejected in strict mode');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        $expiredOcsp = self::createOcspResponse(
            $caKey,
            $caData,
            $leafData,
            0x80,
            'byKey',
            producedAt: $now - 7200,
            thisUpdate: $now - 7200,
            nextUpdate: $now - 3600,
        );

        try {
            CertificateValidator::fromPem($caPem)
                ->validate($message, 'localhost', $now, 'server', $expiredOcsp);
            self::fail('Expired OCSP response must be rejected');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        $futureOcsp = self::createOcspResponse(
            $caKey,
            $caData,
            $leafData,
            0x80,
            'byKey',
            producedAt: $now,
            thisUpdate: $now + 3600,
            nextUpdate: $now + 7200,
        );

        try {
            CertificateValidator::fromPem($caPem)
                ->validate($message, 'localhost', $now, 'server', $futureOcsp);
            self::fail('OCSP response with future thisUpdate must be rejected');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        $tamperedOcsp = $validOcsp;
        $tamperedOcsp[\strlen($tamperedOcsp) - 1] = \chr(\ord($tamperedOcsp[\strlen($tamperedOcsp) - 1]) ^ 0x01);

        try {
            CertificateValidator::fromPem($caPem)
                ->validate($message, 'localhost', $now, 'server', $tamperedOcsp);
            self::fail('Tampered OCSP response must be rejected');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        // Fetched CRLs always require nextUpdate and must be fresh.
        $noNextUpdateCrl = self::createCrl($caKey, $caData, [], $now - 60, null, 10);
        $cdpExtensions = self::leafExtensions('DNS:localhost')
            . "\ncrlDistributionPoints=URI:http://cdp.example.test/ca.crl";
        [, $cdpLeafPem] = self::generateSignedCertificate($caPem, $caKey, $cdpExtensions);
        $cdpMessage = new CertificateMessage([new CertificateEntry(X509::derFromPem($cdpLeafPem))]);
        $failingFetcher = static fn (string $url): ?string => null;

        try {
            CertificateValidator::fromPem($caPem, [], [], $failingFetcher, true, allowInsecureRevocationUrls: true)
                ->validate($cdpMessage, 'localhost');
            self::fail('Strict revocation must fail when CRL cannot be fetched');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        // Non-strict mode keeps legacy fallback behavior.
        CertificateValidator::fromPem($caPem, [], [], $failingFetcher, allowInsecureRevocationUrls: true)
            ->validate($cdpMessage, 'localhost');

        $noNextUpdateFetcher = static fn (string $url): ?string => $url === 'http://cdp.example.test/ca.crl'
            ? $noNextUpdateCrl
            : null;

        try {
            CertificateValidator::fromPem($caPem, [], [], $noNextUpdateFetcher, allowInsecureRevocationUrls: true)
                ->validate($cdpMessage, 'localhost');
            self::fail('Fetched CRL without nextUpdate must be rejected');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        // Strict check applies to OCSP-only certificates and cache-only misses.
        $ocspExtensions = self::leafExtensions('DNS:localhost')
            . "\nauthorityInfoAccess=OCSP;URI:http://ocsp.example.test/";
        [, $ocspLeafPem] = self::generateSignedCertificate($caPem, $caKey, $ocspExtensions);
        $ocspMessage = new CertificateMessage([new CertificateEntry(X509::derFromPem($ocspLeafPem))]);

        try {
            CertificateValidator::fromPem($caPem, [], [], $failingFetcher, true, allowInsecureRevocationUrls: true)
                ->validate($ocspMessage, 'localhost');
            self::fail('Strict revocation must fail when OCSP cannot be fetched');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        CertificateValidator::fromPem($caPem, [], [], $failingFetcher, allowInsecureRevocationUrls: true)
            ->validate($ocspMessage, 'localhost');
        $emptyCache = new ArrayRevocationCache();
        CertificateValidator::fromPem($caPem, [], [], null, false, $emptyCache)
            ->validate($ocspMessage, 'localhost');

        try {
            CertificateValidator::fromPem($caPem, [], [], null, true, $emptyCache)
                ->validate($ocspMessage, 'localhost');
            self::fail('Strict revocation must fail on an empty cache without fetcher');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        // A populated cache satisfies strict mode even without a network fetcher.
        $cdpCache = new ArrayRevocationCache();
        $cdpCache->put('crl:http://cdp.example.test/ca.crl', $validCrl, 3600);
        CertificateValidator::fromPem($caPem, [], [], null, true, $cdpCache, allowInsecureRevocationUrls: true)
            ->validate($cdpMessage, 'localhost');
    }

    private static function assertOcspRequest(string $der, CertificateData $issuer, CertificateData $leaf): void
    {
        $offset = 0;
        $root = Der::read($der, $offset);
        self::assertSame(0x30, $root['tag']);
        self::assertSame(\strlen($der), $offset);
        $outer = Der::children($root['value']);
        self::assertCount(1, $outer);
        self::assertSame(0x30, $outer[0]['tag']);
        $tbsParts = Der::children($outer[0]['value']);
        self::assertNotEmpty($tbsParts);
        self::assertSame(0x30, $tbsParts[0]['tag']);
        $requests = Der::children($tbsParts[0]['value']);
        self::assertCount(1, $requests);
        self::assertSame(0x30, $requests[0]['tag']);
        $requestParts = Der::children($requests[0]['value']);
        self::assertNotEmpty($requestParts);
        self::assertSame(0x30, $requestParts[0]['tag']);
        $certId = Der::children($requestParts[0]['value']);
        self::assertCount(4, $certId);
        self::assertSame(0x30, $certId[0]['tag']);
        $algorithm = Der::children($certId[0]['value']);
        self::assertNotEmpty($algorithm);
        self::assertSame(0x06, $algorithm[0]['tag']);
        self::assertSame('2b0e03021a', Der::oidHex($algorithm[0]['value']));
        self::assertSame(0x04, $certId[1]['tag']);
        self::assertTrue(\hash_equals(\sha1($issuer->subjectDer, true), $certId[1]['value']));
        self::assertSame(0x04, $certId[2]['tag']);
        self::assertTrue(\hash_equals(\sha1($issuer->publicKeyBits, true), $certId[2]['value']));
        self::assertSame(0x02, $certId[3]['tag']);
        self::assertSame(self::normalizedSerial($leaf), Der::normalizeSerialHex($certId[3]['value']));
    }

    private static function createPkcs7Der(
        string $certificatePem,
        OpenSSLAsymmetricKey $privateKey,
        string $extraCertificatePem,
    ): string {
        $input = \tempnam(\sys_get_temp_dir(), 'quic-cms-in-');
        $output = \tempnam(\sys_get_temp_dir(), 'quic-cms-out-');
        $extra = \tempnam(\sys_get_temp_dir(), 'quic-cms-extra-');
        self::assertIsString($input);
        self::assertIsString($output);
        self::assertIsString($extra);
        self::assertNotFalse(\file_put_contents($input, 'aia-pkcs7-bundle'));
        self::assertNotFalse(\file_put_contents($extra, $extraCertificatePem));

        try {
            $signed = @\openssl_cms_sign(
                $input,
                $output,
                $certificatePem,
                $privateKey,
                [],
                0,
                \OPENSSL_ENCODING_DER,
                $extra,
            );
            self::assertTrue($signed);
            $der = \file_get_contents($output);
            self::assertIsString($der);
            self::assertNotSame('', $der);

            return $der;
        } finally {
            @\unlink($input);
            @\unlink($output);
            @\unlink($extra);
        }
    }

    private static function removeDirectory(string $directory): void
    {
        if (!\is_dir($directory)) {
            return;
        }

        $items = \scandir($directory);

        if (\is_array($items)) {
            foreach ($items as $item) {
                if ($item === '.' || $item === '..') {
                    continue;
                }

                $path = $directory . \DIRECTORY_SEPARATOR . $item;

                if (\is_dir($path)) {
                    self::removeDirectory($path);
                } else {
                    @\unlink($path);
                }
            }
        }

        @\rmdir($directory);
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
        ?int $producedAt = null,
        ?int $thisUpdate = null,
        ?int $nextUpdate = null,
    ): string {
        $now = \time();
        $producedAt ??= $now;
        $thisUpdate ??= $now;
        $idCertificate = $responderCertificate ?? $issuer;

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
