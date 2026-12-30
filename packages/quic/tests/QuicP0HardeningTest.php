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
use Renesans\Quic\Tls\TrafficSecrets;
use Renesans\Quic\Frame\CryptoFrame;
use Renesans\Quic\Frame\Frame;
use Renesans\Quic\Frame\PathChallengeFrame;
use Renesans\Quic\Frame\PaddingFrame;
use Renesans\Quic\Frame\StreamFrame;
use Renesans\Quic\FrameCodec;
use Renesans\Quic\Internal\ConnectionCryptoState;
use Renesans\Quic\Internal\ConnectionStreamState;
use Renesans\Quic\Internal\ReassemblyBuffer;
use Renesans\Quic\Internal\ReassemblyBufferState;
use Renesans\Quic\Packet\HandshakePacket;
use Renesans\Quic\Packet\InitialPacket;
use Renesans\Quic\Packet\ShortPacket;
use Renesans\Quic\PacketCodec;
use Renesans\Quic\QuicConnection;
use Renesans\Quic\QuicException;
use Renesans\Quic\QuicServer;
use Renesans\Quic\Tls\Finished;
use Renesans\Quic\Tls\HandshakeMessage;
use Renesans\Quic\Tls\HandshakeType;
use Renesans\Quic\Tls\Tls13Client;
use Renesans\Quic\Transport\TransportParameters;
use Renesans\Quic\VarInt;
use Renesans\Server\UdpDatagram;
use Renesans\Server\UdpSocket;
use Time\Duration;

final class QuicP0HardeningTest extends TestCase
{
    private EventLoop $loop;

    protected function setUp(): void
    {
        $this->loop = new EventLoop();
        Loop::set($this->loop);
    }

    protected function tearDown(): void
    {
        Loop::reset();
    }

    #[Test]
    public function malformedPeerStructuresRaiseQuicExceptions(): void
    {
        $badConnectionId = "\x18"
            . VarInt::encode(1)
            . VarInt::encode(2)
            . "\x08"
            . '12345678'
            . \str_repeat("\x11", 16);

        try {
            FrameCodec::decode($badConnectionId);
            self::fail('Malformed NEW_CONNECTION_ID must be rejected');
        } catch (QuicException $exception) {
            self::assertSame(0x07, $exception->transportErrorCode());
        }

        $badTransportParameters = "\x0F\x15" . \str_repeat('a', 21);

        try {
            TransportParameters::decode($badTransportParameters);
            self::fail('Malformed transport parameters must be rejected');
        } catch (QuicException $exception) {
            self::assertSame(0x08, $exception->transportErrorCode());
        }

        try {
            Finished::fromMessage(new HandshakeMessage(HandshakeType::FINISHED, 'short'));
            self::fail('Malformed Finished must be rejected');
        } catch (QuicException $exception) {
            self::assertSame(0x132, $exception->transportErrorCode());
        }
    }

    #[Test]
    public function malformedNewConnectionIdDoesNotEscapeUdpHandler(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $server = new QuicServer('127.0.0.1:0', $certificatePem, $privateKey, requireRetry: false);
        $server->start();
        $serverAddress = $server->getAddress();
        $client = QuicConnection::client(insecure: true);
        $socket = new UdpSocket('127.0.0.1:0');
        $this->attachForwardingSocket($client, $socket, $serverAddress);

        try {
            foreach ($client->start() as $wire) {
                $socket->sendTo($wire, $serverAddress);
            }

            $this->waitFor(static function () use ($client, $server): bool {
                return $client->isConnected()
                    && $client->isHandshakeConfirmed()
                    && \count($server->connections()) === 1;
            }, 2.0);

            $badFrame = "\x18"
                . VarInt::encode(1)
                . VarInt::encode(2)
                . "\x08"
                . '12345678'
                . \str_repeat("\x11", 16);
            $payload = $badFrame . FrameCodec::encode(new PaddingFrame(16));
            $peerConnectionId = $client->peerConnectionId();
            self::assertNotNull($peerConnectionId);
            $packet = new ShortPacket($peerConnectionId, 50, $payload, 4);
            $keys = self::clientApplicationSecrets($client)->clientKeys;
            $socket->sendTo(PacketCipher::protect($packet, $keys), $serverAddress);

            $this->waitFor(static function () use ($server): bool {
                return $server->connections() === [];
            }, 1.0);
            self::assertTrue($server->isRunning());
        } finally {
            $socket->stop();
            $server->stop();
        }
    }

    #[Test]
    public function malformedFinishedDoesNotEscapeUdpHandler(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $server = new QuicServer('127.0.0.1:0', $certificatePem, $privateKey, requireRetry: false);
        $server->start();
        $serverAddress = $server->getAddress();
        $client = QuicConnection::client(insecure: true);
        $socket = new UdpSocket('127.0.0.1:0');
        $socket->onDatagram(static function (UdpDatagram $datagram) use ($client): void {
            $client->receiveDatagram($datagram->data);
            $client->flush();
        });
        $socket->start();

        try {
            foreach ($client->start() as $wire) {
                $socket->sendTo($wire, $serverAddress);
            }

            $this->waitFor(static function () use ($client, $server): bool {
                return $client->isConnected() && \count($server->connections()) === 1;
            }, 2.0);

            $badFinished = new HandshakeMessage(HandshakeType::FINISHED, 'short');
            $payload = FrameCodec::encode(new CryptoFrame(0, $badFinished->encode()))
                . FrameCodec::encode(new PaddingFrame(32));
            $peerConnectionId = $client->peerConnectionId();
            self::assertNotNull($peerConnectionId);
            $packet = new HandshakePacket(
                PacketCodec::VERSION_1,
                $peerConnectionId,
                $client->localConnectionId(),
                0,
                $payload,
                4,
            );
            $handshakeSecrets = self::clientTls($client)->handshakeSecrets();
            self::assertInstanceOf(TrafficSecrets::class, $handshakeSecrets);
            $socket->sendTo(PacketCipher::protect($packet, $handshakeSecrets->clientKeys), $serverAddress);

            $this->waitFor(static function () use ($server): bool {
                return $server->connections() === [];
            }, 1.0);
            self::assertTrue($server->isRunning());
        } finally {
            $socket->stop();
            $server->stop();
        }
    }

    #[Test]
    public function malformedTransportParametersDoNotEscapeUdpHandler(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $server = new QuicServer('127.0.0.1:0', $certificatePem, $privateKey, requireRetry: false);
        $server->start();
        $sender = new UdpSocket('127.0.0.1:0');
        $sender->start();

        try {
            $tlsClient = new Tls13Client('h3', "\x0F\x15" . \str_repeat('a', 21), insecure: true);
            $clientHello = $tlsClient->start()->encode();
            $dcid = new ConnectionId(\random_bytes(8));
            $scid = new ConnectionId(\random_bytes(8));
            $payload = FrameCodec::encode(new CryptoFrame(0, $clientHello))
                . FrameCodec::encode(new PaddingFrame(1300));
            $packet = new InitialPacket(PacketCodec::VERSION_1, $dcid, $scid, '', 0, $payload, 4);
            $wire = PacketCipher::protect($packet, InitialSecrets::derive($dcid)->clientKeys());
            $sender->sendTo($wire, $server->getAddress());

            $this->waitFor(static function (): bool {
                return false;
            }, 0.1, allowTimeout: true);
            self::assertTrue($server->isRunning());
            self::assertSame([], $server->connections());
        } finally {
            $sender->stop();
            $server->stop();
        }
    }

    #[Test]
    public function unauthenticatedDatagramFromNewAddressDoesNotSwitchConnection(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $server = new QuicServer('127.0.0.1:0', $certificatePem, $privateKey, requireRetry: false);
        $server->start();
        $serverAddress = $server->getAddress();
        $client = QuicConnection::client(insecure: true);
        $oldSocket = new UdpSocket('127.0.0.1:0');
        $this->attachForwardingSocket($client, $oldSocket, $serverAddress);

        try {
            foreach ($client->start() as $wire) {
                $oldSocket->sendTo($wire, $serverAddress);
            }

            $this->waitFor(static function () use ($client, $server): bool {
                return $client->isConnected()
                    && $client->isHandshakeConfirmed()
                    && \count($server->connections()) === 1;
            }, 2.0);
            $oldPeer = $oldSocket->getAddress();
            $spoofSocket = new UdpSocket('127.0.0.1:0');
            $spoofSocket->start();
            $spoofPeer = $spoofSocket->getAddress();
            $serverConnection = self::firstServerConnection($server);
            $destinationId = $client->peerConnectionId();
            self::assertNotNull($destinationId);
            $forged = "\x43" . $destinationId->bytes . \pack('N', 1) . \str_repeat("\xA5", 40);
            $spoofSocket->sendTo($forged, $serverAddress);

            $this->waitFor(static function (): bool {
                return false;
            }, 0.1, allowTimeout: true);
            $connections = $server->connections();
            self::assertCount(1, $connections);
            self::assertArrayHasKey($oldPeer, $connections);
            self::assertArrayNotHasKey($spoofPeer, $connections);
            self::assertSame($serverConnection, $connections[$oldPeer]);
            self::assertTrue($serverConnection->isConnected());
            self::assertFalse($serverConnection->isClosed());
            $spoofSocket->stop();
        } finally {
            $oldSocket->stop();
            $server->stop();
        }
    }

    #[Test]
    public function migrationSwitchesAddressOnlyAfterPathValidation(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $server = new QuicServer('127.0.0.1:0', $certificatePem, $privateKey, requireRetry: false);
        $serverConnection = null;
        $serverStreams = [];
        $server->onConnection(static function (QuicConnection $connection) use (&$serverConnection, &$serverStreams): void {
            $serverConnection = $connection;
            $connection->onStreamData(static function (int $streamId, string $data, bool $fin) use ($connection, &$serverStreams): void {
                $serverStreams[] = [$streamId, $data, $fin];
                $connection->writeStream($streamId, 'secret:' . $data, $fin);
            });
        });
        $server->start();
        $serverAddress = $server->getAddress();
        $client = QuicConnection::client(insecure: true);
        $oldSocket = new UdpSocket('127.0.0.1:0');
        $this->attachForwardingSocket($client, $oldSocket, $serverAddress);

        try {
            foreach ($client->start() as $wire) {
                $oldSocket->sendTo($wire, $serverAddress);
            }

            $this->waitFor(static function () use ($client, &$serverConnection): bool {
                return $client->isConnected()
                    && $client->isHandshakeConfirmed()
                    && $serverConnection instanceof QuicConnection
                    && $serverConnection->isConnected();
            }, 2.0);
            $oldPeer = $oldSocket->getAddress();
            self::assertArrayHasKey($oldPeer, $server->connections());

            $newSocket = new UdpSocket('127.0.0.1:0');
            $captured = [];
            $newSocket->onDatagram(static function (UdpDatagram $datagram) use (&$captured): void {
                $captured[] = $datagram->data;
            });
            $newSocket->start();
            $newPeer = $newSocket->getAddress();
            $streamId = $client->openBidirectionalStream();
            $client->writeStream($streamId, 'migrate-me', true);

            foreach ($client->flush() as $wire) {
                $newSocket->sendTo($wire, $serverAddress);
            }

            $this->waitFor(static function () use (&$serverStreams, &$captured): bool {
                return $serverStreams !== [] && $captured !== [];
            }, 2.0);
            $connections = $server->connections();
            self::assertArrayHasKey($oldPeer, $connections);
            self::assertArrayNotHasKey($newPeer, $connections);
            self::assertTrue($serverConnection instanceof QuicConnection);
            self::assertFalse($serverConnection->isPathValidated());

            $serverKeys = self::clientApplicationSecrets($client)->serverKeys;
            $clientLocalLength = $client->localConnectionId()->length();
            $preValidationFrames = [];
            $sawPathChallenge = false;

            foreach ($captured as $wire) {
                $opened = PacketCipher::openRaw($wire, $serverKeys, $clientLocalLength, false);
                foreach (FrameCodec::decodeAll($opened['payload']) as $frame) {
                    $preValidationFrames[] = $frame;
                    if ($frame instanceof PathChallengeFrame) {
                        $sawPathChallenge = true;
                    }
                }
            }

            self::assertTrue($sawPathChallenge);
            self::assertSame([], \array_values(\array_filter(
                $preValidationFrames,
                static fn (Frame $frame): bool => $frame instanceof StreamFrame,
            )));

            foreach ($captured as $wire) {
                foreach ($client->receiveDatagram($wire) as $response) {
                    $newSocket->sendTo($response, $serverAddress);
                }
            }
            $capturedCount = \count($captured);

            foreach ($client->flush() as $response) {
                $newSocket->sendTo($response, $serverAddress);
            }

            $this->waitFor(
                static fn (): bool => self::migrationSwitched($serverConnection, $server, $newPeer, $oldPeer),
                2.0,
            );

            $this->waitFor(static function () use (&$captured, $capturedCount): bool {
                return \count($captured) > $capturedCount;
            }, 2.0);

            foreach (\array_slice($captured, $capturedCount) as $wire) {
                $client->receiveDatagram($wire);
            }

            $this->waitFor(static function () use ($client, $streamId): bool {
                return $client->isStreamFinished($streamId);
            }, 2.0);
            self::assertSame('secret:migrate-me', $client->receivedStreamData($streamId));
            $newSocket->stop();
        } finally {
            $oldSocket->stop();
            $server->stop();
        }
    }

    #[Test]
    public function cryptoReassemblyEnforcesLimitsAndReleasesBuffer(): void
    {
        $state = new ConnectionCryptoState(false);
        self::assertSame('hello', $state->receiveCryptoData(0, 0, 'hello'));
        self::assertSame(5, $state->bufferedCryptoBytes(0));
        $state->releaseCryptoData(0);
        self::assertSame(0, $state->bufferedCryptoBytes(0));
        self::assertSame('world', $state->receiveCryptoData(0, 5, 'world'));
        $state->releaseCryptoData(0);
        self::assertSame(0, $state->bufferedCryptoBytes(0));
        self::assertSame('', $state->receiveCryptoData(1, 5, 'world'));
        self::assertSame(5, $state->bufferedCryptoBytes(1));
        self::assertSame('helloworld', $state->receiveCryptoData(1, 0, 'hello'));
        self::assertSame(10, $state->bufferedCryptoBytes(1));
        $state->releaseCryptoData(1);
        self::assertSame(0, $state->bufferedCryptoBytes(1));

        try {
            $state->receiveCryptoData(1, 262_144, 'x');
            self::fail('CRYPTO offset beyond configured limit must be rejected');
        } catch (QuicException $exception) {
            self::assertSame(0x0D, $exception->transportErrorCode());
        }

        $limited = new ConnectionCryptoState(false, 262_144, 65_536);

        for ($index = 0; $index < 65; $index++) {
            $limited->receiveCryptoData(0, 1_000 + $index * 1_000, \str_repeat('a', 1_000));
        }

        try {
            $limited->receiveCryptoData(0, 1_000 + 65 * 1_000, \str_repeat('a', 1_000));
            self::fail('CRYPTO pending buffer limit must be enforced');
        } catch (QuicException $exception) {
            self::assertSame(0x0D, $exception->transportErrorCode());
        }
        self::assertLessThanOrEqual(65_536, $limited->bufferedCryptoBytes(0));

        $buffer = '';
        $pending = [];
        try {
            ReassemblyBuffer::append($buffer, $pending, 2_000_000, 'x');
            self::fail('Legacy reassembly buffer limit must be enforced');
        } catch (QuicException $exception) {
            self::assertNotNull($exception->transportErrorCode());
        }
        self::assertSame('', $buffer);
        self::assertSame([], $pending);

        $chunkLimited = new ReassemblyBufferState(2, 100);
        self::assertSame('', $chunkLimited->append(10, 'a', 100)['appended']);
        self::assertSame('', $chunkLimited->append(20, 'b', 100)['appended']);
        try {
            $chunkLimited->append(30, 'c', 100);
            self::fail('Pending chunk limit must be enforced');
        } catch (QuicException) {
            $this->addToAssertionCount(1);
        }
    }

    #[Test]
    public function streamReassemblyReleasesCreditOnlyOnConsumption(): void
    {
        $parameters = new TransportParameters(
            initialMaxData: 10,
            initialMaxStreamDataBidiLocal: 10,
            initialMaxStreamDataBidiRemote: 10,
            initialMaxStreamDataUni: 10,
            initialMaxStreamsBidi: 2,
            initialMaxStreamsUni: 1,
        );
        $receiver = new ConnectionStreamState(false);
        $receiver->initializeReceiveLimits($parameters);
        $events = [];
        $receiver->onStreamData(static function (int $id, string $data, bool $fin) use (&$events): void {
            $events[] = [$id, $data, $fin];
        });
        $receiver->handleStreamFrame(new StreamFrame(0, 5, 'world', true));
        self::assertSame(5, $receiver->bufferedStreamBytes());
        self::assertNull($receiver->pendingMaxData());
        self::assertSame([], $receiver->pendingMaxStreamData());
        $receiver->handleStreamFrame(new StreamFrame(0, 0, 'hello', false));
        self::assertSame('helloworld', $receiver->receivedStreamData(0));
        self::assertSame(10, $receiver->bufferedStreamBytes());
        self::assertNull($receiver->pendingMaxData());
        self::assertSame([], $receiver->pendingMaxStreamData());

        try {
            $receiver->handleStreamFrame(new StreamFrame(0, 10, 'x'));
            self::fail('Stream flow control must reject data above limit');
        } catch (QuicException $exception) {
            self::assertSame(0x03, $exception->transportErrorCode());
        }
        self::assertSame('helloworld', $receiver->receivedStreamData(0));

        self::assertSame('helloworld', $receiver->consumeStreamData(0));
        self::assertSame('', $receiver->receivedStreamData(0));
        self::assertSame(0, $receiver->bufferedStreamBytes());
        self::assertSame(20, $receiver->pendingMaxData());
        self::assertSame([0 => 20], $receiver->pendingMaxStreamData());
        $receiver->clearPendingFlowControl();

        $receiver->handleStreamFrame(new StreamFrame(4, 5, 'world', false));
        self::assertSame(5, $receiver->bufferedStreamBytes());
        try {
            $receiver->handleStreamFrame(new StreamFrame(0, 10, \str_repeat('a', 10)));
            self::fail('Connection flow control must reject data above limit before mutation');
        } catch (QuicException $exception) {
            self::assertSame(0x06, $exception->transportErrorCode());
        }
        self::assertSame('', $receiver->receivedStreamData(0));
        self::assertSame(5, $receiver->bufferedStreamBytes());

        $boundedParameters = new TransportParameters(
            initialMaxData: 100,
            initialMaxStreamDataBidiLocal: 100,
            initialMaxStreamDataBidiRemote: 100,
            initialMaxStreamDataUni: 100,
            initialMaxStreamsBidi: 2,
            initialMaxStreamsUni: 1,
        );
        $bounded = new ConnectionStreamState(false, 16, 10);
        $bounded->initializeReceiveLimits($boundedParameters);
        $bounded->handleStreamFrame(new StreamFrame(0, 0, \str_repeat('a', 16)));
        try {
            $bounded->handleStreamFrame(new StreamFrame(0, 16, 'b'));
            self::fail('Stream buffered byte limit must be enforced before mutation');
        } catch (QuicException $exception) {
            self::assertSame(0x03, $exception->transportErrorCode());
        }
        self::assertSame(16, \strlen($bounded->receivedStreamData(0)));
        self::assertSame(\str_repeat('a', 16), $bounded->consumeStreamData(0));
        self::assertSame(0, $bounded->bufferedStreamBytes());
        $bounded->handleStreamFrame(new StreamFrame(0, 16, 'b'));
        self::assertSame('b', $bounded->receivedStreamData(0));

        $streamLimited = new ConnectionStreamState(false, 1024, 1);
        $streamLimited->initializeReceiveLimits($boundedParameters);
        $streamLimited->handleStreamFrame(new StreamFrame(0, 0, 'a'));
        try {
            $streamLimited->handleStreamFrame(new StreamFrame(4, 0, 'b'));
            self::fail('Receive stream count limit must be enforced');
        } catch (QuicException $exception) {
            self::assertSame(0x03, $exception->transportErrorCode());
        }
        self::assertSame('', $streamLimited->receivedStreamData(4));
        self::assertSame('a', $streamLimited->consumeStreamData(0));
    }

    private function attachForwardingSocket(QuicConnection $connection, UdpSocket $socket, string $serverAddress): void
    {
        $socket->onDatagram(static function (UdpDatagram $datagram) use ($connection, $socket, $serverAddress): void {
            foreach ($connection->receiveDatagram($datagram->data) as $wire) {
                $socket->sendTo($wire, $serverAddress);
            }

            foreach ($connection->flush() as $wire) {
                $socket->sendTo($wire, $serverAddress);
            }
        });
        $socket->start();
    }

    private function waitFor(callable $condition, float $timeout, bool $allowTimeout = false): void
    {
        $deadline = \hrtime(true) + (int) ($timeout * 1_000_000_000);

        while (!$condition()) {
            if (\hrtime(true) >= $deadline) {
                if ($allowTimeout) {
                    return;
                }

                self::fail('Condition was not satisfied in time');
            }

            $this->loop->runOnce(Duration::fromMilliseconds(10));
        }
    }

    private static function firstServerConnection(QuicServer $server): QuicConnection
    {
        $connections = \array_values($server->connections());
        self::assertNotEmpty($connections);
        self::assertInstanceOf(QuicConnection::class, $connections[0]);

        return $connections[0];
    }

    private static function clientTls(QuicConnection $connection): \Renesans\Quic\Tls\Tls13Client
    {
        $property = new \ReflectionProperty(QuicConnection::class, 'crypto');
        $crypto = $property->getValue($connection);
        self::assertInstanceOf(ConnectionCryptoState::class, $crypto);
        $tls = $crypto->tlsClient();
        self::assertInstanceOf(\Renesans\Quic\Tls\Tls13Client::class, $tls);

        return $tls;
    }

    private static function clientApplicationSecrets(QuicConnection $connection): TrafficSecrets
    {
        $secrets = self::clientTls($connection)->applicationSecrets();
        self::assertInstanceOf(TrafficSecrets::class, $secrets);

        return $secrets;
    }

    private static function migrationSwitched(
        ?QuicConnection $connection,
        QuicServer $server,
        string $newPeer,
        string $oldPeer,
    ): bool {
        return $connection !== null
            && $connection->isPathValidated()
            && \array_key_exists($newPeer, $server->connections())
            && !\array_key_exists($oldPeer, $server->connections());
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
