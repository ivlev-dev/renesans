<?php

declare(strict_types=1);

namespace Renesans\Server\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Server\ServerOptions;
use Renesans\Server\TlsOptions;

final class TlsOptionsTest extends TestCase
{
    #[Test]
    public function defaultsAreApplied(): void
    {
        $options = new TlsOptions('/path/cert.pem');

        $this->assertSame('/path/cert.pem', $options->localCert);
        $this->assertNull($options->localKey);
        $this->assertNull($options->passphrase);
        $this->assertSame([], $options->alpnProtocols);
        $this->assertFalse($options->verifyPeer);
        $this->assertFalse($options->allowSelfSigned);
        $this->assertTrue($options->verifyPeerName);
        $this->assertSame('1.2', $options->minimumTlsVersion);
        $this->assertNull($options->ciphers);
        $this->assertSame(5.0, $options->handshakeTimeout);
    }

    #[Test]
    public function customValuesAreStored(): void
    {
        $options = new TlsOptions(
            localCert: '/path/cert.pem',
            localKey: '/path/key.pem',
            passphrase: 'secret',
            alpnProtocols: ['h2', 'http/1.1'],
            verifyPeer: true,
            ciphers: 'HIGH:!aNULL',
            handshakeTimeout: 1.25,
            allowSelfSigned: true,
            verifyPeerName: false,
            minimumTlsVersion: '1.3',
        );

        $this->assertSame('/path/key.pem', $options->localKey);
        $this->assertSame('secret', $options->passphrase);
        $this->assertSame(['h2', 'http/1.1'], $options->alpnProtocols);
        $this->assertTrue($options->verifyPeer);
        $this->assertTrue($options->allowSelfSigned);
        $this->assertFalse($options->verifyPeerName);
        $this->assertSame('1.3', $options->minimumTlsVersion);
        $this->assertSame('HIGH:!aNULL', $options->ciphers);
        $this->assertSame(1.25, $options->handshakeTimeout);
    }

    #[Test]
    public function cryptoMethodEnforcesMinimumTls12ByDefaultAndSupportsTls13Only(): void
    {
        $default = (new TlsOptions('/path/cert.pem'))->cryptoMethod();
        $this->assertSame(0, $default & \STREAM_CRYPTO_METHOD_TLSv1_0_SERVER);
        $this->assertSame(0, $default & \STREAM_CRYPTO_METHOD_TLSv1_1_SERVER);
        $this->assertNotSame(0, $default & \STREAM_CRYPTO_METHOD_TLSv1_2_SERVER);
        $this->assertNotSame(0, $default & \STREAM_CRYPTO_METHOD_TLSv1_3_SERVER);

        $tls13 = (new TlsOptions('/path/cert.pem', minimumTlsVersion: '1.3'))->cryptoMethod();
        $this->assertSame(0, $tls13 & \STREAM_CRYPTO_METHOD_TLSv1_2_SERVER);
        $this->assertNotSame(0, $tls13 & \STREAM_CRYPTO_METHOD_TLSv1_3_SERVER);
    }

    #[Test]
    public function unsupportedMinimumTlsVersionsAreRejected(): void
    {
        foreach (['1.0', '1.1', 'TLSv1.0', ''] as $version) {
            try {
                new TlsOptions('/path/cert.pem', minimumTlsVersion: $version);
                $this->fail('Expected InvalidArgumentException');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function serverOptionsExposeTls(): void
    {
        $this->assertNull((new ServerOptions())->tls);

        $tls = new TlsOptions('/path/cert.pem');

        $this->assertSame($tls, (new ServerOptions(tls: $tls))->tls);
    }

    #[Test]
    public function emptyStringsAreRejected(): void
    {
        $cases = [
            static fn (): TlsOptions => new TlsOptions(''),
            static fn (): TlsOptions => new TlsOptions('   '),
            static fn (): TlsOptions => new TlsOptions('/path/cert.pem', localKey: ''),
            static fn (): TlsOptions => new TlsOptions('/path/cert.pem', passphrase: ''),
            static fn (): TlsOptions => new TlsOptions('/path/cert.pem', ciphers: ''),
        ];

        foreach ($cases as $case) {
            try {
                $case();
                $this->fail('Expected InvalidArgumentException');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function invalidAlpnProtocolsAreRejected(): void
    {
        $cases = [
            [''],
            ['   '],
            ['h2,http/1.1'],
            ['h2', 'h2'],
            ["h2\n"],
            ["bad protocol"],
        ];

        foreach ($cases as $protocols) {
            try {
                new TlsOptions('/path/cert.pem', alpnProtocols: $protocols);
                $this->fail('Expected InvalidArgumentException');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function invalidHandshakeTimeoutsAreRejected(): void
    {
        foreach ([-0.1, \NAN, \INF] as $timeout) {
            try {
                new TlsOptions('/path/cert.pem', handshakeTimeout: $timeout);
                $this->fail('Expected InvalidArgumentException');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $zero = new TlsOptions('/path/cert.pem', handshakeTimeout: 0.0);
        $this->assertSame(0.0, $zero->handshakeTimeout);
    }
}
