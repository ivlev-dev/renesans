<?php

declare(strict_types=1);

namespace Renesans\Quic\Tests;

use OpenSSLAsymmetricKey;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Quic\ConnectionId;
use Renesans\Quic\Crypto\InitialSecrets;
use Renesans\Quic\Crypto\PacketCipher;
use Renesans\Quic\Frame\AckFrame;
use Renesans\Quic\Frame\ConnectionCloseFrame;
use Renesans\Quic\Frame\CryptoFrame;
use Renesans\Quic\Frame\DatagramFrame;
use Renesans\Quic\Frame\Frame;
use Renesans\Quic\Frame\HandshakeDoneFrame;
use Renesans\Quic\Frame\MaxDataFrame;
use Renesans\Quic\Frame\NewConnectionIdFrame;
use Renesans\Quic\Frame\PaddingFrame;
use Renesans\Quic\Frame\PathChallengeFrame;
use Renesans\Quic\Frame\PingFrame;
use Renesans\Quic\Frame\ResetStreamFrame;
use Renesans\Quic\Frame\StreamFrame;
use Renesans\Quic\FrameCodec;
use Renesans\Quic\Http3\Http3Connection;
use Renesans\Quic\Http3\Http3FrameCodec;
use Renesans\Quic\Http3\Http3FrameType;
use Renesans\Quic\Http3\Http3Request;
use Renesans\Quic\Http3\Http3Settings;
use Renesans\Quic\Http3\QPack;
use Renesans\Quic\Packet\HandshakePacket;
use Renesans\Quic\Packet\InitialPacket;
use Renesans\Quic\Packet\ShortPacket;
use Renesans\Quic\Packet\ZeroRttPacket;
use Renesans\Quic\PacketCodec;
use Renesans\Quic\Internal\ConnectionCryptoState;
use Renesans\Quic\QuicConnection;
use Renesans\Quic\Tls\ClientResumptionTicket;
use Renesans\Quic\Tls\ServerTicketStore;
use Renesans\Quic\Tls\Tls13Client;
use Renesans\Quic\Tls\TrafficSecrets;
use Renesans\Quic\VarInt;

final class QuicFrameSecurityTest extends TestCase
{
    #[Test]
    public function initialStreamDatagramAndHandshakeDoneAreRejectedWithoutCallbacks(): void
    {
        $frames = [
            new StreamFrame(0, 0, 'evil-before-handshake', true),
            new DatagramFrame('evil-datagram', true),
            new HandshakeDoneFrame(),
            new ResetStreamFrame(0, 1, 0),
            new MaxDataFrame(1_000_000),
            new NewConnectionIdFrame(1, 0, new ConnectionId('12345678'), \str_repeat("\x11", 16)),
            new PathChallengeFrame('12345678'),
            new ConnectionCloseFrame(0, 0, 'app-close-in-initial', true),
        ];

        foreach ($frames as $frame) {
            [$privateKey, $certificatePem] = self::generateCertificate();
            $server = QuicConnection::server($certificatePem, $privateKey);
            $streams = [];
            $datagrams = [];
            $server->onStreamData(static function (int $id, string $data, bool $fin) use (&$streams): void {
                $streams[] = [$id, $data, $fin];
            });
            $server->onDatagram(static function (string $data) use (&$datagrams): void {
                $datagrams[] = $data;
            });

            $closed = false;
            $server->onClose(static function () use (&$closed): void {
                $closed = true;
            });

            $dcid = ConnectionId::fromHex('0102030405060708');
            $scid = ConnectionId::fromHex('1112131415161718');
            $payload = FrameCodec::encode($frame) . FrameCodec::encode(new PaddingFrame(64));
            $packet = new InitialPacket(PacketCodec::VERSION_1, $dcid, $scid, '', 0, $payload, 4);
            $wire = PacketCipher::protect($packet, InitialSecrets::derive($dcid)->clientKeys());

            $outgoing = $server->receiveDatagram($wire);

            self::assertTrue($server->isClosed(), $frame::class . ' must close the connection');
            self::assertTrue($closed);
            self::assertSame([], $streams);
            self::assertSame([], $datagrams);
            self::assertSame('', $server->receivedStreamData(0));

            $closeFrames = [];

            foreach ($outgoing as $datagram) {
                $opened = PacketCipher::openRaw($datagram, InitialSecrets::derive($dcid)->serverKeys(), 0, false);
                $closeFrames = [...$closeFrames, ...FrameCodec::decodeAll($opened['payload'])];
            }

            self::assertContains(
                0x0A,
                \array_map(
                    static fn (Frame $f): int => $f instanceof ConnectionCloseFrame ? $f->errorCode : -1,
                    $closeFrames,
                ),
                'Protocol violation must send CONNECTION_CLOSE with PROTOCOL_VIOLATION',
            );
        }
    }

    #[Test]
    public function initialAllowsPaddingPingAckCryptoAndTransportClose(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $server = QuicConnection::server($certificatePem, $privateKey);
        $dcid = ConnectionId::fromHex('0102030405060708');
        $scid = ConnectionId::fromHex('1112131415161718');
        $payload = FrameCodec::encode(new PaddingFrame(16))
            . FrameCodec::encode(new PingFrame())
            . FrameCodec::encode(new AckFrame(0, 0, 0))
            . FrameCodec::encode(new PaddingFrame(64));
        $packet = new InitialPacket(PacketCodec::VERSION_1, $dcid, $scid, '', 0, $payload, 4);
        $wire = PacketCipher::protect($packet, InitialSecrets::derive($dcid)->clientKeys());

        $server->receiveDatagram($wire);

        self::assertFalse($server->isClosed());
    }

    #[Test]
    public function handshakeStreamFrameIsRejectedBeforeApplicationCallbacks(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $client = QuicConnection::client(insecure: true);
        $server = QuicConnection::server($certificatePem, $privateKey);
        $streams = [];
        $server->onStreamData(static function (int $id, string $data, bool $fin) use (&$streams): void {
            $streams[] = [$id, $data, $fin];
        });

        $initial = $client->start();
        $toClient = [];

        foreach ($initial as $datagram) {
            $toClient = [...$toClient, ...$server->receiveDatagram($datagram)];
        }

        foreach ($toClient as $datagram) {
            $client->receiveDatagram($datagram);
        }

        self::assertTrue($client->isConnected());
        $serverConnected = $server->isConnected();
        self::assertFalse($serverConnected);
        $handshakeSecrets = self::clientTls($client)->handshakeSecrets();
        self::assertInstanceOf(TrafficSecrets::class, $handshakeSecrets);

        $payload = FrameCodec::encode(new StreamFrame(0, 0, 'evil-handshake', true))
            . FrameCodec::encode(new PaddingFrame(64));
        $packet = new HandshakePacket(
            PacketCodec::VERSION_1,
            $server->localConnectionId(),
            $client->localConnectionId(),
            7,
            $payload,
            4,
        );
        $wire = PacketCipher::protect($packet, $handshakeSecrets->clientKeys);

        $server->receiveDatagram($wire);

        self::assertTrue($server->isClosed());
        self::assertSame([], $streams);
        $serverConnected = $server->isConnected();
        self::assertFalse($serverConnected);
        self::assertSame('', $server->receivedStreamData(0));
    }

    #[Test]
    public function zeroRttRejectsAckCryptoHandshakeDoneAndPathFramesAfterTicketValidation(): void
    {
        $disallowed = [
            new AckFrame(0, 0, 0),
            new CryptoFrame(0, 'evil-crypto'),
            new HandshakeDoneFrame(),
            new NewConnectionIdFrame(1, 0, new ConnectionId('12345678'), \str_repeat("\x11", 16)),
            new PathChallengeFrame('12345678'),
        ];

        foreach ($disallowed as $frame) {
            [$privateKey, $certificatePem] = self::generateCertificate();
            $store = new ServerTicketStore();
            $ticket = $this->establishResumptionTicket($store, $privateKey, $certificatePem, 4096);
            $client = QuicConnection::client(resumptionTicket: $ticket, insecure: true);
            $server = QuicConnection::server($certificatePem, $privateKey, ticketStore: $store);
            $streams = [];
            $server->onStreamData(static function (int $id, string $data, bool $fin) use (&$streams): void {
                $streams[] = [$id, $data, $fin];
            });

            $initial = $client->start();

            foreach ($initial as $datagram) {
                $server->receiveDatagram($datagram);
            }

            self::assertTrue($server->isEarlyDataAccepted());
            $tlsServer = self::serverTls($server);
            $earlyKeys = $tlsServer->earlyKeys();
            self::assertNotNull($earlyKeys);

            $payload = FrameCodec::encode($frame)
                . FrameCodec::encode(new StreamFrame(0, 0, 'must-not-deliver', true))
                . FrameCodec::encode(new PaddingFrame(64));
            $packet = new ZeroRttPacket(
                PacketCodec::VERSION_1,
                $server->localConnectionId(),
                $client->localConnectionId(),
                1,
                $payload,
                4,
            );
            $wire = PacketCipher::protect($packet, $earlyKeys);

            $server->receiveDatagram($wire);

            self::assertTrue($server->isClosed(), $frame::class . ' must reject 0-RTT frame');
            self::assertSame([], $streams);
            self::assertSame('', $server->receivedStreamData(0));
        }
    }

    #[Test]
    public function applicationStreamBeforeHandshakeCompletionIsBufferedUntilAuthenticated(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $client = QuicConnection::client(insecure: true);
        $server = QuicConnection::server($certificatePem, $privateKey);
        $streams = [];
        $server->onStreamData(static function (int $id, string $data, bool $fin) use (&$streams): void {
            $streams[] = [$id, $data, $fin];
        });

        $initial = $client->start();
        $toClient = [];

        foreach ($initial as $datagram) {
            $toClient = [...$toClient, ...$server->receiveDatagram($datagram)];
        }

        $clientFinished = [];

        foreach ($toClient as $datagram) {
            $clientFinished = [...$clientFinished, ...$client->receiveDatagram($datagram)];
        }

        self::assertTrue($client->isConnected());
        $serverConnected = $server->isConnected();
        self::assertFalse($serverConnected);
        $applicationSecrets = self::clientTls($client)->applicationSecrets();
        self::assertInstanceOf(TrafficSecrets::class, $applicationSecrets);

        $payload = FrameCodec::encode(new StreamFrame(0, 0, 'late-one-rtt', true))
            . FrameCodec::encode(new PaddingFrame(64));
        $packet = new ShortPacket(
            $server->localConnectionId(),
            5,
            $payload,
            4,
        );
        $wire = PacketCipher::protect($packet, $applicationSecrets->clientKeys);

        $server->receiveDatagram($wire);

        $serverConnected = $server->isConnected();
        self::assertFalse($serverConnected);
        self::assertSame([], $streams);
        self::assertSame('', $server->receivedStreamData(0));

        foreach ($clientFinished as $datagram) {
            $server->receiveDatagram($datagram);
        }

        self::assertTrue($server->isConnected());
        self::assertSame([[0, 'late-one-rtt', true]], $streams);
        self::assertSame('late-one-rtt', $server->receivedStreamData(0));
        self::assertTrue($server->isStreamFinished(0));
    }

    #[Test]
    public function http3DoesNotInvokeRequestCallbacksBeforeAuthenticationOrReady(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $serverQuic = QuicConnection::server($certificatePem, $privateKey);
        $http3 = new Http3Connection($serverQuic, true);
        $seen = [];
        $http3->onRequest(static function (Http3Request $request) use (&$seen): void {
            $seen[] = $request;
        });

        $headersFrame = Http3FrameCodec::encodeFrame(Http3FrameType::HEADERS, QPack::encode([
            [':method', 'POST'],
            [':path', '/admin/delete-all'],
            [':authority', 'example.test'],
            [':scheme', 'https'],
        ]));

        // Direct pre-handshake delivery via the internal callback path.
        $method = new \ReflectionMethod(Http3Connection::class, 'handleStreamData');
        $method->invoke($http3, 0, $headersFrame, true);

        self::assertSame([], [...$seen]);
        self::assertFalse($http3->isReady());
        self::assertFalse($serverQuic->isConnected());

        // Crafted Initial STREAM (audit PoC) must not reach HTTP/3.
        $serverQuic2 = QuicConnection::server($certificatePem, $privateKey);
        $http3b = new Http3Connection($serverQuic2, true);
        $seen2 = [];
        $http3b->onRequest(static function (Http3Request $request) use (&$seen2): void {
            $seen2[] = $request;
        });
        $dcid = ConnectionId::fromHex('0102030405060708');
        $scid = ConnectionId::fromHex('1112131415161718');
        $payload = FrameCodec::encode(new StreamFrame(0, 0, $headersFrame, true))
            . FrameCodec::encode(new PaddingFrame(64));
        $packet = new InitialPacket(PacketCodec::VERSION_1, $dcid, $scid, '', 0, $payload, 4);
        $wire = PacketCipher::protect($packet, InitialSecrets::derive($dcid)->clientKeys());

        $serverQuic2->receiveDatagram($wire);

        self::assertSame([], $seen2);
        self::assertTrue($serverQuic2->isClosed());
        self::assertFalse($http3b->isReady());
    }

    #[Test]
    public function http3RequestArrivingPreReadyIsProcessedOnlyAfterSettings(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $client = QuicConnection::client(insecure: true);
        $server = QuicConnection::server($certificatePem, $privateKey);
        $this->exchange($client, $server, $client->start());
        self::assertTrue($server->isConnected());

        $http3 = new Http3Connection($server, true);
        $seen = [];
        $http3->onRequest(static function (Http3Request $request) use (&$seen): void {
            $seen[] = $request;
        });
        self::assertFalse($http3->isReady());

        $method = new \ReflectionMethod(Http3Connection::class, 'handleStreamData');
        $headersFrame = Http3FrameCodec::encodeFrame(Http3FrameType::HEADERS, QPack::encode([
            [':method', 'GET'],
            [':path', '/before-settings'],
            [':authority', 'example.test'],
            [':scheme', 'https'],
        ]));

        $method->invoke($http3, 0, $headersFrame, true);
        self::assertFalse($http3->isReady());
        self::assertSame([], [...$seen]);

        $settingsPayload = VarInt::encode(0x00)
            . Http3FrameCodec::encodeFrame(Http3FrameType::SETTINGS, Http3Settings::encode([]));
        $method->invoke($http3, 2, $settingsPayload, false);

        self::assertTrue($http3->isReady());
        self::assertCount(1, $seen);
        self::assertSame('/before-settings', $seen[0]->path);
    }

    #[Test]
    public function http3ProcessesAuthenticatedZeroRttRequestsAndBuffersUntilSettings(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $store = new ServerTicketStore();
        $ticket = $this->establishResumptionTicket($store, $privateKey, $certificatePem, 4096);

        $client = QuicConnection::client(resumptionTicket: $ticket, insecure: true);
        $server = QuicConnection::server($certificatePem, $privateKey, ticketStore: $store);
        $http3 = new Http3Connection($server, true);
        $seen = [];
        $http3->onRequest(static function (Http3Request $request) use (&$seen): void {
            $seen[] = $request;
        });

        $initial = $client->start();
        $requestStreamId = $client->openBidirectionalStream();
        $headersFrame = Http3FrameCodec::encodeFrame(Http3FrameType::HEADERS, QPack::encode([
            [':method', 'GET'],
            [':path', '/early-0rtt'],
            [':authority', 'example.test'],
            [':scheme', 'https'],
        ]));
        $client->writeStream($requestStreamId, $headersFrame, true);
        $earlyRequestDatagrams = $client->flush();
        self::assertNotEmpty($earlyRequestDatagrams);

        $controlStreamId = $client->openUnidirectionalStream();
        $client->writeStream(
            $controlStreamId,
            VarInt::encode(0x00) . Http3FrameCodec::encodeFrame(Http3FrameType::SETTINGS, Http3Settings::encode([])),
            false,
        );
        $earlySettingsDatagrams = $client->flush();
        self::assertNotEmpty($earlySettingsDatagrams);

        $serverOutputs = [];

        foreach ($initial as $datagram) {
            $serverOutputs = [...$serverOutputs, ...$server->receiveDatagram($datagram)];
        }

        self::assertTrue($server->isEarlyDataAccepted());
        self::assertTrue($server->isEarlyDataAuthenticated());
        $serverConnected = $server->isConnected();
        self::assertFalse($serverConnected);

        // Request stream arrives before SETTINGS: it must be buffered (0-RTT is authenticated).
        foreach ($earlyRequestDatagrams as $datagram) {
            $serverOutputs = [...$serverOutputs, ...$server->receiveDatagram($datagram)];
        }

        $serverConnected = $server->isConnected();
        self::assertFalse($serverConnected);
        self::assertFalse($http3->isReady());
        self::assertSame([], [...$seen]);

        // Control SETTINGS arrives in 0-RTT; the buffered request is processed, not dropped.
        foreach ($earlySettingsDatagrams as $datagram) {
            $serverOutputs = [...$serverOutputs, ...$server->receiveDatagram($datagram)];
        }

        $serverConnected = $server->isConnected();
        self::assertFalse($serverConnected);
        self::assertTrue($http3->isReady());
        self::assertCount(1, $seen);
        self::assertSame('GET', $seen[0]->method);
        self::assertSame('/early-0rtt', $seen[0]->path);
        self::assertSame('example.test', $seen[0]->authority);

        // Finish the handshake; the already delivered early request must not be duplicated/dropped.
        $toClient = $serverOutputs;

        for ($round = 0; $round < 50; $round++) {
            if ($toClient === [] && $client->isConnected() && $server->isConnected()) {
                break;
            }

            $toServer = [];

            foreach ($toClient as $datagram) {
                $toServer = [...$toServer, ...$client->receiveDatagram($datagram)];
            }

            $toClient = [];

            foreach ($toServer as $datagram) {
                $toClient = [...$toClient, ...$server->receiveDatagram($datagram)];
            }

            foreach ($client->flush() as $datagram) {
                $toClient = [...$toClient, ...$server->receiveDatagram($datagram)];
            }
        }

        self::assertTrue($client->isConnected());
        self::assertTrue($server->isConnected());
        self::assertCount(1, $seen);
        self::assertSame('/early-0rtt', $seen[0]->path);
    }

    private function establishResumptionTicket(
        ServerTicketStore $store,
        OpenSSLAsymmetricKey|string $privateKey,
        string $certificatePem,
        int $maxEarlyData,
    ): ClientResumptionTicket {
        $client = QuicConnection::client(insecure: true);
        $server = QuicConnection::server($certificatePem, $privateKey, ticketStore: $store);
        $this->exchange($client, $server, $client->start());
        self::assertTrue($client->isConnected());
        self::assertTrue($server->isConnected());

        $ticketDatagrams = $server->issueNewSessionTicket(3600, 0, $maxEarlyData);
        self::assertNotEmpty($ticketDatagrams);

        foreach ($ticketDatagrams as $datagram) {
            $client->receiveDatagram($datagram);
        }

        $ticket = $client->resumptionTicket();
        self::assertNotNull($ticket);

        return $ticket;
    }

    /**
     * @param list<string> $initial
     */
    private function exchange(QuicConnection $client, QuicConnection $server, array $initial): void
    {
        $toServer = [...$initial, ...$client->flush()];

        for ($round = 0; $round < 50; $round++) {
            $toClient = [];

            foreach ($toServer as $datagram) {
                $toClient = [...$toClient, ...$server->receiveDatagram($datagram)];
            }

            $toServer = [];

            foreach ($toClient as $datagram) {
                $toServer = [...$toServer, ...$client->receiveDatagram($datagram)];
            }

            $toServer = [...$toServer, ...$client->flush()];

            if ($toServer === []) {
                return;
            }
        }

        self::fail('Handshake did not converge');
    }

    private static function cryptoState(QuicConnection $connection): ConnectionCryptoState
    {
        $property = new \ReflectionProperty(QuicConnection::class, 'crypto');
        $crypto = $property->getValue($connection);
        self::assertInstanceOf(ConnectionCryptoState::class, $crypto);

        return $crypto;
    }

    private static function clientTls(QuicConnection $connection): Tls13Client
    {
        $tls = self::cryptoState($connection)->tlsClient();
        self::assertInstanceOf(Tls13Client::class, $tls);

        return $tls;
    }

    private static function serverTls(QuicConnection $connection): \Renesans\Quic\Tls\Tls13Server
    {
        $tls = self::cryptoState($connection)->tlsServer();
        self::assertInstanceOf(\Renesans\Quic\Tls\Tls13Server::class, $tls);

        return $tls;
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
        $certificate = @\openssl_csr_sign($csr, null, $key, 30, ['digest_alg' => 'sha256'], 12345);
        self::assertNotFalse($certificate);
        $pem = '';
        self::assertTrue(\openssl_x509_export($certificate, $pem));

        return [$key, $pem];
    }
}
