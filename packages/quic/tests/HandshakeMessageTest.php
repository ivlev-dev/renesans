<?php

declare(strict_types=1);

namespace Renesans\Quic\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Quic\QuicException;
use Renesans\Quic\Tls\CertificateEntry;
use Renesans\Quic\Tls\CertificateMessage;
use Renesans\Quic\Tls\CertificateVerify;
use Renesans\Quic\Tls\ClientHello;
use Renesans\Quic\Tls\EncryptedExtensions;
use Renesans\Quic\Tls\ExtensionType;
use Renesans\Quic\Tls\Finished;
use Renesans\Quic\Tls\HandshakeCodec;
use Renesans\Quic\Tls\HandshakeMessage;
use Renesans\Quic\Tls\HandshakeType;
use Renesans\Quic\Tls\ServerHello;
use Renesans\Quic\Tls\Tls13Extensions;
use Renesans\Quic\Tls\TlsExtension;
use Renesans\Quic\Tls\X25519;

final class HandshakeMessageTest extends TestCase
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
    public function parsesAndReencodesRfc8448ClientHello(): void
    {
        $wire = self::decodeHex(self::CLIENT_HELLO_HEX);
        $message = HandshakeMessage::decode($wire);
        self::assertSame(HandshakeType::CLIENT_HELLO, $message->type);
        self::assertSame(192, \strlen($message->body));

        $hello = ClientHello::fromMessage($message);
        self::assertSame($wire, $hello->encode());
        self::assertSame([0x1301, 0x1303, 0x1302], $hello->cipherSuites);
        self::assertSame([0x0304], $hello->supportedVersions());
        self::assertSame(
            '99381de560e4bd43d23d8e435a7dbafeb3c06e51c13cae4d5413691e529aaf2c',
            \bin2hex($hello->x25519KeyShare() ?? ''),
        );
        self::assertSame("\0", $hello->compressionMethods);
        self::assertSame('', $hello->sessionId);
    }

    #[Test]
    public function parsesAndReencodesRfc8448ServerHello(): void
    {
        $wire = self::decodeHex(self::SERVER_HELLO_HEX);
        $hello = ServerHello::fromMessage(HandshakeMessage::decode($wire));

        self::assertSame($wire, $hello->encode());
        self::assertSame(0x1301, $hello->cipherSuite);
        self::assertSame(0x0304, $hello->selectedVersion());
        self::assertSame(
            'c9828876112095fe66762bdbf7c672e156d6cc253b833df1dd69b1b04e751f0f',
            \bin2hex($hello->x25519KeyShare() ?? ''),
        );
    }

    #[Test]
    public function buildsParsesAndRoundTripsTls13HandshakeMessages(): void
    {
        $clientKey = X25519::generate();
        $serverKey = X25519::generate();
        $clientHello = new ClientHello(
            random: \str_repeat("\x11", 32),
            sessionId: "\x01\x02",
            extensions: [
                Tls13Extensions::supportedVersionsClient(),
                Tls13Extensions::supportedGroups(),
                Tls13Extensions::keyShareClient($clientKey->publicKey),
                Tls13Extensions::signatureAlgorithms([
                    CertificateVerify::RSA_PSS_RSAE_SHA256,
                    CertificateVerify::ECDSA_SECP256R1_SHA256,
                    CertificateVerify::ED25519,
                ]),
                Tls13Extensions::alpn(['h3']),
                Tls13Extensions::quicTransportParameters("\x00\x01params"),
            ],
        );
        $decodedClient = ClientHello::fromMessage(HandshakeMessage::decode($clientHello->encode()));
        self::assertEquals($clientHello, $decodedClient);
        self::assertSame($clientKey->publicKey, $decodedClient->x25519KeyShare());
        self::assertSame(['h3'], $decodedClient->alpnProtocols());
        self::assertSame("\x00\x01params", $decodedClient->extension(ExtensionType::QUIC_TRANSPORT_PARAMETERS));

        $serverHello = new ServerHello(
            random: \str_repeat("\x22", 32),
            sessionId: "\x01\x02",
            extensions: [
                Tls13Extensions::supportedVersionsServer(),
                Tls13Extensions::keyShareServer($serverKey->publicKey),
            ],
        );
        self::assertEquals($serverHello, ServerHello::fromMessage(HandshakeMessage::decode($serverHello->encode())));

        $encryptedExtensions = new EncryptedExtensions([Tls13Extensions::alpn(['h3'])]);
        $certificate = new CertificateMessage(
            [new CertificateEntry("\x30\x82cert", [new TlsExtension(0x1234, 'entry-ext')])],
            requestContext: '',
        );
        $certificateVerify = new CertificateVerify(CertificateVerify::ECDSA_SECP256R1_SHA256, 'signature-bytes');
        $finished = new Finished(\str_repeat("\xab", 32));

        $wire = $clientHello->encode()
            . $serverHello->encode()
            . $encryptedExtensions->encode()
            . $certificate->encode()
            . $certificateVerify->encode()
            . $finished->encode();
        $messages = HandshakeCodec::decodeAll($wire);

        self::assertCount(6, $messages);
        self::assertSame(HandshakeType::ENCRYPTED_EXTENSIONS, $messages[2]->type);
        self::assertEquals($encryptedExtensions, EncryptedExtensions::fromMessage($messages[2]));
        self::assertSame(['h3'], EncryptedExtensions::fromMessage($messages[2])->alpnProtocols());
        self::assertEquals($certificate, CertificateMessage::fromMessage($messages[3]));
        self::assertEquals($certificateVerify, CertificateVerify::fromMessage($messages[4]));
        self::assertEquals($finished, Finished::fromMessage($messages[5]));
    }

    #[Test]
    public function buildsCertificateVerifySigningContentAndRejectsBadHash(): void
    {
        $hash = \str_repeat("\x42", 32);
        $server = CertificateVerify::signingContent($hash);
        $client = CertificateVerify::signingContent($hash, false);

        self::assertSame(64, \strspn($server, ' '));
        self::assertStringStartsWith("TLS 1.3, server CertificateVerify\0", \substr($server, 64));
        self::assertStringStartsWith("TLS 1.3, client CertificateVerify\0", \substr($client, 64));
        self::assertStringEndsWith($hash, $server);

        $this->expectException(\InvalidArgumentException::class);
        CertificateVerify::signingContent('short');
    }

    #[Test]
    public function rejectsMalformedHandshakeAndExtensionStructures(): void
    {
        self::assertSame([], HandshakeCodec::decodeAll(''));

        foreach ([
            "\x01\x00",
            "\x01\x00\x00\x05abc",
            "\xff\x00\x00\x00",
            "\x01\x00\x00\x01",
        ] as $invalid) {
            try {
                HandshakeCodec::decodeAll($invalid);
                self::fail('Invalid handshake bytes must fail: ' . \bin2hex($invalid));
            } catch (QuicException|\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        foreach (["\x00\x01", "\x00\x01\x00\x05ab", "\x00\x01\x00\x00\x00\x05"] as $invalid) {
            try {
                \Renesans\Quic\Tls\ExtensionCodec::decodeAll($invalid);
                self::fail('Invalid extensions must fail');
            } catch (QuicException) {
                $this->addToAssertionCount(1);
            }
        }

        try {
            new ClientHello('short');
            self::fail('Short random must fail');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            new Finished('short');
            self::fail('Short Finished data must fail');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function extensionHelpersValidateAndParseValues(): void
    {
        $key = \str_repeat("\x55", 32);
        $share = Tls13Extensions::keyShareClient($key);
        self::assertSame($key, Tls13Extensions::parseClientX25519KeyShare($share->data));

        $serverShare = Tls13Extensions::keyShareServer($key);
        self::assertSame($key, Tls13Extensions::parseServerX25519KeyShare($serverShare->data));

        $otherGroup = new TlsExtension(ExtensionType::KEY_SHARE, \pack('n', 0x0017) . \pack('n', 32) . $key);
        self::assertNull(Tls13Extensions::parseServerX25519KeyShare($otherGroup->data));

        self::assertSame([0x0304], Tls13Extensions::parseClientSupportedVersions(Tls13Extensions::supportedVersionsClient()->data));
        self::assertSame(0x0304, Tls13Extensions::parseServerSupportedVersion(Tls13Extensions::supportedVersionsServer()->data));
        self::assertSame(['h3'], Tls13Extensions::parseAlpn(Tls13Extensions::alpn(['h3'])->data));

        foreach ([
            static fn () => Tls13Extensions::keyShareClient('short'),
            static fn () => Tls13Extensions::keyShareServer('short'),
            static fn () => Tls13Extensions::alpn([]),
            static fn () => Tls13Extensions::alpn(['']),
        ] as $callable) {
            try {
                $callable();
                self::fail('Invalid extension input must fail');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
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
