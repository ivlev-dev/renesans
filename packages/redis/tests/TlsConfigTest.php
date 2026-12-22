<?php

declare(strict_types=1);

namespace Renesans\Redis\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Redis\Exception\ConnectionException;
use Renesans\Redis\Internal\TlsConfig;
use Renesans\Redis\RedisOptions;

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
        $config = TlsConfig::fromOptions(new RedisOptions());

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
        $config = TlsConfig::fromOptions(new RedisOptions(host: 'redis.internal'));
        $context = $config->contextOptions();

        self::assertTrue($config->isEnabled());
        self::assertTrue($context['verify_peer']);
        self::assertTrue($context['verify_peer_name']);
        self::assertFalse($context['allow_self_signed']);
        self::assertTrue($context['SNI_enabled']);
        self::assertSame('redis.internal', $context['peer_name']);
    }

    #[Test]
    public function buildsSecureContextOptions(): void
    {
        $ca = $this->tempFile();
        $cert = $this->tempFile();
        $key = $this->tempFile();
        $options = new RedisOptions(
            host: 'redis.internal',
            tls: true,
            tlsCaFile: $ca,
            tlsCert: $cert,
            tlsKey: $key,
            tlsPassphrase: 'secret',
        );
        $config = TlsConfig::fromOptions($options);
        $context = $config->contextOptions();

        self::assertTrue($config->isEnabled());
        self::assertTrue($context['verify_peer']);
        self::assertTrue($context['verify_peer_name']);
        self::assertFalse($context['allow_self_signed']);
        self::assertTrue($context['SNI_enabled']);
        self::assertSame('redis.internal', $context['peer_name']);
        self::assertSame($ca, $context['cafile']);
        self::assertSame($cert, $context['local_cert']);
        self::assertSame($key, $context['local_pk']);
        self::assertSame('secret', $context['passphrase']);
        self::assertSame(
            \STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | \STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
            $config->cryptoMethod(),
        );
    }

    #[Test]
    public function supportsPeerNameOverrideAndVerificationFlags(): void
    {
        $options = new RedisOptions(
            host: '127.0.0.1',
            tls: true,
            tlsPeerName: 'redis.internal',
            tlsVerifyPeer: false,
            tlsVerifyPeerName: false,
        );
        $context = TlsConfig::fromOptions($options)->contextOptions();

        self::assertSame('redis.internal', $context['peer_name']);
        self::assertFalse($context['verify_peer']);
        self::assertFalse($context['verify_peer_name']);
    }

    #[Test]
    public function enforcesMinimumTlsVersion13(): void
    {
        $config = TlsConfig::fromOptions(new RedisOptions(tls: true, tlsMinVersion: '1.3'));

        self::assertSame(\STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT, $config->cryptoMethod());
    }

    #[Test]
    public function stripsIpv6BracketsForPeerName(): void
    {
        $config = TlsConfig::fromOptions(new RedisOptions(host: '[::1]', tls: true));

        self::assertSame('::1', $config->contextOptions()['peer_name']);
    }

    #[Test]
    public function requiresExplicitPeerNameForUnixSocketTls(): void
    {
        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('peer name is required for Unix socket');

        TlsConfig::fromOptions(new RedisOptions(host: '/var/run/redis.sock', tls: true));
    }

    #[Test]
    public function allowsUnixSocketTlsWithExplicitPeerName(): void
    {
        $config = TlsConfig::fromOptions(new RedisOptions(
            host: '/var/run/redis.sock',
            tls: true,
            tlsPeerName: 'redis.internal',
        ));

        self::assertSame('redis.internal', $config->contextOptions()['peer_name']);
    }

    #[Test]
    public function rejectsUnreadableFiles(): void
    {
        $missingCa = new RedisOptions(tls: true, tlsCaFile: '/definitely/missing/redis-ca.pem');

        try {
            TlsConfig::fromOptions($missingCa);
            self::fail('Expected ConnectionException for missing CA file');
        } catch (ConnectionException $error) {
            self::assertStringContainsString('CA file is not readable', $error->getMessage());
        }

        $missingCert = new RedisOptions(tls: true, tlsCert: '/definitely/missing/cert.pem');

        try {
            TlsConfig::fromOptions($missingCert);
            self::fail('Expected ConnectionException for missing certificate');
        } catch (ConnectionException $error) {
            self::assertStringContainsString('certificate file is not readable', $error->getMessage());
        }
    }

    #[Test]
    public function rejectsKeyOrPassphraseWithoutCertificate(): void
    {
        $key = $this->tempFile();
        $cases = [
            new RedisOptions(tls: true, tlsKey: $key),
            new RedisOptions(tls: true, tlsPassphrase: 'secret'),
        ];

        foreach ($cases as $options) {
            try {
                TlsConfig::fromOptions($options);
                self::fail('Expected ConnectionException for incomplete client credentials');
            } catch (ConnectionException) {
                self::addToAssertionCount(1);
            }
        }
    }

    private function tempFile(): string
    {
        $path = \tempnam(\sys_get_temp_dir(), 'renesans-redis-tls-');

        if ($path === false) {
            self::fail('Unable to create temporary file');
        }

        \file_put_contents($path, 'test');
        $this->tempFiles[] = $path;

        return $path;
    }
}
