<?php

declare(strict_types=1);

namespace Renesans\Quic\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Quic\Crypto\Hkdf;
use Renesans\Quic\Tls\Tls13KeySchedule;
use Renesans\Quic\Tls\Transcript;
use Renesans\Quic\Tls\X25519;

final class TlsKeyScheduleTest extends TestCase
{
    private const string CLIENT_HELLO_HEX = <<<'HEX'
010000c00303cb34ecb1e78163ba1c38c6dacb196a6dffa21a8d9912ec18a2ef6283024dece700000613011303130201
0000910000000b0009000006736572766572ff01000100000a00140012001d0017001800190100010101020103010400
230000003300260024001d002099381de560e4bd43d23d8e435a7dbafeb3c06e51c13cae4d5413691e529aaf2c002b00
03020304000d0020001e040305030603020308040805080604010501060102010402050206020202002d00020101001c
00024001
HEX;

    private const string SERVER_HELLO_HEX = <<<'HEX'
020000560303a6af06a4121860dc5e6e60249cd34c95930c8ac5cb1434dac155772ed3e2692800130100002e00330024
001d0020c9828876112095fe66762bdbf7c672e156d6cc253b833df1dd69b1b04e751f0f002b00020304
HEX;

    #[Test]
    public function derivesRfc8448SimpleHandshakeSecrets(): void
    {
        $early = Tls13KeySchedule::earlySecret();
        self::assertSame('33ad0a1c607ec03b09e6cd9893680ce210adf300aa1f2660e1b22e10f170f92a', \bin2hex($early));

        $derived = Tls13KeySchedule::deriveSecret($early, 'derived', Tls13KeySchedule::emptyHash());
        self::assertSame('6f2615a108c702c5678f54fc9dbab69716c076189c48250cebeac3576c3611ba', \bin2hex($derived));

        $clientKey = $this->keyPair(
            '49af42ba7f7994852d713ef2784bcbcaa7911de26adc5642cb634540e7ea5005',
            '99381de560e4bd43d23d8e435a7dbafeb3c06e51c13cae4d5413691e529aaf2c',
        );
        $serverKey = $this->keyPair(
            'b1580eeadf6dd589b8ef4f2d5652578cc810e9980191ec8d058308cea216a21e',
            'c9828876112095fe66762bdbf7c672e156d6cc253b833df1dd69b1b04e751f0f',
        );

        $clientShared = $clientKey->sharedSecret($serverKey->publicKey);
        $serverShared = $serverKey->sharedSecret($clientKey->publicKey);
        self::assertSame('8bd4054fb55b9d63fdfbacf9f04b9f0d35e6d63f537563efd46272900f89492d', \bin2hex($clientShared));
        self::assertSame($clientShared, $serverShared);

        $handshake = Tls13KeySchedule::handshakeSecret($early, $clientShared);
        self::assertSame('1dc826e93606aa6fdc0aadc12f741b01046aa6b99f691ed221a9f0ca043fbeac', \bin2hex($handshake));

        $ch = self::decodeHex(self::CLIENT_HELLO_HEX);
        $sh = self::decodeHex(self::SERVER_HELLO_HEX);
        $transcript = new Transcript();
        $transcript->update($ch);
        $transcript->update($sh);
        $hash = $transcript->hash();
        self::assertSame('860c06edc07858ee8e78f0e7428c58edd6b43f2ca3e6e95f02ed063cf0e1cad8', \bin2hex($hash));

        $clientHs = Tls13KeySchedule::clientHandshakeTrafficSecret($handshake, $hash);
        self::assertSame('b3eddb126e067f35a780b3abf45e2d8f3b1a950738f52e9600746a0e27a55a21', \bin2hex($clientHs));

        $serverHs = Tls13KeySchedule::serverHandshakeTrafficSecret($handshake, $hash);
        self::assertSame('b67b7d690cc16c4e75e54213cb2d37b4e9c912bcded9105d42befd59d391ad38', \bin2hex($serverHs));

        self::assertSame('43de77e0c77713859a944db9db2590b53190a65b3ee2e4f12dd7a0bb7ce254b4', \bin2hex(
            Tls13KeySchedule::deriveSecret($handshake, 'derived', Tls13KeySchedule::emptyHash()),
        ));

        $master = Tls13KeySchedule::masterSecret($handshake);
        self::assertSame('18df06843d13a08bf2a449844c5f8a478001bc4d4c627984d5a41da8d0402919', \bin2hex($master));

        self::assertSame(
            '3fce516009c21727d0f2e4e86ee403bc',
            \bin2hex(Hkdf::expandLabel($serverHs, 'key', '', 16)),
        );
        self::assertSame(
            '5d313eb2671276ee13000b30',
            \bin2hex(Hkdf::expandLabel($serverHs, 'iv', '', 12)),
        );

        $verify = Tls13KeySchedule::finishedVerifyData($serverHs, $hash);
        self::assertTrue(Tls13KeySchedule::verifyFinished($serverHs, $hash, $verify));
        self::assertFalse(Tls13KeySchedule::verifyFinished($serverHs, $hash, $verify . 'x'));

        $quicKeys = Tls13KeySchedule::packetKeys($serverHs);
        self::assertSame(16, \strlen($quicKeys->key));
        self::assertSame(12, \strlen($quicKeys->iv));
        self::assertSame(16, \strlen($quicKeys->hpKey));

        self::assertSame(
            Tls13KeySchedule::nextTrafficSecret($serverHs),
            Tls13KeySchedule::nextTrafficSecret($serverHs),
        );
        self::assertNotSame($serverHs, Tls13KeySchedule::nextTrafficSecret($serverHs));
    }

    #[Test]
    public function generatesRandomX25519KeyPairsAndRejectsInvalidKeys(): void
    {
        $a = X25519::generate();
        $b = X25519::generate();
        self::assertSame(32, \strlen($a->publicKey));
        self::assertSame(32, \strlen($b->privateKeyBytes));
        self::assertSame($a->sharedSecret($b->publicKey), $b->sharedSecret($a->publicKey));
        self::assertNotSame($a->publicKey, $b->publicKey);

        foreach (['', 'short'] as $invalid) {
            try {
                X25519::fromPrivateKey($invalid);
                self::fail('Invalid private key length must fail');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        try {
            $a->sharedSecret(\str_repeat("\0", 32));
            self::fail('Low-order X25519 public key must be rejected');
        } catch (\Renesans\Quic\QuicException) {
            $this->addToAssertionCount(1);
        }
    }

    private function keyPair(string $privateHex, string $publicHex): \Renesans\Quic\Tls\X25519KeyPair
    {
        $key = X25519::fromPrivateKey(self::decodeHex($privateHex));
        self::assertSame($publicHex, \bin2hex($key->publicKey));

        return $key;
    }

    private static function decodeHex(string $hex): string
    {
        $hex = \preg_replace('/\s+/', '', $hex);

        if (!\is_string($hex)) {
            throw new \RuntimeException('Invalid hex');
        }

        $bytes = \hex2bin($hex);

        if ($bytes === false) {
            throw new \RuntimeException('Invalid hex');
        }

        return $bytes;
    }
}
