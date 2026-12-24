<?php

declare(strict_types=1);

namespace Renesans\Quic\Tests;

use InvalidArgumentException;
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
use Renesans\Quic\PacketNumber;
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
    #[Test]
    public function opensRawFastPathAndReturnsSourceConnectionIdWhenRequested(): void
    {
        $dcid = ConnectionId::fromHex('8394c8f03e515708');
        $scid = ConnectionId::fromHex('aabbcc');
        $keys = InitialSecrets::derive($dcid)->clientKeys();
        $payload = FrameCodec::encode(new PingFrame()) . \str_repeat('p', 40);
        $packets = [
            new InitialPacket(PacketCodec::VERSION_1, $dcid, $scid, 'token', 2, $payload, 4),
            new HandshakePacket(PacketCodec::VERSION_1, $dcid, $scid, 7, $payload, 2),
            new ZeroRttPacket(PacketCodec::VERSION_1, $dcid, $scid, 1, $payload, 1),
            new ShortPacket($dcid, 9, $payload, 3, true, true, 2),
        ];

        foreach ($packets as $packet) {
            $protected = PacketCipher::protect($packet, $keys);
            $raw = PacketCipher::openRaw($protected, $keys, $dcid->length(), true);
            self::assertSame($packet->payload, $raw['payload'], $packet::class);
            self::assertSame($packet->packetNumber, $raw['packetNumber'], $packet::class);

            if ($packet instanceof ShortPacket) {
                self::assertNull($raw['sourceConnectionId']);
            } else {
                self::assertNotNull($raw['sourceConnectionId']);
                self::assertTrue($scid->equals($raw['sourceConnectionId']));
            }
        }

        $protected = PacketCipher::protect($packets[0], $keys);
        $raw = PacketCipher::openRaw($protected, $keys, $dcid->length(), false);
        self::assertNull($raw['sourceConnectionId']);
        self::assertSame($packets[0]->payload, $raw['payload']);
    }

    #[Test]
    public function rejectsMalformedProtectedPacketsConsistentlyInOpenAndOpenRaw(): void
    {
        $dcid = ConnectionId::fromHex('8394c8f03e515708');
        $keys = InitialSecrets::derive($dcid)->clientKeys();
        $v1 = \pack('N', PacketCodec::VERSION_1);
        $initialHeader = "\xC0" . $v1 . "\x00\x00\x00";

        $malformed = [
            'empty' => ['', 'Truncated QUIC packet'],
            'truncated long' => ["\xC0", 'Truncated QUIC long header'],
            'version negotiation' => ["\x80" . \pack('N', 0), 'Version Negotiation packets are not protected'],
            'unsupported version' => ["\xC0" . \pack('N', 2), 'Unsupported QUIC version'],
            'retry' => ["\xF0" . $v1, 'Retry packets are not protected'],
            'truncated cid length' => ["\xC0" . $v1, 'Truncated QUIC connection ID length'],
            'cid too long' => ["\xC0" . $v1 . "\x15", 'QUIC connection ID exceeds 20 bytes'],
            'truncated dcid field' => ["\xC0" . $v1 . "\x05abc", 'Truncated QUIC packet field'],
            'truncated source cid length' => ["\xC0" . $v1 . "\x00", 'Truncated QUIC connection ID length'],
            'source cid too long' => ["\xC0" . $v1 . "\x00\x15", 'QUIC connection ID exceeds 20 bytes'],
            'truncated source cid field' => ["\xC0" . $v1 . "\x00\x03a", 'Truncated QUIC packet field'],
            'truncated initial token' => ["\xC0" . $v1 . "\x00\x00\x05x", 'Truncated QUIC packet field'],
            'truncated protected payload' => [$initialHeader . "\x05x", 'Truncated QUIC protected payload'],
            'trailing data' => [$initialHeader . "\x03" . \str_repeat('x', 4), 'Trailing data after protected QUIC packet'],
            'short sample window' => [$initialHeader . "\x05" . \str_repeat('x', 5), 'QUIC packet is too short for header protection sample'],
            'short too short' => ["\x40", 'QUIC packet is too short for header protection sample'],
        ];

        foreach ($malformed as $name => [$packet, $message]) {
            $this->assertQuicException(
                fn () => PacketCipher::open($packet, $keys),
                $message,
                'open ' . $name,
            );
            $this->assertQuicException(
                fn () => PacketCipher::openRaw($packet, $keys),
                $message,
                'openRaw ' . $name,
            );
        }

        $this->assertQuicException(
            fn () => PacketCipher::open("\x40", $keys, 5),
            'Truncated QUIC short header',
            'open short truncated header',
        );
        $this->assertQuicException(
            fn () => PacketCipher::openRaw("\x40", $keys, 5),
            'Truncated QUIC short header',
            'openRaw short truncated header',
        );

        foreach ([-1, 21] as $invalidLength) {
            foreach ([
                fn () => PacketCipher::open("\x40", $keys, $invalidLength),
                fn () => PacketCipher::openRaw("\x40", $keys, $invalidLength),
            ] as $callback) {
                try {
                    $callback();
                    self::fail('Invalid short destination ID length must be rejected');
                } catch (InvalidArgumentException $exception) {
                    self::assertSame(
                        'Short header destination connection ID length must be between 0 and 20',
                        $exception->getMessage(),
                    );
                }
            }
        }
    }

    #[Test]
    public function rejectsTamperedHeaderPayloadAndTagInOpenAndOpenRaw(): void
    {
        $dcid = ConnectionId::fromHex('8394c8f03e515708');
        $keys = InitialSecrets::derive($dcid)->clientKeys();
        $payload = FrameCodec::encode(new PingFrame()) . \str_repeat('p', 32);
        $packet = new InitialPacket(PacketCodec::VERSION_1, $dcid, ConnectionId::empty(), '', 3, $payload, 4);
        $protected = PacketCipher::protect($packet, $keys);
        $length = \strlen($protected);
        $mutations = [
            'first byte' => 0,
            'packet number field' => 8,
            'ciphertext' => $length - 20,
            'tag' => $length - 1,
        ];

        foreach ($mutations as $name => $position) {
            $tampered = $protected;
            $tampered[$position] = \chr(\ord($tampered[$position]) ^ 0x01);
            $this->assertQuicException(
                fn () => PacketCipher::open($tampered, $keys),
                'QUIC packet authentication failed',
                'open tampered ' . $name,
            );
            $this->assertQuicException(
                fn () => PacketCipher::openRaw($tampered, $keys),
                'QUIC packet authentication failed',
                'openRaw tampered ' . $name,
            );
        }
    }

    #[Test]
    public function requiresPaddingToSampleBoundaryAndRoundTripsPaddingFrame(): void
    {
        $dcid = ConnectionId::empty();
        $keys = InitialSecrets::derive(ConnectionId::fromHex('8394c8f03e515708'))->clientKeys();

        $this->assertQuicException(
            fn () => PacketCipher::protect(new ShortPacket($dcid, 1, "\x01\x02", 1), $keys),
            'QUIC packet is too short for header protection sample; pad the payload',
            'short payload needs padding',
        );

        $paddedPayload = FrameCodec::encode(new PingFrame()) . "\x00\x00\x00";
        $packet = new ShortPacket($dcid, 1, $paddedPayload, 1);
        $protected = PacketCipher::protect($packet, $keys);
        $opened = PacketCipher::open($protected, $keys, 0);
        self::assertEquals($packet, $opened);

        $raw = PacketCipher::openRaw($protected, $keys, 0);
        self::assertSame($paddedPayload, $raw['payload']);
        self::assertSame(1, $raw['packetNumber']);
    }

    #[Test]
    public function handlesPacketNumberAt32BitBoundaryAndLargeNonceBranch(): void
    {
        $dcid = ConnectionId::fromHex('8394c8f03e515708');
        $scid = ConnectionId::fromHex('aabb');
        $keys = InitialSecrets::derive($dcid)->clientKeys();
        $payload = FrameCodec::encode(new PingFrame()) . \str_repeat('p', 32);
        $max32 = 0xFFFF_FFFF;
        $packet = new HandshakePacket(PacketCodec::VERSION_1, $dcid, $scid, $max32, $payload, 4);
        $protected = PacketCipher::protect($packet, $keys);
        $opened = PacketCipher::open($protected, $keys);
        self::assertInstanceOf(HandshakePacket::class, $opened);
        self::assertEquals($packet, $opened);
        self::assertSame($max32, $opened->packetNumber);

        $raw = PacketCipher::openRaw($protected, $keys);
        self::assertSame($max32, $raw['packetNumber']);

        $iv = \hex2bin('0102030405060708090a0b0c');
        self::assertIsString($iv);
        $large = 0x1_0000_0001;
        self::assertSame($iv ^ ("\0\0\0\0\0\0\0\0" . \pack('N', 0x12345678)), PacketCipher::nonce($iv, 0x12345678));
        self::assertSame($iv ^ ("\0\0\0\0" . \pack('J', $large)), PacketCipher::nonce($iv, $large));
        self::assertSame(12, \strlen(PacketCipher::nonce($iv, $large)));

        foreach ([-1, PacketNumber::MAX + 1] as $outOfRange) {
            try {
                PacketCipher::nonce($iv, $outOfRange);
                self::fail('Out of range packet number must be rejected');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Packet number is out of range', $exception->getMessage());
            }
        }

        try {
            PacketCipher::nonce('short', 1);
            self::fail('Short IV must be rejected');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('QUIC packet IV must be 12 bytes', $exception->getMessage());
        }

        $header = \pack('C', 0x40) . \str_repeat('h', 8);
        $rawPayload = \str_repeat('p', 32);
        $nonce = PacketCipher::nonce($keys->iv, $large);
        $tag = '';
        $ciphertext = \openssl_encrypt(
            $rawPayload,
            'aes-128-gcm',
            $keys->key,
            \OPENSSL_RAW_DATA,
            $nonce,
            $tag,
            $header,
            16,
        );
        self::assertIsString($ciphertext);

        $expected = $header . $ciphertext . $tag;
        $packetNumberOffset = \strlen($header) - 4;
        $mask = PacketCipher::headerMask(\substr($expected, $packetNumberOffset + 4, 16), $keys->hpKey);
        $expected[0] = \chr(\ord($expected[0]) ^ (\ord($mask[0]) & 0x1F));

        for ($index = 0; $index < 4; $index++) {
            $position = $packetNumberOffset + $index;
            $expected[$position] = \chr(\ord($expected[$position]) ^ \ord($mask[1 + $index]));
        }

        $actual = PacketCipher::protectRaw($header, $rawPayload, $large, 4, false, $keys);
        self::assertSame($expected, $actual);
        self::assertNotSame(
            PacketCipher::protectRaw($header, $rawPayload, 1, 4, false, $keys),
            $actual,
        );
    }

    #[Test]
    public function encryptsAndOpensPacketsWithPacketNumbersAbove32Bits(): void
    {
        $dcid = ConnectionId::fromHex('8394c8f03e515708');
        $scid = ConnectionId::fromHex('aabb');
        $keys = InitialSecrets::derive($dcid)->serverKeys();
        $payload = FrameCodec::encode(new PingFrame()) . \str_repeat('q', 32);
        $largestReceived = 0xFFFF_FFFF;
        $packetNumber = 0x1_0000_0005;
        $packet = new HandshakePacket(
            PacketCodec::VERSION_1,
            $dcid,
            $scid,
            $packetNumber,
            $payload,
            4,
        );

        $protected = PacketCipher::protect($packet, $keys);
        $opened = PacketCipher::open($protected, $keys, 0, $largestReceived);
        self::assertInstanceOf(HandshakePacket::class, $opened);
        self::assertSame($packetNumber, $opened->packetNumber);
        self::assertSame($payload, $opened->payload);

        $raw = PacketCipher::openRaw($protected, $keys, 0, false, $largestReceived);
        self::assertSame($packetNumber, $raw['packetNumber']);
        self::assertSame($payload, $raw['payload']);
    }

    private function assertQuicException(callable $callback, string $expectedMessage, string $context): void
    {
        try {
            $callback();
            self::fail($context . ': expected QuicException');
        } catch (QuicException $exception) {
            self::assertSame($expectedMessage, $exception->getMessage(), $context);
        }
    }

}
