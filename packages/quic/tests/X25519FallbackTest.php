<?php

declare(strict_types=1);

namespace Renesans\Quic\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Quic\QuicException;
use Renesans\Quic\Tls\Internal\X25519OpenSsl;
use Renesans\Quic\Tls\X25519;

final class X25519FallbackTest extends TestCase
{
    #[Test]
    public function openSslFallbackMatchesRfc8448AndInteroperatesWithSodium(): void
    {
        $client = X25519OpenSsl::fromPrivateKey(self::decodeHex('49af42ba7f7994852d713ef2784bcbcaa7911de26adc5642cb634540e7ea5005'));
        self::assertSame(
            '99381de560e4bd43d23d8e435a7dbafeb3c06e51c13cae4d5413691e529aaf2c',
            \bin2hex($client->publicKey),
        );

        $server = X25519::fromPrivateKey(self::decodeHex('b1580eeadf6dd589b8ef4f2d5652578cc810e9980191ec8d058308cea216a21e'));
        self::assertSame(
            'c9828876112095fe66762bdbf7c672e156d6cc253b833df1dd69b1b04e751f0f',
            \bin2hex($server->publicKey),
        );

        $expectedShared = '8bd4054fb55b9d63fdfbacf9f04b9f0d35e6d63f537563efd46272900f89492d';
        self::assertSame($expectedShared, \bin2hex($client->sharedSecret($server->publicKey)));
        self::assertSame($expectedShared, \bin2hex($server->sharedSecret($client->publicKey)));

        $fallbackPair = X25519OpenSsl::generate();
        $sodiumPair = X25519::generate();
        self::assertSame(32, \strlen($fallbackPair->privateKeyBytes));
        self::assertSame(32, \strlen($fallbackPair->publicKey));
        self::assertSame(
            $fallbackPair->sharedSecret($sodiumPair->publicKey),
            $sodiumPair->sharedSecret($fallbackPair->publicKey),
        );
    }

    #[Test]
    public function fallbackRejectsInvalidKeysAndLowOrderPeerKey(): void
    {
        try {
            X25519OpenSsl::fromPrivateKey('short');
            self::fail('Short private key must fail');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $pair = X25519OpenSsl::generate();

        foreach (['short', \str_repeat("\0", 32)] as $peer) {
            try {
                $pair->sharedSecret($peer);
                self::fail('Invalid or low-order peer key must fail');
            } catch (\InvalidArgumentException|QuicException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    private static function decodeHex(string $hex): string
    {
        $bytes = \hex2bin($hex);

        if ($bytes === false) {
            throw new \RuntimeException('Invalid hex');
        }

        return $bytes;
    }
}
