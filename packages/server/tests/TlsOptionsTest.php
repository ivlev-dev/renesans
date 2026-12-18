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
        );

        $this->assertSame('/path/key.pem', $options->localKey);
        $this->assertSame('secret', $options->passphrase);
        $this->assertSame(['h2', 'http/1.1'], $options->alpnProtocols);
        $this->assertTrue($options->verifyPeer);
        $this->assertSame('HIGH:!aNULL', $options->ciphers);
        $this->assertSame(1.25, $options->handshakeTimeout);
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
