<?php

declare(strict_types=1);

namespace Renesans\Quic\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Quic\ConnectionId;
use Renesans\Quic\Crypto\Hkdf;
use Renesans\Quic\Crypto\InitialSecrets;
use Renesans\Quic\Crypto\PacketCipher;
use Renesans\Quic\Crypto\RetryIntegrity;
use Renesans\Quic\Frame\PingFrame;
use Renesans\Quic\FrameCodec;
use Renesans\Quic\Packet\HandshakePacket;
use Renesans\Quic\Packet\InitialPacket;
use Renesans\Quic\Packet\RetryPacket;
use Renesans\Quic\Packet\ShortPacket;
use Renesans\Quic\Packet\ZeroRttPacket;
use Renesans\Quic\PacketCodec;
use Renesans\Quic\QuicException;

final class CryptoTest extends TestCase
{
    #[Test]
    public function derivesRfc9001InitialSecretsAndKeys(): void
    {
        $secrets = InitialSecrets::derive(ConnectionId::fromHex('8394c8f03e515708'));

        self::assertSame(
            'c00cf151ca5be075ed0ebfb5c80323c42d6b7db67881289af4008f1f6c357aea',
            \bin2hex($secrets->clientSecret),
        );
        self::assertSame(
            '3c199828fd139efd216c155ad844cc81fb82fa8d7446fa7d78be803acdda951b',
            \bin2hex($secrets->serverSecret),
        );

        $client = $secrets->clientKeys();
        self::assertSame('1f369613dd76d5467730efcbe3b1a22d', \bin2hex($client->key));
        self::assertSame('fa044b2f42a3fd3b46fb255c', \bin2hex($client->iv));
        self::assertSame('9f50449e04a0e810283a1e9933adedd2', \bin2hex($client->hpKey));

        $server = $secrets->serverKeys();
        self::assertSame('cf3a5331653c364c88f0f379b6067e37', \bin2hex($server->key));
        self::assertSame('0ac1493ca1905853b0bba03e', \bin2hex($server->iv));
        self::assertSame('c206b8d9b9f0f37644430b490eeaa314', \bin2hex($server->hpKey));
    }

    #[Test]
    public function hkdfExpandsLabelsDeterministically(): void
    {
        $prk = \str_repeat("\x01", 32);
        $a = Hkdf::expandLabel($prk, 'quic key', '', 16);
        $b = Hkdf::expandLabel($prk, 'quic key', '', 16);
        $c = Hkdf::expandLabel($prk, 'quic iv', '', 12);

        self::assertSame(16, \strlen($a));
        self::assertSame($a, $b);
        self::assertSame(12, \strlen($c));
        self::assertNotSame($a, $c);
    }

    #[Test]
    public function protectsAndOpensAllPacketTypesWithHeaderProtection(): void
    {
        $dcid = ConnectionId::fromHex('8394c8f03e515708');
        $scid = ConnectionId::fromHex('aabb');
        $keys = InitialSecrets::derive($dcid)->clientKeys();
        $payload = FrameCodec::encode(new PingFrame()) . \str_repeat('p', 32);

        $packets = [
            new InitialPacket(PacketCodec::VERSION_1, $dcid, $scid, 'token', 2, $payload, 4),
            new HandshakePacket(PacketCodec::VERSION_1, $dcid, $scid, 7, $payload, 2),
            new ZeroRttPacket(PacketCodec::VERSION_1, $dcid, $scid, 1, $payload, 1),
            new ShortPacket($dcid, 9, $payload, 3, true, true, 2),
        ];

        foreach ($packets as $packet) {
            $protected = PacketCipher::protect($packet, $keys);
            self::assertNotSame(PacketCodec::encode($packet), $protected, $packet::class);

            $opened = PacketCipher::open($protected, $keys, $dcid->length());
            self::assertEquals($packet, $opened, $packet::class);
        }
    }

    #[Test]
    public function rejectsTamperedPacketsWrongKeysAndShortSamples(): void
    {
        $dcid = ConnectionId::fromHex('8394c8f03e515708');
        $secrets = InitialSecrets::derive($dcid);
        $payload = FrameCodec::encode(new PingFrame()) . \str_repeat('x', 32);
        $packet = new InitialPacket(PacketCodec::VERSION_1, $dcid, ConnectionId::empty(), '', 3, $payload, 4);
        $protected = PacketCipher::protect($packet, $secrets->clientKeys());

        $tampered = $protected;
        $last = \strlen($tampered) - 1;
        $tampered[$last] = \pack('C', \ord($tampered[$last]) ^ 0x01);

        try {
            PacketCipher::open($tampered, $secrets->clientKeys());
            self::fail('Tampered packet must fail authentication');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        try {
            PacketCipher::open($protected, $secrets->serverKeys());
            self::fail('Wrong directional keys must fail authentication');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }

        try {
            PacketCipher::protect(
                new ShortPacket($dcid, 1, 'x', 1),
                $secrets->clientKeys(),
            );
            self::fail('Packet without enough bytes for sample must fail');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function signsAndVerifiesRetryIntegrityTag(): void
    {
        $odcid = ConnectionId::fromHex('8394c8f03e515708');
        $retry = RetryIntegrity::sign(
            $odcid,
            ConnectionId::fromHex('00112233'),
            ConnectionId::fromHex('445566'),
            'retry-token',
        );

        self::assertTrue(RetryIntegrity::verify($odcid, $retry));
        self::assertFalse(RetryIntegrity::verify(ConnectionId::fromHex('00'), $retry));

        $bad = new RetryPacket(
            $retry->version,
            $retry->destinationConnectionId,
            $retry->sourceConnectionId,
            'other-token',
            $retry->integrityTag,
        );
        self::assertFalse(RetryIntegrity::verify($odcid, $bad));

        $wire = PacketCodec::encode($retry);
        $decoded = PacketCodec::decode($wire);
        self::assertInstanceOf(RetryPacket::class, $decoded);
        self::assertTrue(RetryIntegrity::verify($odcid, $decoded));
    }
}
