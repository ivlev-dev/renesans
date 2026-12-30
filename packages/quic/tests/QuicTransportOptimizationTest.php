<?php

declare(strict_types=1);

namespace Renesans\Quic\Tests;

use OpenSSLAsymmetricKey;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Quic\ConnectionId;
use Renesans\Quic\Crypto\InitialSecrets;
use Renesans\Quic\Crypto\PacketCipher;
use Renesans\Quic\Crypto\PacketKeys;
use Renesans\Quic\Frame\AckEcnCounts;
use Renesans\Quic\Frame\AckFrame;
use Renesans\Quic\Frame\ConnectionCloseFrame;
use Renesans\Quic\Frame\CryptoFrame;
use Renesans\Quic\Frame\DataBlockedFrame;
use Renesans\Quic\Frame\DatagramFrame;
use Renesans\Quic\Frame\HandshakeDoneFrame;
use Renesans\Quic\Frame\MaxDataFrame;
use Renesans\Quic\Frame\MaxStreamDataFrame;
use Renesans\Quic\Frame\MaxStreamsFrame;
use Renesans\Quic\Frame\NewConnectionIdFrame;
use Renesans\Quic\Frame\NewTokenFrame;
use Renesans\Quic\Frame\PaddingFrame;
use Renesans\Quic\Frame\PathChallengeFrame;
use Renesans\Quic\Frame\PathResponseFrame;
use Renesans\Quic\Frame\PingFrame;
use Renesans\Quic\Frame\ResetStreamAtFrame;
use Renesans\Quic\Frame\ResetStreamFrame;
use Renesans\Quic\Frame\RetireConnectionIdFrame;
use Renesans\Quic\Frame\StopSendingFrame;
use Renesans\Quic\Frame\StreamDataBlockedFrame;
use Renesans\Quic\Frame\StreamFrame;
use Renesans\Quic\Frame\StreamsBlockedFrame;
use Renesans\Quic\FrameCodec;
use Renesans\Quic\Http3\Capsule;
use Renesans\Quic\Http3\CapsuleCodec;
use Renesans\Quic\Http3\CapsuleDecoder;
use Renesans\Quic\Http3\Http3Connection;
use Renesans\Quic\Http3\Http3Exception;
use Renesans\Quic\Http3\Http3Priority;
use Renesans\Quic\Http3\Http3Request;
use Renesans\Quic\Http3\Internal\Http3WriteScheduler;
use Renesans\Quic\Internal\ConnectionSendScheduler;
use Renesans\Quic\Packet\LongPacketType;
use Renesans\Quic\PacketCodec;
use Renesans\Quic\QuicConnection;
use Renesans\Quic\QuicException;
use Renesans\Quic\QuicServer;
use Renesans\Quic\WebTransport\WebTransportCapsule;
use Renesans\Quic\WebTransport\WebTransportSession;
use Renesans\Quic\WebTransport\WebTransportStream;
use Renesans\Server\UdpSocket;
use Time\Duration;

final class QuicTransportOptimizationTest extends TestCase
{
    #[Test]
    public function packetCipherProtectionMatchesReferenceWireBytes(): void
    {
        $keys = InitialSecrets::derive(ConnectionId::fromHex('8394c8f03e515708'))->clientKeys();
        $destination = ConnectionId::fromHex('8394c8f03e515708');
        $source = ConnectionId::fromHex('f067a5502a4262b5');
        $payload = \str_repeat("\xA5", 64);

        foreach ([1, 2, 3, 4] as $packetNumberLength) {
            $packetNumber = $packetNumberLength;
            $initialHeader = PacketCodec::longHeaderBytes(
                LongPacketType::Initial,
                PacketCodec::VERSION_1,
                $destination,
                $source,
                '',
                $packetNumber,
                $packetNumberLength,
                \strlen($payload) + 16,
            );
            self::assertSame(
                self::referenceProtect($initialHeader, $payload, $packetNumber, $packetNumberLength, true, $keys),
                PacketCipher::protectRaw($initialHeader, $payload, $packetNumber, $packetNumberLength, true, $keys),
            );
            $handshakeHeader = PacketCodec::longHeaderBytes(
                LongPacketType::Handshake,
                PacketCodec::VERSION_1,
                $destination,
                $source,
                null,
                $packetNumber,
                $packetNumberLength,
                \strlen($payload) + 16,
            );
            self::assertSame(
                self::referenceProtect($handshakeHeader, $payload, $packetNumber, $packetNumberLength, true, $keys),
                PacketCipher::protectRaw($handshakeHeader, $payload, $packetNumber, $packetNumberLength, true, $keys),
            );
            $shortHeader = PacketCodec::shortHeaderBytesFor(
                $destination,
                $packetNumber,
                $packetNumberLength,
                true,
                true,
                0,
            );
            $protected = PacketCipher::protectRaw($shortHeader, $payload, $packetNumber, $packetNumberLength, false, $keys);
            self::assertSame(
                self::referenceProtect($shortHeader, $payload, $packetNumber, $packetNumberLength, false, $keys),
                $protected,
            );
            $opened = PacketCipher::openRaw($protected, $keys, $destination->length());
            self::assertSame($payload, $opened['payload']);
            self::assertSame($packetNumber, $opened['packetNumber']);
            self::assertTrue($opened['keyPhase']);
            self::assertSame(0, $opened['reservedBits']);
        }
    }

    #[Test]
    public function packetCipherProtectsAllPacketNumberLengthsAndShortPayloads(): void
    {
        $keys = InitialSecrets::derive(ConnectionId::fromHex('8394c8f03e515708'))->clientKeys();
        $destination = ConnectionId::fromHex('8394c8f03e515708');
        $header = PacketCodec::shortHeaderBytesFor($destination, 7, 4);
        $protected = PacketCipher::protectRaw($header, '', 7, 4, false, $keys);
        $opened = PacketCipher::openRaw($protected, $keys, $destination->length());
        self::assertSame('', $opened['payload']);
        self::assertSame(7, $opened['packetNumber']);

        $headerOne = PacketCodec::shortHeaderBytesFor($destination, 7, 1);

        try {
            PacketCipher::protectRaw($headerOne, '', 7, 1, false, $keys);
            self::fail('Packet shorter than header protection sample must be rejected');
        } catch (QuicException $exception) {
            self::assertSame('QUIC packet is too short for header protection sample; pad the payload', $exception->getMessage());
        }
    }

    #[Test]
    public function frameCodecEncodedSizeMatchesEncodedLengthWithoutEncodingPayload(): void
    {
        $frames = [
            new CryptoFrame(0, 'crypto-data'),
            new CryptoFrame(100_000, ''),
            new StreamFrame(4, 0, 'payload', true, true),
            new StreamFrame(4000, 100_000, \str_repeat('x', 300), false, false),
            new AckFrame(10, 3, 2, [['gap' => 0, 'length' => 1], ['gap' => 5, 'length' => 7]], new AckEcnCounts(1, 2, 3)),
            new PaddingFrame(42),
            new DatagramFrame('datagram', true),
            new DatagramFrame(\str_repeat('y', 64), false),
            new PingFrame(),
            new MaxDataFrame(123_456),
            new MaxStreamDataFrame(4, 65_536),
            new MaxStreamsFrame(100, true),
            new MaxStreamsFrame(100, false),
            new HandshakeDoneFrame(),
            new ResetStreamFrame(4, 7, 1000),
            new ResetStreamAtFrame(4, 7, 1000, 500),
            new StopSendingFrame(4, 7),
            new NewTokenFrame('token'),
            new DataBlockedFrame(50),
            new StreamDataBlockedFrame(4, 50),
            new StreamsBlockedFrame(80, true),
            new StreamsBlockedFrame(80, false),
            new NewConnectionIdFrame(1, 0, new ConnectionId('12345678'), \str_repeat("\x11", 16)),
            new RetireConnectionIdFrame(9),
            new PathChallengeFrame('abcdefgh'),
            new PathResponseFrame('abcdefgh'),
            new ConnectionCloseFrame(1, 0, 'reason', false),
            new ConnectionCloseFrame(1, 0, 'reason', true),
        ];

        foreach ($frames as $frame) {
            self::assertSame(\strlen(FrameCodec::encode($frame)), FrameCodec::encodedSize($frame), $frame::class);
        }
    }

    #[Test]
    public function sendSchedulerPreservesPriorityOrderAcrossManyDequeuesAndDropLevel(): void
    {
        $scheduler = new ConnectionSendScheduler();
        $scheduler->setPriority(4, 7, false);
        $scheduler->setPriority(8, 0, false);
        $scheduler->setPriority(12, 0, true);
        $scheduler->setPriority(16, 0, true);
        $scheduler->setPriority(20, 3, false);
        $expected = [];

        for ($index = 0; $index < 20; $index++) {
            $scheduler->enqueue(2, [new StreamFrame(4, $index * 1000, 'low')]);
        }

        $scheduler->enqueue(0, [new PingFrame()]);
        $expected[] = 0;

        foreach ([16, 12, 16, 12, 8, 8] as $streamId) {
            $scheduler->enqueue(2, [new StreamFrame($streamId, 0, 'data')]);
        }

        for ($index = 0; $index < 20; $index++) {
            $scheduler->enqueue(3, [new StreamFrame(20, $index * 1000, 'default')]);
        }

        self::assertSame(
            [8, 8, 16, 12, 16, 12, 20],
            \array_slice($scheduler->pendingStreamOrder(), 0, 7),
        );
        $scheduler->dropLevel(3);
        self::assertSame(27, $scheduler->count());
        self::assertSame(
            [8, 8, 16, 12, 16, 12, 4],
            \array_slice($scheduler->pendingStreamOrder(), 0, 7),
        );

        $seen = [];

        while (($head = $scheduler->peek()) !== null) {
            foreach ($head['frames'] as $frame) {
                if ($frame instanceof StreamFrame) {
                    $seen[] = $frame->streamId;
                    break;
                }
            }

            $scheduler->dequeue();
        }

        self::assertSame(0, $scheduler->count());
        self::assertTrue($scheduler->isEmpty());
        self::assertCount(26, $seen);
        self::assertSame([8, 8, 16, 12, 16, 12], \array_slice($seen, 0, 6));
        self::assertSame(\array_fill(0, 20, 4), \array_slice($seen, 6));

        $scheduler->setPriority(12, 0, true);
        self::assertSame(['urgency' => 0, 'incremental' => true], $scheduler->priority(12));
    }

    #[Test]
    public function writeSchedulerOrdersLazilyStablyAndUpdatesPendingPriorities(): void
    {
        $writes = new Http3WriteScheduler();
        $writes->setPriority(4, new Http3Priority(0, true));
        $writes->setPriority(8, new Http3Priority(0, false));
        $writes->setPriority(12, new Http3Priority(5, false));
        $writes->setPriority(16, new Http3Priority(0, true));

        for ($index = 0; $index < 50; $index++) {
            $writes->queue(($index % 5) * 4, 'chunk-' . $index, $index === 49);
        }

        $expected = [
            ...\array_fill(0, 10, 8),
            ...\array_merge(...\array_fill(0, 10, [4, 16])),
            ...\array_fill(0, 10, 0),
            ...\array_fill(0, 10, 12),
        ];
        $ids = $writes->pendingStreamIds();
        self::assertSame($expected, $ids);
        self::assertSame(50, \count($writes->drain()));
        self::assertSame([], $writes->pendingStreamIds());

        $writes->queue(8, 'a', false);
        $writes->queue(12, 'b', false);
        $writes->queue(8, 'c', false);
        self::assertSame([8, 8, 12], $writes->pendingStreamIds());

        $writes->setPriority(8, new Http3Priority(7, false));
        self::assertSame([12, 8, 8], $writes->pendingStreamIds());
        self::assertSame([12, 8, 8], \array_column($writes->drain(), 'streamId'));
    }

    #[Test]
    public function capsuleDecoderHandlesFragmentedHeadersAndLargeValuesWithoutLoss(): void
    {
        $payload = \str_repeat('a', 70_000) . \str_repeat('b', 30_000);
        $wire = CapsuleCodec::encode(new Capsule(0x12345678, $payload)) . CapsuleCodec::encode(new Capsule(0x01, 'tail'));
        $decoder = new CapsuleDecoder();
        $decoded = [];

        foreach (\str_split($wire, 1024) as $chunk) {
            foreach ($decoder->pushDetailed($chunk) as $entry) {
                $decoded[] = $entry;
            }
        }

        self::assertSame(0, $decoder->bufferedBytes());
        self::assertCount(2, $decoded);
        self::assertSame(0x12345678, $decoded[0]['capsule']->type);
        self::assertSame($payload, $decoded[0]['capsule']->value);
        self::assertSame(\strlen(CapsuleCodec::encode(new Capsule(0x12345678, $payload))), $decoded[0]['bytes']);
        self::assertSame('tail', $decoded[1]['capsule']->value);
        self::assertSame(\strlen(CapsuleCodec::encode(new Capsule(0x01, 'tail'))), $decoded[1]['bytes']);

        $byteDecoder = new CapsuleDecoder();
        $split = CapsuleCodec::encode(new Capsule(0x03E8, 'value'));
        $result = [];
        $bytes = 0;

        for ($index = 0; $index < \strlen($split) - 1; $index++) {
            self::assertSame([], $byteDecoder->push($split[$index]));
            self::assertSame($index + 1, $byteDecoder->bufferedBytes());
        }

        $result = $byteDecoder->push($split[\strlen($split) - 1]);
        self::assertCount(1, $result);
        self::assertSame('value', $result[0]->value);
        self::assertSame(0, $byteDecoder->bufferedBytes());
        self::assertSame([], $byteDecoder->push(''));
    }

    #[Test]
    public function capsuleDecoderEnforcesLimitsAndClearsStateOnErrors(): void
    {
        $decoder = new CapsuleDecoder(64);
        $oversized = CapsuleCodec::encode(new Capsule(WebTransportCapsule::MAX_DATA, \str_repeat('x', 65)));
        $first = \substr($oversized, 0, 3);

        try {
            $decoder->push($first);
            $decoder->push(\substr($oversized, 3));
            self::fail('Oversized fragmented capsule must be rejected');
        } catch (Http3Exception $exception) {
            self::assertSame('Capsule length exceeds maximum allowed size', $exception->getMessage());
            self::assertSame(0, $decoder->bufferedBytes());
        }

        $valid = CapsuleCodec::encode(new Capsule(0x02, 'ok'));
        self::assertSame('ok', $decoder->push($valid)[0]->value);

        $decoder->reset();
        self::assertSame(0, $decoder->bufferedBytes());
    }

    #[Test]
    public function webTransportCombinesStreamHeaderAndFirstWriteIntoOneDatagram(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $clientQuic = QuicConnection::client(insecure: true);
        $serverQuic = QuicConnection::server($certificatePem, $privateKey);
        $server = new Http3Connection($serverQuic, true);
        $client = new Http3Connection($clientQuic, false);
        $serverSession = null;
        $serverStreamData = [];
        $server->onRequest(static function (Http3Request $request) use ($server, &$serverSession, &$serverStreamData): void {
            $serverSession = $server->acceptWebTransport($request);
            $serverSession->onStream(static function (WebTransportStream $stream) use (&$serverStreamData): void {
                $stream->onData(static function (string $data, bool $fin) use (&$serverStreamData): void {
                    $serverStreamData[] = [$data, $fin];
                });
            });
        });
        $this->pump($clientQuic, $serverQuic, $clientQuic->start());
        $session = $client->openWebTransportSession('localhost', '/wt');
        $this->pump($clientQuic, $serverQuic);
        self::assertTrue($session->isEstablished());
        self::assertInstanceOf(WebTransportSession::class, $serverSession);

        $stream = $session->openBidirectionalStream();
        $stream->write('payload', true);
        $datagrams = $clientQuic->flush();
        self::assertCount(1, $datagrams);

        foreach ($datagrams as $datagram) {
            $outgoing = $serverQuic->receiveDatagram($datagram);

            foreach ($outgoing as $wire) {
                $clientQuic->receiveDatagram($wire);
            }
        }

        $this->pump($clientQuic, $serverQuic);
        self::assertSame([['payload', true]], $serverStreamData);
        self::assertSame(10, $stream->reliableSize());

        $uni = $session->openUnidirectionalStream();
        $uni->write('one-way', true);
        $uniDatagrams = $clientQuic->flush();
        self::assertCount(1, $uniDatagrams);
        $this->pump($clientQuic, $serverQuic, $uniDatagrams);
        self::assertContains(['one-way', true], $serverStreamData);
    }

    #[Test]
    public function serverPrunesStaleUnvalidatedConnectionAfterTtlWithThrottledDatagrams(): void
    {
        $loop = new EventLoop();
        Loop::set($loop);
        [$privateKey, $certificatePem] = self::generateCertificate();
        $now = 1000.0;
        $clock = static function () use (&$now): float {
            return $now;
        };
        $server = new QuicServer('127.0.0.1:0', $certificatePem, $privateKey, requireRetry: false, clock: $clock);
        $sender = new UdpSocket('127.0.0.1:0');
        $server->start();
        $sender->start();
        $client = QuicConnection::client(insecure: true);

        try {
            $initial = $client->start();
            $sender->sendTo($initial[0], $server->getAddress());
            $this->waitFor($loop, static fn (): bool => \count($server->connections()) === 1, 1.0);
            $now += 61.0;
            $sender->sendTo('', $server->getAddress());
            $this->waitFor($loop, static fn (): bool => $server->connections() === [], 1.0);
            self::assertSame([], $server->connections());
        } finally {
            $sender->stop();
            $server->stop();
            Loop::reset();
        }
    }

    private function waitFor(EventLoop $loop, callable $condition, float $timeout): void
    {
        $deadline = \hrtime(true) + (int) ($timeout * 1_000_000_000);

        while (!$condition()) {
            if (\hrtime(true) >= $deadline) {
                self::fail('Condition was not satisfied in time');
            }

            $loop->runOnce(Duration::fromMilliseconds(10));
        }
    }

    private static function referenceProtect(
        string $header,
        string $payload,
        int $packetNumber,
        int $packetNumberLength,
        bool $isLong,
        PacketKeys $keys,
    ): string {
        $nonce = PacketCipher::nonce($keys->iv, $packetNumber);
        $tag = '';
        $ciphertext = \openssl_encrypt(
            $payload,
            'aes-128-gcm',
            $keys->key,
            \OPENSSL_RAW_DATA,
            $nonce,
            $tag,
            $header,
            16,
        );
        self::assertIsString($ciphertext);
        $ciphertext .= $tag;
        $packetNumberOffset = \strlen($header) - $packetNumberLength;
        $sample = \substr($header . $ciphertext, $packetNumberOffset + 4, 16);
        $mask = PacketCipher::headerMask($sample, $keys->hpKey);
        $bytes = $header;
        $bytes[0] = \chr(\ord($bytes[0]) ^ (\ord($mask[0]) & ($isLong ? 0x0F : 0x1F)));

        for ($index = 0; $index < $packetNumberLength; $index++) {
            $position = $packetNumberOffset + $index;
            $bytes[$position] = \chr(\ord($bytes[$position]) ^ \ord($mask[1 + $index]));
        }

        return $bytes . $ciphertext;
    }

    /**
     * @param list<string> $initial
     */
    private function pump(QuicConnection $client, QuicConnection $server, array $initial = []): void
    {
        $toServer = [...$initial, ...$client->flush()];
        $toClient = $server->flush();

        for ($round = 0; $round < 200; $round++) {
            $nextToServer = [];
            $nextToClient = [];

            foreach ($toServer as $datagram) {
                $nextToClient = [...$nextToClient, ...$server->receiveDatagram($datagram)];
            }

            foreach ($toClient as $datagram) {
                $nextToServer = [...$nextToServer, ...$client->receiveDatagram($datagram)];
            }

            $nextToServer = [...$nextToServer, ...$client->flush()];
            $nextToClient = [...$nextToClient, ...$server->flush()];

            if ($nextToServer === [] && $nextToClient === []) {
                return;
            }

            $toServer = $nextToServer;
            $toClient = $nextToClient;
        }

        self::fail('QUIC benchmark pump did not converge');
    }

    /**
     * @return array{0: OpenSSLAsymmetricKey, 1: string}
     */
    private static function generateCertificate(): array
    {
        $key = @\openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name' => 'prime256v1',
        ]);
        self::assertInstanceOf(OpenSSLAsymmetricKey::class, $key);
        $csr = @\openssl_csr_new(['commonName' => 'localhost'], $key, ['digest_alg' => 'sha256']);
        self::assertInstanceOf(\OpenSSLCertificateSigningRequest::class, $csr);
        $certificate = @\openssl_csr_sign($csr, null, $key, 365, ['digest_alg' => 'sha256'], 12345);
        self::assertNotFalse($certificate);
        $pem = '';
        self::assertTrue(\openssl_x509_export($certificate, $pem));

        return [$key, $pem];
    }
}
