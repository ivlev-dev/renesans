<?php

declare(strict_types=1);

namespace Renesans\MongoDb\Tests\Internal;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\MongoDb\Exception\ConnectionException;
use Renesans\MongoDb\Internal\TlsConfig;
use Renesans\MongoDb\MongoClientOptions;

final class TlsConfigTest extends TestCase
{
    /** @var list<string> */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            @\unlink($file);
        }

        $this->tempFiles = [];
    }

    #[Test]
    public function disablesTlsByDefault(): void
    {
        $config = TlsConfig::fromOptions(new MongoClientOptions());

        self::assertFalse($config->isEnabled());
        self::assertSame([], $config->contextOptions());
        self::assertSame(
            \STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | \STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
            $config->cryptoMethod(),
        );
    }

    #[Test]
    public function enablesVerifiedTlsByDefaultForRemoteHosts(): void
    {
        $config = TlsConfig::fromOptions(new MongoClientOptions(host: 'mongo.internal'));
        $context = $config->contextOptions();

        self::assertTrue($config->isEnabled());
        self::assertTrue($context['verify_peer']);
        self::assertTrue($context['verify_peer_name']);
        self::assertFalse($context['allow_self_signed']);
        self::assertTrue($context['SNI_enabled']);
        self::assertSame('mongo.internal', $context['peer_name']);
    }

    #[Test]
    public function buildsSecureContextWithVerificationByDefault(): void
    {
        $ca = $this->tempFile();
        $certKey = $this->tempFile();
        $options = new MongoClientOptions(
            host: 'mongo.internal',
            tls: true,
            tlsCaFile: $ca,
            tlsCertificateKeyFile: $certKey,
            tlsCertificateKeyFilePassword: 'secret',
        );
        $context = TlsConfig::fromOptions($options)->contextOptions();

        self::assertTrue($context['verify_peer']);
        self::assertTrue($context['verify_peer_name']);
        self::assertFalse($context['allow_self_signed']);
        self::assertTrue($context['SNI_enabled']);
        self::assertSame('mongo.internal', $context['peer_name']);
        self::assertSame($ca, $context['cafile']);
        self::assertSame($certKey, $context['local_cert']);
        self::assertSame('secret', $context['passphrase']);
    }

    #[Test]
    public function allowInvalidCertificatesDisablesPeerVerificationOnly(): void
    {
        $context = TlsConfig::fromOptions(new MongoClientOptions(
            tls: true,
            tlsAllowInvalidCertificates: true,
        ))->contextOptions();

        self::assertFalse($context['verify_peer']);
        self::assertTrue($context['verify_peer_name']);
    }

    #[Test]
    public function tlsInsecureDisablesPeerAndHostnameVerification(): void
    {
        $context = TlsConfig::fromOptions(new MongoClientOptions(
            tls: true,
            tlsInsecure: true,
        ))->contextOptions();

        self::assertFalse($context['verify_peer']);
        self::assertFalse($context['verify_peer_name']);
    }

    #[Test]
    public function stripsIpv6BracketsForPeerName(): void
    {
        $context = TlsConfig::fromOptions(new MongoClientOptions(host: '[::1]', tls: true))->contextOptions();

        self::assertSame('::1', $context['peer_name']);
    }

    #[Test]
    public function rejectsUnreadableFiles(): void
    {
        $cases = [
            new MongoClientOptions(tls: true, tlsCaFile: '/definitely/missing/ca.pem'),
            new MongoClientOptions(tls: true, tlsCertificateKeyFile: '/definitely/missing/client.pem'),
        ];

        foreach ($cases as $options) {
            try {
                TlsConfig::fromOptions($options);
                self::fail('Expected ConnectionException for missing TLS file');
            } catch (ConnectionException $error) {
                self::assertStringContainsString('is not readable', $error->getMessage());
            }
        }
    }

    #[Test]
    public function rejectsPasswordWithoutCertificateKeyFile(): void
    {
        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('tlsCertificateKeyFilePassword requires tlsCertificateKeyFile');

        TlsConfig::fromOptions(new MongoClientOptions(
            tls: true,
            tlsCertificateKeyFilePassword: 'secret',
        ));
    }

    private function tempFile(): string
    {
        $path = \tempnam(\sys_get_temp_dir(), 'renesans-mongo-tls-');

        if ($path === false) {
            self::fail('Unable to create temporary file');
        }

        \file_put_contents($path, 'test');
        $this->tempFiles[] = $path;

        return $path;
    }
}
