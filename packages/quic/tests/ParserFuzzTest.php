<?php

declare(strict_types=1);

namespace Renesans\Quic\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Quic\ConnectionId;
use Renesans\Quic\Frame\AckFrame;
use Renesans\Quic\Frame\ConnectionCloseFrame;
use Renesans\Quic\Frame\CryptoFrame;
use Renesans\Quic\Frame\MaxDataFrame;
use Renesans\Quic\Frame\MaxStreamDataFrame;
use Renesans\Quic\Frame\PingFrame;
use Renesans\Quic\Frame\StreamFrame;
use Renesans\Quic\FrameCodec;
use Renesans\Quic\Http3\Capsule;
use Renesans\Quic\Http3\CapsuleCodec;
use Renesans\Quic\Http3\CapsuleDecoder;
use Renesans\Quic\Http3\Http3Exception;
use Renesans\Quic\Http3\Http3Frame;
use Renesans\Quic\Http3\Http3FrameCodec;
use Renesans\Quic\Http3\Http3FrameParser;
use Renesans\Quic\Http3\Http3FrameType;
use Renesans\Quic\Http3\Http3Settings;
use Renesans\Quic\Http3\QPack;
use Renesans\Quic\Http3\QPackBlockedException;
use Renesans\Quic\Http3\QPackDecoder;
use Renesans\Quic\Http3\QPackHuffman;
use Renesans\Quic\Packet\HandshakePacket;
use Renesans\Quic\Packet\InitialPacket;
use Renesans\Quic\PacketCodec;
use Renesans\Quic\QuicException;
use Renesans\Quic\Tls\ClientHello;
use Renesans\Quic\Tls\ExtensionType;
use Renesans\Quic\Tls\HandshakeCodec;
use Renesans\Quic\Tls\HandshakeMessage;
use Renesans\Quic\Tls\Internal\CertificateData;
use Renesans\Quic\Tls\Internal\CertificateRevocationList;
use Renesans\Quic\Tls\Internal\Der;
use Renesans\Quic\Tls\Internal\OcspResponse;
use Renesans\Quic\Tls\ServerHello;
use Renesans\Quic\Tls\Tls13Extensions;
use Renesans\Quic\Tls\TlsExtension;
use Renesans\Quic\Tls\X509;
use Renesans\Quic\Transport\TransportParameters;
use Renesans\Quic\VarInt;

final class ParserFuzzTest extends TestCase
{
    private const int ITERATIONS = 80;

    private const int MAX_INPUT = 64;

    #[Test]
    public function varIntBoundsRoundtripAndRandomInputs(): void
    {
        $values = [0, 1, 0x3F, 0x40, 0x3FFF, 0x4000, 0x3FFF_FFFF, 0x4000_0000, VarInt::MAX];

        foreach ($values as $value) {
            $wire = VarInt::encode($value);
            $offset = 0;
            self::assertSame($value, VarInt::decode($wire, $offset));
            self::assertSame(\strlen($wire), $offset);
            self::assertSame(['value' => $value, 'next' => \strlen($wire)], VarInt::decodeAt($wire, 0));

            for ($prefix = 0; $prefix < \strlen($wire); $prefix++) {
                $offset = 0;

                try {
                    VarInt::decode(\substr($wire, 0, $prefix), $offset);
                    self::fail('Truncated varint must fail');
                } catch (QuicException) {
                    self::assertSame(0, $offset);
                }
            }
        }

        foreach ([-1, VarInt::MAX + 1] as $invalid) {
            try {
                VarInt::encode($invalid);
                self::fail('Out-of-range varint must fail');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $state = 0x1357_9BDF;

        for ($i = 0; $i < self::ITERATIONS; $i++) {
            $input = self::randomBytes($state, self::MAX_INPUT);
            $this->fuzz("varint", static function () use ($input): void {
                $offset = 0;

                while ($offset < \strlen($input)) {
                    VarInt::decode($input, $offset);
                }
            });
        }
    }

    #[Test]
    public function frameCodecFuzzRoundtripAndPrefixTruncation(): void
    {
        $valid = [
            new PingFrame(),
            new MaxDataFrame(1000),
            new MaxStreamDataFrame(4, 2048),
            new CryptoFrame(0x400, 'hello'),
            new StreamFrame(4, 0, 'payload', true),
            new ConnectionCloseFrame(7, 0x06, 'bye'),
            new AckFrame(120, 25, 5, [['gap' => 2, 'length' => 3]]),
        ];
        $wire = '';

        foreach ($valid as $frame) {
            $encoded = FrameCodec::encode($frame);
            self::assertEquals($frame, FrameCodec::decode($encoded));
            $wire .= $encoded;
        }

        self::assertCount(\count($valid), FrameCodec::decodeAll($wire));

        for ($prefix = 0; $prefix <= \strlen($wire); $prefix++) {
            $this->fuzz("frame prefix $prefix", static function () use ($wire, $prefix): void {
                FrameCodec::decodeAll(\substr($wire, 0, $prefix));
            });
        }

        $state = 0x2468_ACE0;

        for ($i = 0; $i < self::ITERATIONS; $i++) {
            $input = self::mutate($wire, $state);

            $this->fuzz("frame random $i", static function () use ($input): void {
                FrameCodec::decodeAll($input);
            });
            $this->fuzz("frame single $i", static function () use ($input): void {
                $offset = 0;

                if ($input !== '') {
                    FrameCodec::decode($input, $offset);
                }
            });
        }
    }

    #[Test]
    public function packetCodecFuzzRoundtripAndTruncation(): void
    {
        $dcid = new ConnectionId("\x01\x02\x03\x04");
        $scid = new ConnectionId("\x05\x06");
        $initial = new InitialPacket(PacketCodec::VERSION_1, $dcid, $scid, payload: 'crypto-0');
        $handshake = new HandshakePacket(
            PacketCodec::VERSION_1,
            $dcid,
            $scid,
            packetNumber: 0x1234,
            payload: 'crypto-1',
            packetNumberLength: 2,
        );
        $wire = PacketCodec::encode($initial) . PacketCodec::encode($handshake);
        $packets = PacketCodec::decodeDatagram($wire, $dcid->length());
        self::assertCount(2, $packets);
        self::assertEquals($initial, $packets[0]);
        self::assertEquals($handshake, $packets[1]);

        for ($prefix = 0; $prefix < \strlen($wire); $prefix++) {
            $input = \substr($wire, 0, $prefix);
            $this->fuzz("packet prefix $prefix", static function () use ($input, $dcid): void {
                PacketCodec::decodeDatagram($input, $dcid->length());
            });
        }

        $state = 0x1020_3040;

        for ($i = 0; $i < self::ITERATIONS; $i++) {
            $input = self::mutate($wire, $state);
            $shortId = self::nextInt($state, 9);

            $this->fuzz("packet datagram $i", static function () use ($input, $shortId): void {
                PacketCodec::decodeDatagram($input, $shortId);
            });
            $this->fuzz("packet single $i", static function () use ($input, $shortId): void {
                $offset = 0;

                if ($input !== '') {
                    PacketCodec::decode($input, $offset, $shortId);
                }
            });
        }
    }

    #[Test]
    public function transportParametersFuzzAndTruncation(): void
    {
        $parameters = new TransportParameters(
            originalDestinationConnectionId: new ConnectionId('orig'),
            maxIdleTimeout: 30000,
            statelessResetToken: \str_repeat("\xAB", 16),
            maxUdpPayloadSize: 1200,
            initialMaxData: 1_000_000,
            initialMaxStreamsBidi: 10,
            initialMaxStreamsUni: 20,
            initialSourceConnectionId: new ConnectionId('local'),
            maxDatagramFrameSize: 65_527,
        );
        $wire = $parameters->encode();
        $decoded = TransportParameters::decode($wire);
        self::assertSame(1_000_000, $decoded->initialMaxData);
        self::assertSame(65_527, $decoded->maxDatagramFrameSize);

        for ($prefix = 0; $prefix < \strlen($wire); $prefix++) {
            $input = \substr($wire, 0, $prefix);
            $this->fuzz("transport prefix $prefix", static function () use ($input): void {
                TransportParameters::decode($input);
            });
        }

        $state = 0x5050_5050;

        for ($i = 0; $i < self::ITERATIONS; $i++) {
            $input = self::mutate($wire, $state);
            $this->fuzz("transport random $i", static function () use ($input): void {
                TransportParameters::decode($input);
            });
        }
    }

    #[Test]
    public function handshakeClientHelloAndServerHelloFuzzRoundtripAndTruncation(): void
    {
        $clientHello = new ClientHello(
            random: \str_repeat("\x11", 32),
            sessionId: "\x01\x02",
            extensions: [
                Tls13Extensions::supportedVersionsClient(),
                Tls13Extensions::supportedGroups(),
                Tls13Extensions::alpn(['h3']),
                Tls13Extensions::quicTransportParameters("\x00\x01params"),
            ],
        );
        $serverHello = new ServerHello(
            random: \str_repeat("\x22", 32),
            sessionId: "\x01\x02",
            extensions: [
                Tls13Extensions::supportedVersionsServer(),
                Tls13Extensions::keyShareServer(\str_repeat("\x33", 32)),
            ],
        );
        $wire = $clientHello->encode() . $serverHello->encode();
        $messages = HandshakeCodec::decodeAll($wire);
        self::assertCount(2, $messages);
        self::assertEquals($clientHello, ClientHello::fromMessage($messages[0]));
        self::assertEquals($serverHello, ServerHello::fromMessage($messages[1]));
        self::assertEquals($messages[0], HandshakeMessage::decode($clientHello->encode()));

        for ($prefix = 0; $prefix < \strlen($wire); $prefix++) {
            $input = \substr($wire, 0, $prefix);
            $this->fuzz("handshake prefix $prefix", static function () use ($input): void {
                HandshakeCodec::decodeAll($input);
            });
        }

        $state = 0x0A0B_0C0D;

        for ($i = 0; $i < self::ITERATIONS; $i++) {
            $input = self::mutate($wire, $state);
            $this->fuzz("handshake random $i", static function () use ($input): void {
                HandshakeCodec::decodeAll($input);
            });
            $this->fuzz("client hello body $i", static function () use ($input): void {
                ClientHello::decodeBody($input);
            });
            $this->fuzz("server hello body $i", static function () use ($input): void {
                ServerHello::decodeBody($input);
            });
        }
    }

    #[Test]
    public function qpackAndHuffmanFuzzRoundtripAndTruncation(): void
    {
        $headers = [
            [':method', 'GET'],
            [':path', '/items/' . \str_repeat('x', 50)],
            ['x-custom', 'www.example.com'],
            ['priority', 'u=2, i'],
        ];

        foreach ([true, false] as $huffman) {
            $block = QPack::encode($headers, $huffman);
            self::assertSame($headers, QPack::decode($block));

            for ($prefix = 0; $prefix < \strlen($block); $prefix++) {
                $input = \substr($block, 0, $prefix);
                $this->fuzz("qpack prefix $prefix", static function () use ($input): void {
                    QPack::decode($input);
                });
            }
        }

        $huffmanWire = QPackHuffman::encode('www.example.com');
        self::assertSame('www.example.com', QPackHuffman::decode($huffmanWire));

        for ($prefix = 0; $prefix < \strlen($huffmanWire); $prefix++) {
            $input = \substr($huffmanWire, 0, $prefix);
            $this->fuzz("huffman prefix $prefix", static function () use ($input): void {
                QPackHuffman::decode($input);
            });
        }

        $state = 0x7777_1111;

        for ($i = 0; $i < self::ITERATIONS; $i++) {
            $input = self::randomBytes($state, self::MAX_INPUT);
            $this->fuzz("qpack random $i", static function () use ($input): void {
                QPack::decode($input);
            });
            $this->fuzz("huffman random $i", static function () use ($input): void {
                QPackHuffman::decode($input);
            });
            $this->fuzz("qpack decoder random $i", static function () use ($input): void {
                $decoder = new QPackDecoder(4096);
                $decoder->feedEncoderStream($input);
                $decoder->decode($input, 0);
            });
        }
    }

    #[Test]
    public function capsuledAndHttp3FrameParserFuzz(): void
    {
        $capsule = new Capsule(0x1A2B, 'capsule-value');
        $wire = CapsuleCodec::encode($capsule);
        $offset = 0;
        $decoded = CapsuleCodec::decodeFrom($wire, $offset);
        self::assertNotNull($decoded);
        self::assertSame($capsule->type, $decoded->type);
        self::assertSame($capsule->value, $decoded->value);
        self::assertSame(\strlen($wire), $offset);

        for ($prefix = 0; $prefix < \strlen($wire); $prefix++) {
            $input = \substr($wire, 0, $prefix);
            $this->fuzz("capsule prefix $prefix", static function () use ($input): void {
                $offset = 0;
                CapsuleCodec::decodeFrom($input, $offset);
            });
        }

        $frame = new Http3Frame(Http3FrameType::DATA, 'frame-body');
        $frameWire = Http3FrameCodec::encode($frame);
        self::assertEquals($frame, Http3FrameCodec::decode($frameWire));

        for ($prefix = 0; $prefix < \strlen($frameWire); $prefix++) {
            $input = \substr($frameWire, 0, $prefix);
            $this->fuzz("h3 frame prefix $prefix", static function () use ($input): void {
                Http3FrameCodec::decode($input);
            });
        }

        $state = 0x3141_5926;

        for ($i = 0; $i < self::ITERATIONS; $i++) {
            $input = self::randomBytes($state, self::MAX_INPUT);
            $this->fuzz("capsule random $i", static function () use ($input): void {
                $offset = 0;
                $parser = new CapsuleDecoder();

                while ($offset < \strlen($input)) {
                    $parser->push($input);
                    break;
                }

                CapsuleCodec::decodeOne($input);
            });
            $this->fuzz("h3 frames random $i", static function () use ($input): void {
                Http3FrameCodec::decode($input);
                $parser = new Http3FrameParser();
                $parser->push($input);
            });
            $this->fuzz("h3 settings random $i", static function () use ($input): void {
                Http3Settings::decode($input);
            });
        }
    }

    #[Test]
    public function derX509CrlAndOcspParsersFuzzAndTruncation(): void
    {
        // DER SEQUENCE { INTEGER 5, OCTET STRING "abc" }
        $validDer = "\x30\x08\x02\x01\x05\x04\x03abc";
        $offset = 0;
        $node = Der::read($validDer, $offset);
        self::assertSame(0x30, $node['tag']);
        self::assertSame($validDer, $node['raw']);
        self::assertCount(2, Der::children($node['value']));

        for ($prefix = 0; $prefix <= \strlen($validDer); $prefix++) {
            $input = \substr($validDer, 0, $prefix);
            $this->fuzz("der prefix $prefix", static function () use ($input): void {
                $offset = 0;
                $root = Der::read($input, $offset);
                Der::children($root['value']);
                Der::decodeOid($root['value']);
                Der::decodeUnsignedInt($root['value']);
            });
        }

        $this->fuzz("x509 empty pem", static function (): void {
            X509::derFromPem('not a pem');
        });

        $state = 0x0D0E_0F10;

        for ($i = 0; $i < self::ITERATIONS; $i++) {
            $input = self::randomBytes($state, self::MAX_INPUT);
            $this->fuzz("der random $i", static function () use ($input): void {
                $offset = 0;

                if ($input !== '') {
                    $root = Der::read($input, $offset);
                    Der::children($root['value']);
                    Der::decodeOid($root['value']);
                    Der::decodeUnsignedInt($root['value']);
                }

                Der::parseTime(0x17, $input);
                Der::parseTime(0x18, $input);
            });
            $this->fuzz("crl random $i", static function () use ($input): void {
                CertificateRevocationList::fromDer($input);
            });
            $this->fuzz("ocsp random $i", static function () use ($input): void {
                OcspResponse::fromDer($input);
            });
            $this->fuzz("certificate data random $i", static function () use ($input): void {
                CertificateData::fromDer($input);
            });
            $this->fuzz("x509 random pem $i", static function () use ($input): void {
                $encoded = \base64_encode($input);
                X509::derFromPem("-----BEGIN CERTIFICATE-----\n{$encoded}\n-----END CERTIFICATE-----");
            });
        }

        $this->fuzz("x509 pem roundtrip", static function (): void {
            $der = "\x30\x00";
            self::assertSame($der, X509::derFromPem(X509::pemFromDer($der)));
        });

        $this->fuzz("der oid/unsigned/time valid", static function (): void {
            self::assertSame('1.2.840.113549', Der::decodeOid("\x2a\x86\x48\x86\xf7\x0d"));
            self::assertSame(255, Der::decodeUnsignedInt("\x00\xff"));
            self::assertSame(0, Der::parseTime(0x17, '700101000000Z'));
            self::assertSame(0, Der::parseTime(0x18, '19700101000000Z'));
        });
    }

    #[Test]
    public function extensionAndTruncatedValidEncodingRoundtrips(): void
    {
        $extensions = [
            new TlsExtension(ExtensionType::ALPN, "\x00\x02h3"),
            new TlsExtension(ExtensionType::SUPPORTED_VERSIONS, "\x02\x03\x04"),
        ];
        $wire = \Renesans\Quic\Tls\ExtensionCodec::encodeAll($extensions);
        $decoded = \Renesans\Quic\Tls\ExtensionCodec::decodeAll($wire);
        self::assertEquals($extensions, $decoded);

        for ($prefix = 0; $prefix < \strlen($wire); $prefix++) {
            $input = \substr($wire, 0, $prefix);
            $this->fuzz("extension prefix $prefix", static function () use ($input): void {
                \Renesans\Quic\Tls\ExtensionCodec::decodeAll($input);
            });
        }
    }

    private function fuzz(string $label, callable $operation): void
    {
        try {
            $operation();
        } catch (QuicException|Http3Exception|QPackBlockedException|InvalidArgumentException) {
            $this->addToAssertionCount(1);
        } catch (\Throwable $throwable) {
            self::fail($label . ': unexpected ' . $throwable::class . ': ' . $throwable->getMessage());
        }
    }

    private static function randomBytes(int &$state, int $maxLength): string
    {
        $length = self::nextInt($state, $maxLength + 1);
        $bytes = '';

        for ($i = 0; $i < $length; $i++) {
            $bytes .= \chr(self::nextInt($state, 256) & 0xFF);
        }

        return $bytes;
    }

    private static function mutate(string $valid, int &$state): string
    {
        $input = $valid;
        $operations = 1 + self::nextInt($state, 3);

        for ($i = 0; $i < $operations; $i++) {
            $length = \strlen($input);

            if ($length === 0) {
                $input = self::randomBytes($state, 8);

                continue;
            }

            $kind = self::nextInt($state, 4);

            if ($kind === 0) {
                $position = self::nextInt($state, $length);
                $input[$position] = \chr(self::nextInt($state, 256) & 0xFF);
            } elseif ($kind === 1) {
                $input = \substr($input, 0, self::nextInt($state, $length));
            } elseif ($kind === 2) {
                $position = self::nextInt($state, $length + 1);
                $input = \substr($input, 0, $position) . self::randomBytes($state, 4) . \substr($input, $position);
            } else {
                $input .= self::randomBytes($state, 4);
            }
        }

        return $input;
    }

    private static function nextInt(int &$state, int $max): int
    {
        $state = ($state * 1_103_515_245 + 12_345) & 0x7FFF_FFFF;

        return $max <= 0 ? 0 : $state % $max;
    }
}
