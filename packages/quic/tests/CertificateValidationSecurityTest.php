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
use Renesans\Quic\Tls\Internal\FetchUrlPolicy;
use Renesans\Quic\Tls\Internal\RevocationFetcher;
use Renesans\Quic\Tls\X509;

final class CertificateValidationSecurityTest extends TestCase
{
    #[Test]
    public function revocationFetcherBlocksFileHttpPrivateAddressesAndPrivateDns(): void
    {
        $fetcher = new RevocationFetcher();

        foreach ([
            'file:///etc/passwd',
            'http://example.test/ca.crl',
            'http://127.0.0.1/ca.crl',
            'https://127.0.0.1/ca.crl',
            'https://10.0.0.1/ca.crl',
            'https://172.16.0.1/ca.crl',
            'https://192.168.1.1/ca.crl',
            'https://169.254.169.254/latest/meta-data/',
            'https://[::1]/ca.crl',
            'https://[::ffff:127.0.0.1]/ca.crl',
            'https://[fc00::1]/ca.crl',
            'https://[fe80::1]/ca.crl',
            'https://2130706433/ca.crl',
            'https://0177.0.0.1/ca.crl',
            'https://0x7f000001/ca.crl',
            'https://user:pass@example.test/ca.crl',
            'ftp://example.test/ca.crl',
        ] as $url) {
            self::assertNull($fetcher->fetch($url), 'Must reject URL: ' . $url);
            self::assertNull($fetcher->fetchOcsp($url, "\x30\x00"), 'Must reject OCSP URL: ' . $url);
        }

        $privateDns = new RevocationFetcher(
            resolver: static fn (string $host): array => $host === 'internal.example.test'
                ? ['10.0.0.5']
                : ['93.184.216.34', '127.0.0.1'],
        );
        self::assertNull($privateDns->fetch('https://internal.example.test/ca.crl'));
        self::assertNull($privateDns->fetch('https://mixed.example.test/ca.crl'));

        self::assertNull(FetchUrlPolicy::validateNetworkTarget(
            'https://internal.example.test/ca.crl',
            false,
            false,
            static fn (string $host): array => ['169.254.169.254'],
        ));
        self::assertNotNull(FetchUrlPolicy::validateNetworkTarget(
            'https://public.example.test/ca.crl',
            false,
            false,
            static fn (string $host): array => ['93.184.216.34'],
        ));

        // Explicit local opt-in keeps tests/development working.
        $file = \tempnam(\sys_get_temp_dir(), 'quic-revocation-');
        self::assertIsString($file);
        self::assertNotFalse(\file_put_contents($file, 'crl-data'));

        try {
            self::assertNull((new RevocationFetcher())->fetch('file://' . $file));
            self::assertSame(
                'crl-data',
                (new RevocationFetcher(allowInsecureSchemes: true))->fetch('file://' . $file),
            );
            self::assertSame(
                'crl-data',
                RevocationFetcher::insecureForTests()->fetchOcsp('file://' . $file, "\x30\x00"),
            );
        } finally {
            @\unlink($file);
        }
    }

    #[Test]
    public function revocationFetcherRejectsRedirectsByDefaultAndBlocksRedirectToFile(): void
    {
        if (!\function_exists('pcntl_fork')) {
            self::markTestSkipped('pcntl extension is required to run the local redirect test');
        }

        [$pid, $port] = $this->startLocalHttpServer(
            "HTTP/1.1 302 Found\r\nLocation: http://169.254.169.254/latest/meta-data/\r\nContent-Length: 0\r\nConnection: close\r\n\r\n",
        );
        [$pid2, $port2] = $this->startLocalHttpServer(
            "HTTP/1.1 302 Found\r\nLocation: file:///etc/passwd\r\nContent-Length: 0\r\nConnection: close\r\n\r\n",
        );
        [$pid3, $port3] = $this->startLocalHttpServer(
            "HTTP/1.1 302 Found\r\nLocation: ftp://example.test/evil\r\nContent-Length: 0\r\nConnection: close\r\n\r\n",
        );

        try {
            $noRedirect = new RevocationFetcher(
                allowInsecureSchemes: true,
                allowPrivateNetworks: true,
            );
            self::assertNull($noRedirect->fetch('http://127.0.0.1:' . $port . '/crl'));

            $fileRedirect = new RevocationFetcher(
                allowInsecureSchemes: true,
                allowPrivateNetworks: true,
                maxRedirects: 2,
            );
            self::assertNull($fileRedirect->fetch('http://127.0.0.1:' . $port2 . '/crl'));

            $badSchemeRedirect = new RevocationFetcher(
                allowInsecureSchemes: true,
                allowPrivateNetworks: true,
                maxRedirects: 2,
            );
            self::assertNull($badSchemeRedirect->fetch('http://127.0.0.1:' . $port3 . '/crl'));
        } finally {
            $this->reapChild($pid);
            $this->reapChild($pid2);
            $this->reapChild($pid3);
        }
    }

    #[Test]
    public function revocationFetcherEnforcesRequestRateLimit(): void
    {
        if (!\function_exists('pcntl_fork')) {
            self::markTestSkipped('pcntl extension is required to run the local rate-limit test');
        }

        $now = 5_000.0;
        $clock = static function () use (&$now): float {
            return $now;
        };
        [$pid, $port] = $this->startLocalHttpServer(
            "HTTP/1.1 302 Found\r\nLocation: http://127.0.0.1:{PORT}/second\r\nContent-Length: 0\r\nConnection: close\r\n\r\n",
            serveSecondRequest: true,
        );

        try {
            $fetcher = new RevocationFetcher(
                allowInsecureSchemes: true,
                allowPrivateNetworks: true,
                maxRedirects: 2,
                maxRequestsPerMinute: 1,
                clock: $clock,
            );

            // First request consumes the single allowed slot; the redirect hop is rate limited.
            self::assertNull($fetcher->fetch('http://127.0.0.1:' . $port . '/first'));
        } finally {
            $this->reapChild($pid);
        }
    }

    #[Test]
    public function certificateValidatorSkipsDisallowedUrlsAndDoesNotFetchBeforeHostnameValidation(): void
    {
        [$caKey, $caPem] = self::generateSelfSigned(
            ['commonName' => 'Test CA'],
            "basicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign",
        );
        [, $leafPem] = self::generateSigned(
            $caPem,
            $caKey,
            ['commonName' => 'ignored'],
            "basicConstraints=CA:FALSE\nkeyUsage=digitalSignature\nextendedKeyUsage=serverAuth\n"
            . "subjectAltName=DNS:localhost\ncrlDistributionPoints=URI:http://crl.example.test/ca.crl\n"
            . 'authorityInfoAccess=OCSP;URI:http://ocsp.example.test/',
        );
        $message = new CertificateMessage([new CertificateEntry(X509::derFromPem($leafPem))]);

        $requested = [];
        $fetcher = static function (string $url) use (&$requested): ?string {
            $requested[] = $url;

            return null;
        };
        CertificateValidator::fromPem($caPem, [], [], $fetcher)->validate($message, 'localhost');
        self::assertSame([], $requested, 'http URLs must not be fetched by default');

        $requested = [];
        CertificateValidator::fromPem(
            $caPem,
            [],
            [],
            $fetcher,
            allowInsecureRevocationUrls: true,
        )->validate($message, 'localhost');
        self::assertNotEmpty($requested);

        $requested = [];
        try {
            CertificateValidator::fromPem(
                $caPem,
                [],
                [],
                $fetcher,
                allowInsecureRevocationUrls: true,
            )->validate($message, 'wrong.example.test');
            self::fail('Hostname mismatch must be rejected');
        } catch (QuicException) {
            self::assertSame([], $requested, 'No URL from the certificate may be fetched before hostname validation');
        }
    }

    #[Test]
    public function rejectsCommonNameOnlyCertificatesUnlessLegacyFallbackIsEnabled(): void
    {
        [$key, $pem] = self::generateSelfSigned(['commonName' => 'localhost'], null);
        $message = new CertificateMessage([new CertificateEntry(X509::derFromPem($pem))]);

        try {
            CertificateValidator::fromPem($pem)->validate($message, 'localhost');
            self::fail('CN-only certificate must be rejected by default');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        CertificateValidator::fromPem($pem, allowCommonNameFallback: true)
            ->validate($message, 'localhost');

        $this->addToAssertionCount(1);
    }

    #[Test]
    public function rejectsUnknownCriticalCertificateExtension(): void
    {
        [, $pem] = self::generateSelfSigned(
            ['commonName' => 'ignored'],
            "basicConstraints=CA:FALSE\nkeyUsage=digitalSignature\nextendedKeyUsage=serverAuth\n"
            . "subjectAltName=DNS:localhost\n1.2.3.4=critical,ASN1:UTF8String:critical-payload",
        );
        self::assertNotSame('', $pem);
        $message = new CertificateMessage([new CertificateEntry(X509::derFromPem($pem))]);

        try {
            CertificateValidator::fromPem($pem)->validate($message, 'localhost');
            self::fail('Unknown critical extension must be rejected');
        } catch (QuicException $exception) {
            self::assertStringContainsString('critical', \strtolower($exception->getMessage()));
        }
    }

    #[Test]
    public function rejectsIntermediateCertificateRevokedByRootCrl(): void
    {
        $now = \time() + 5;
        [$rootKey, $rootPem] = self::generateSelfSigned(
            ['commonName' => 'Root CA'],
            "basicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign",
        );
        [$intermediateKey, $intermediatePem] = self::generateSigned(
            $rootPem,
            $rootKey,
            ['commonName' => 'Intermediate CA'],
            "basicConstraints=critical,CA:TRUE\nkeyUsage=critical,keyCertSign,cRLSign",
            10,
        );
        [, $leafPem] = self::generateSigned(
            $intermediatePem,
            $intermediateKey,
            ['commonName' => 'ignored'],
            "basicConstraints=CA:FALSE\nkeyUsage=digitalSignature\nextendedKeyUsage=serverAuth\nsubjectAltName=DNS:leaf.example.test",
            2,
        );

        $message = new CertificateMessage([
            new CertificateEntry(X509::derFromPem($leafPem)),
            new CertificateEntry(X509::derFromPem($intermediatePem)),
        ]);
        CertificateValidator::fromPem($rootPem)->validate($message, 'leaf.example.test');

        $rootData = CertificateData::fromPem($rootPem);
        $intermediateData = CertificateData::fromPem($intermediatePem);
        $serial = (string) ($intermediateData->parsed['serialNumberHex'] ?? '');
        $crl = self::createCrl(
            $rootKey,
            $rootData,
            [$serial],
            $now - 60,
            $now + 3600,
            1,
        );

        try {
            CertificateValidator::fromPem($rootPem, [$crl])->validate($message, 'leaf.example.test');
            self::fail('Revoked intermediate CA must be rejected');
        } catch (QuicException $exception) {
            self::assertStringContainsString('revoked', \strtolower($exception->getMessage()));
        }
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function startLocalHttpServer(string $response, bool $serveSecondRequest = false): array
    {
        $listener = @\stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);

        if ($listener === false) {
            self::fail('Failed to bind local HTTP test server: ' . $errstr);
        }

        $name = \stream_socket_get_name($listener, false);
        self::assertIsString($name);
        $port = (int) \substr($name, (int) \strrpos($name, ':') + 1);

        $pid = \pcntl_fork();
        self::assertNotSame(-1, $pid);

        if ($pid === 0) {
            $connection = @\stream_socket_accept($listener, 2.0);
            $response = \str_replace('{PORT}', (string) $port, $response);

            if ($connection !== false) {
                \fread($connection, 8192);
                \fwrite($connection, $response);
                \fclose($connection);
            }

            if ($serveSecondRequest && $connection !== false) {
                $second = @\stream_socket_accept($listener, 0.2);

                if ($second !== false) {
                    \fwrite(
                        $second,
                        "HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: close\r\n\r\nok",
                    );
                    \fclose($second);
                }
            }

            \fclose($listener);
            exit(0);
        }

        \fclose($listener);

        return [$pid, $port];
    }

    private function reapChild(int $pid): void
    {
        $deadline = \hrtime(true) + 2_000_000_000;

        while (\hrtime(true) < $deadline) {
            $result = \pcntl_waitpid($pid, $status, \WNOHANG);

            if ($result !== 0) {
                return;
            }

            \usleep(10_000);
        }

        if (\function_exists('posix_kill')) {
            @\posix_kill($pid, \defined('SIGKILL') ? \SIGKILL : 9);
        }

        \pcntl_waitpid($pid, $status);
    }

    /**
     * @param array<string, string> $dn
     * @return array{0: OpenSSLAsymmetricKey, 1: string}
     */
    private static function generateSelfSigned(array $dn, ?string $extensions): array
    {
        $key = self::newEcKey();

        if ($extensions === null) {
            $csr = @\openssl_csr_new($dn, $key, ['digest_alg' => 'sha256']);
            self::assertInstanceOf(\OpenSSLCertificateSigningRequest::class, $csr);
            $certificate = @\openssl_csr_sign($csr, null, $key, 365, ['digest_alg' => 'sha256'], 1);
        } else {
            $config = self::writeOpenSslConfig($extensions);
            $csr = @\openssl_csr_new(
                $dn,
                $key,
                ['digest_alg' => 'sha256', 'config' => $config, 'req_extensions' => 'ext'],
            );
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
    private static function generateSigned(
        string $caPem,
        OpenSSLAsymmetricKey $caKey,
        array $dn,
        string $extensions,
        int $serial = 2,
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
                365,
                ['digest_alg' => 'sha256', 'config' => $config, 'x509_extensions' => 'ext'],
                $serial,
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

    /**
     * @param list<string> $revokedSerialsHex
     */
    private static function createCrl(
        OpenSSLAsymmetricKey $signerKey,
        CertificateData $issuer,
        array $revokedSerialsHex,
        int $thisUpdate,
        int $nextUpdate,
        int $crlNumber,
    ): string {
        $algorithm = self::der(0x30, self::der(0x06, (string) \hex2bin('2a8648ce3d040302')));
        $tbsContent = self::derInt(1)
            . $algorithm
            . $issuer->subjectDer
            . self::generalizedTime($thisUpdate)
            . self::generalizedTime($nextUpdate);

        if ($revokedSerialsHex !== []) {
            $revoked = '';

            foreach ($revokedSerialsHex as $serialHex) {
                $hex = \strlen($serialHex) % 2 === 0 ? $serialHex : '0' . $serialHex;
                $serialBytes = \hex2bin($hex);
                self::assertIsString($serialBytes);
                $serialBytes = \ltrim($serialBytes, "\x00");

                if ($serialBytes === '') {
                    $serialBytes = "\x00";
                }

                if ((\ord($serialBytes[0]) & 0x80) !== 0) {
                    $serialBytes = "\x00" . $serialBytes;
                }

                $revoked .= self::der(0x30, self::der(0x02, $serialBytes) . self::generalizedTime($thisUpdate));
            }

            $tbsContent .= self::der(0x30, $revoked);
        }

        $crlNumberExtension = self::der(
            0x30,
            self::der(0x06, (string) \hex2bin('551d14')) . self::der(0x04, self::derInt($crlNumber)),
        );
        $tbsContent .= self::der(0xA0, self::der(0x30, $crlNumberExtension));
        $tbs = self::der(0x30, $tbsContent);
        $signature = '';
        self::assertTrue(\openssl_sign($tbs, $signature, $signerKey, 'sha256'));
        $crlDer = self::der(0x30, $tbs . $algorithm . self::der(0x03, "\x00" . $signature));

        return "-----BEGIN X509 CRL-----\n"
            . \chunk_split(\base64_encode($crlDer), 64, "\n")
            . "-----END X509 CRL-----\n";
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
        $date = \gmdate('YmdHis', $timestamp) . 'Z';
        $value = \chr(0x18) . \chr(\strlen($date) & 0xFF) . $date;

        return $value;
    }
}
