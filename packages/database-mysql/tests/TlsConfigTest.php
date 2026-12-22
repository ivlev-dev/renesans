<?php

declare(strict_types=1);

namespace Renesans\Database\Mysql\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Database\ConnectionOptions;
use Renesans\Database\Exception\ConnectionException;
use Renesans\Database\Mysql\Internal\TlsConfig;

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
        $config = TlsConfig::fromOptions(new ConnectionOptions('mysql'), 'db.internal');

        self::assertSame(TlsConfig::MODE_DISABLE, $config->mode);
        self::assertFalse($config->isEnabled());
        self::assertFalse($config->requiresEncryption());
        self::assertFalse($config->verifiesPeer());
        self::assertFalse($config->verifiesPeerName());
        self::assertSame('db.internal', $config->peerName);
    }

    #[Test]
    public function parsesAllSupportedModes(): void
    {
        $expected = [
            'disable' => [false, false, false, false],
            'allow' => [true, false, false, false],
            'prefer' => [true, false, false, false],
            'require' => [true, true, false, false],
            'verify-ca' => [true, true, true, false],
            'verify-full' => [true, true, true, true],
        ];

        foreach ($expected as $mode => [$enabled, $requires, $peer, $peerName]) {
            $config = TlsConfig::fromOptions(
                new ConnectionOptions('mysql', options: ['sslmode' => $mode]),
                'db.internal',
            );

            self::assertSame($mode, $config->mode);
            self::assertSame($enabled, $config->isEnabled(), $mode);
            self::assertSame($requires, $config->requiresEncryption(), $mode);
            self::assertSame($peer, $config->verifiesPeer(), $mode);
            self::assertSame($peerName, $config->verifiesPeerName(), $mode);
        }
    }

    #[Test]
    public function buildsVerifyFullContextOptionsWithClientCertificate(): void
    {
        $ca = $this->tempFile();
        $cert = $this->tempFile();
        $key = $this->tempFile();
        $config = TlsConfig::fromOptions(
            new ConnectionOptions('mysql', options: [
                'sslmode' => 'verify-full',
                'sslrootcert' => $ca,
                'sslcert' => $cert,
                'sslkey' => $key,
                'sslpassword' => 'secret',
            ]),
            'db.internal',
        );

        $options = $config->contextOptions();

        self::assertTrue($options['verify_peer']);
        self::assertTrue($options['verify_peer_name']);
        self::assertFalse($options['allow_self_signed']);
        self::assertSame('db.internal', $options['peer_name']);
        self::assertTrue($options['SNI_enabled']);
        self::assertSame($ca, $options['cafile']);
        self::assertSame($cert, $options['local_cert']);
        self::assertSame($key, $options['local_pk']);
        self::assertSame('secret', $options['passphrase']);
    }

    #[Test]
    public function verifyCaChecksChainWithoutHostname(): void
    {
        $config = TlsConfig::fromOptions(
            new ConnectionOptions('mysql', options: ['sslmode' => 'verify-ca']),
            'db.internal',
        );

        $options = $config->contextOptions();

        self::assertTrue($options['verify_peer']);
        self::assertFalse($options['verify_peer_name']);
    }

    #[Test]
    public function requireEncryptsWithoutVerification(): void
    {
        $config = TlsConfig::fromOptions(
            new ConnectionOptions('mysql', options: ['sslmode' => 'require']),
            'db.internal',
        );

        $options = $config->contextOptions();

        self::assertFalse($options['verify_peer']);
        self::assertFalse($options['verify_peer_name']);
    }

    #[Test]
    public function supportsMysqlAliasesAndPeerNameOverride(): void
    {
        $ca = $this->tempFile();
        $cert = $this->tempFile();
        $key = $this->tempFile();
        $config = TlsConfig::fromOptions(
            new ConnectionOptions('mysql', options: [
                'sslmode' => 'verify-full',
                'ssl-ca' => $ca,
                'ssl-cert' => $cert,
                'ssl-key' => $key,
                'ssl_peer_name' => 'replica.internal',
            ]),
            'db.internal',
        );

        self::assertSame('replica.internal', $config->peerName);
        $options = $config->contextOptions();
        self::assertSame($ca, $options['cafile']);
        self::assertSame($cert, $options['local_cert']);
        self::assertSame($key, $options['local_pk']);
    }

    #[Test]
    public function usesModernTlsCryptoMethods(): void
    {
        $config = TlsConfig::fromOptions(new ConnectionOptions('mysql'), 'localhost');

        self::assertSame(
            \STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | \STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
            $config->cryptoMethod(),
        );
    }

    #[Test]
    public function rejectsUnsupportedMode(): void
    {
        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('Unsupported MySQL SSL mode');

        TlsConfig::fromOptions(
            new ConnectionOptions('mysql', options: ['sslmode' => 'sometimes']),
            'localhost',
        );
    }

    #[Test]
    public function rejectsNonStringMode(): void
    {
        $this->expectException(ConnectionException::class);

        TlsConfig::fromOptions(
            new ConnectionOptions('mysql', options: ['sslmode' => true]),
            'localhost',
        );
    }

    #[Test]
    public function rejectsMissingCertificateFiles(): void
    {
        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('root certificate');

        TlsConfig::fromOptions(
            new ConnectionOptions('mysql', options: [
                'sslmode' => 'verify-ca',
                'ssl_ca' => '/nonexistent/ca.pem',
            ]),
            'localhost',
        );
    }

    #[Test]
    public function rejectsKeyWithoutCertificate(): void
    {
        $key = $this->tempFile();

        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('sslkey requires sslcert');

        TlsConfig::fromOptions(
            new ConnectionOptions('mysql', options: [
                'sslmode' => 'verify-full',
                'sslkey' => $key,
            ]),
            'localhost',
        );
    }

    #[Test]
    public function rejectsEmptyPeerNameOverride(): void
    {
        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('ssl_peer_name');

        TlsConfig::fromOptions(
            new ConnectionOptions('mysql', options: ['ssl_peer_name' => '']),
            'localhost',
        );
    }

    #[Test]
    public function enablesVerifiedTlsByDefaultForRemoteHosts(): void
    {
        $config = TlsConfig::fromOptions(
            new ConnectionOptions('mysql', host: 'db.internal'),
            'db.internal',
        );

        self::assertSame(TlsConfig::MODE_VERIFY_FULL, $config->mode);
        self::assertTrue($config->isEnabled());
        self::assertTrue($config->requiresEncryption());
        self::assertTrue($config->verifiesPeer());
        self::assertTrue($config->verifiesPeerName());

        $options = $config->contextOptions();
        self::assertTrue($options['verify_peer']);
        self::assertTrue($options['verify_peer_name']);
        self::assertFalse($options['allow_self_signed']);
        self::assertSame('db.internal', $options['peer_name']);
    }

    #[Test]
    public function allowsPlaintextByDefaultOnlyForLoopbackHosts(): void
    {
        foreach (['localhost', '127.0.0.1', '127.0.0.42', '::1', '[::1]'] as $host) {
            $config = TlsConfig::fromOptions(
                new ConnectionOptions('mysql', host: $host),
                $host,
            );

            self::assertSame(TlsConfig::MODE_DISABLE, $config->mode, $host);
            self::assertFalse($config->isEnabled(), $host);
        }
    }

    #[Test]
    public function allowsExplicitInsecureOptOutForDevelopment(): void
    {
        $config = TlsConfig::fromOptions(
            new ConnectionOptions('mysql', host: 'db.internal', options: ['allowInsecure' => true]),
            'db.internal',
        );

        self::assertSame(TlsConfig::MODE_DISABLE, $config->mode);
        self::assertFalse($config->isEnabled());

        $snake = TlsConfig::fromOptions(
            new ConnectionOptions('mysql', host: 'db.internal', options: ['allow_insecure' => 'true']),
            'db.internal',
        );
        self::assertSame(TlsConfig::MODE_DISABLE, $snake->mode);

        $explicit = TlsConfig::fromOptions(
            new ConnectionOptions('mysql', host: 'db.internal', options: ['sslmode' => 'disable']),
            'db.internal',
        );
        self::assertSame(TlsConfig::MODE_DISABLE, $explicit->mode);
    }

    #[Test]
    public function rejectsInvalidOrConflictingAllowInsecureOptions(): void
    {
        $cases = [
            new ConnectionOptions('mysql', host: 'db.internal', options: ['allowInsecure' => 'sometimes']),
            new ConnectionOptions('mysql', host: 'db.internal', options: ['allow_insecure' => true, 'allowInsecure' => false]),
        ];

        foreach ($cases as $options) {
            try {
                TlsConfig::fromOptions($options, 'db.internal');
                self::fail('Expected ConnectionException');
            } catch (ConnectionException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    private function tempFile(): string
    {
        $path = \tempnam(\sys_get_temp_dir(), 'renesans-mysql-tls-');

        if ($path === false) {
            self::fail('Unable to create temporary file');
        }

        \file_put_contents($path, 'test');
        $this->tempFiles[] = $path;

        return $path;
    }
}
