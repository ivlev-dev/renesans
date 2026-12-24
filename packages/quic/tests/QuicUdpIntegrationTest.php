<?php

declare(strict_types=1);

namespace Renesans\Quic\Tests;

use OpenSSLAsymmetricKey;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Quic\Crypto\StatelessReset;
use Renesans\Quic\QuicClient;
use Renesans\Quic\QuicConnection;
use Renesans\Quic\QuicServer;
use Renesans\Server\UdpDatagram;
use Renesans\Server\UdpSocket;
use Time\Duration;

final class QuicUdpIntegrationTest extends TestCase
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
    public function performsHandshakeAndEchoesStreamOverUdpLoopback(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $server = new QuicServer('127.0.0.1:0', $certificatePem, $privateKey);
        $serverConnected = false;
        $serverReceived = [];
        $server->onConnection(static function (QuicConnection $connection) use (&$serverConnected, &$serverReceived): void {
            $connection->onConnected(static function () use (&$serverConnected): void {
                $serverConnected = true;
            });
            $connection->onStreamData(static function (int $streamId, string $data, bool $fin) use ($connection, &$serverReceived): void {
                $serverReceived[] = [$streamId, $data, $fin];
                $connection->writeStream($streamId, 'echo:' . $data, $fin);
            });
        });
        $server->start();
        $client = new QuicClient();

        try {
            $connection = $client->connect($server->getAddress(), insecure: true);
            $clientConnected = false;
            $clientReceived = [];
            $connection->onConnected(static function () use (&$clientConnected): void {
                $clientConnected = true;
            });
            $connection->onStreamData(static function (int $streamId, string $data, bool $fin) use (&$clientReceived): void {
                $clientReceived[] = [$streamId, $data, $fin];
            });

            $this->waitFor(static function () use ($connection, &$serverConnected, &$clientConnected): bool {
                return $connection->isConnected() && $connection->isHandshakeConfirmed() && $serverConnected && $clientConnected;
            }, 2.0);

            $streamId = $client->openBidirectionalStream();
            $client->writeStream($streamId, 'ping', true);

            $this->waitFor(static function () use ($connection, $streamId, &$clientReceived): bool {
                return $clientReceived !== [] && $connection->isStreamFinished($streamId);
            }, 2.0);

            self::assertSame([[0, 'ping', true]], $serverReceived);
            self::assertSame([[0, 'echo:ping', true]], $clientReceived);
            self::assertSame('echo:ping', $client->receivedStreamData($streamId));
            self::assertTrue($client->isStreamFinished($streamId));
            self::assertCount(1, $server->connections());
        } finally {
            $client->stop();
            $server->stop();
        }

        self::assertFalse($server->isRunning());
    }

    #[Test]
    public function performsRetryHandshakeAndEchoOverUdp(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $server = new QuicServer('127.0.0.1:0', $certificatePem, $privateKey, requireRetry: true);
        $serverConnections = 0;
        $received = [];
        $server->onConnection(static function (QuicConnection $connection) use (&$serverConnections, &$received): void {
            $serverConnections++;
            $connection->onStreamData(static function (int $streamId, string $data, bool $fin) use ($connection, &$received): void {
                $received[] = [$streamId, $data, $fin];
                $connection->writeStream($streamId, 'retry-echo:' . $data, $fin);
            });
        });
        $server->start();
        $client = new QuicClient();

        try {
            $connection = $client->connect($server->getAddress(), insecure: true);
            $streamData = [];
            $connection->onStreamData(static function (int $streamId, string $data, bool $fin) use (&$streamData): void {
                $streamData[] = [$streamId, $data, $fin];
            });

            $this->waitFor(static function () use ($connection): bool {
                return $connection->isConnected() && $connection->isHandshakeConfirmed();
            }, 2.0);

            $streamId = $client->openBidirectionalStream();
            $client->writeStream($streamId, 'ping', true);

            $this->waitFor(static function () use ($connection, $streamId, &$streamData): bool {
                return $streamData !== [] && $connection->isStreamFinished($streamId);
            }, 2.0);

            self::assertSame(1, $serverConnections);
            self::assertSame([[0, 'ping', true]], $received);
            self::assertSame([[0, 'retry-echo:ping', true]], $streamData);
        } finally {
            $client->stop();
            $server->stop();
        }
    }

    #[Test]
    public function emitsStatelessResetForUnknownShortHeaderPacketOverUdp(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $resetSecret = \str_repeat("\x5A", 32);
        $server = new QuicServer(
            '127.0.0.1:0',
            $certificatePem,
            $privateKey,
            statelessResetSecret: $resetSecret,
        );
        $server->start();
        $clientSocket = new UdpSocket('127.0.0.1:0');
        $responses = [];
        $clientSocket->onDatagram(static function (UdpDatagram $datagram) use (&$responses): void {
            $responses[] = $datagram->data;
        });
        $clientSocket->start();

        try {
            $serverAddress = $server->getAddress();
            $unknownConnectionId = \random_bytes(8);
            $incomingLength = 48;
            $unknownPacket = "\x40" . $unknownConnectionId
                . \str_repeat("\xA5", $incomingLength - 1 - \strlen($unknownConnectionId));
            $clientSocket->sendTo($unknownPacket, $serverAddress);

            $this->waitFor(static function () use (&$responses): bool {
                return $responses !== [];
            }, 2.0);
            self::assertCount(1, $responses);
            $reset = $responses[0];
            self::assertLessThan($incomingLength, \strlen($reset));
            self::assertGreaterThanOrEqual(StatelessReset::MIN_PACKET_LENGTH, \strlen($reset));
            $expectedToken = StatelessReset::createToken($resetSecret, $unknownConnectionId);
            self::assertTrue(StatelessReset::matchesPacket($reset, $expectedToken));
            self::assertSame([], $server->connections());
        } finally {
            $clientSocket->stop();
            $server->stop();
        }
    }

    private function waitFor(callable $condition, float $timeout): void
    {
        $deadline = \hrtime(true) + (int) ($timeout * 1_000_000_000);

        while (!$condition()) {
            if (\hrtime(true) >= $deadline) {
                self::fail('Condition was not satisfied in time');
            }

            $this->loop->runOnce(Duration::fromMilliseconds(10));
        }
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
