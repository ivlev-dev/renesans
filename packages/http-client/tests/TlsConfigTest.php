<?php

declare(strict_types=1);

namespace Renesans\Http\Client\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Http\Client\HttpClientOptions;
use Renesans\Http\Client\Internal\Origin;
use Renesans\Http\Client\Internal\TlsConfig;

final class TlsConfigTest extends TestCase
{
    #[Test]
    public function cryptoMethodEnforcesTls12Floor(): void
    {
        $method = TlsConfig::cryptoMethod();

        self::assertSame(0, $method & STREAM_CRYPTO_METHOD_TLSv1_0_SERVER);
        self::assertSame(0, $method & STREAM_CRYPTO_METHOD_TLSv1_1_SERVER);
        self::assertNotSame(0, $method & STREAM_CRYPTO_METHOD_TLSv1_2_SERVER);
        self::assertNotSame(0, $method & STREAM_CRYPTO_METHOD_TLSv1_3_SERVER);
        self::assertSame(
            STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
            $method,
        );
    }

    #[Test]
    public function sslContextOptionsPreserveUserOptionsAndSetFloor(): void
    {
        $options = new HttpClientOptions(
            verifyPeer: false,
            verifyPeerName: false,
            allowSelfSigned: true,
            caFile: '/tmp/ca.pem',
            caPath: '/tmp/certs',
        );
        $ssl = TlsConfig::sslContextOptions(
            $options,
            new Origin('https', 'example.com', 443),
            ['h2', 'http/1.1'],
        );

        self::assertFalse($ssl['verify_peer']);
        self::assertFalse($ssl['verify_peer_name']);
        self::assertTrue($ssl['allow_self_signed']);
        self::assertSame('example.com', $ssl['peer_name']);
        self::assertSame('/tmp/ca.pem', $ssl['cafile']);
        self::assertSame('/tmp/certs', $ssl['capath']);
        self::assertSame('h2,http/1.1', $ssl['alpn_protocols']);
        self::assertSame(TlsConfig::cryptoMethod(), $ssl['crypto_method']);
    }
}
