<?php

declare(strict_types=1);

namespace Renesans\Quic\Tests;

use OpenSSLAsymmetricKey;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Quic\QuicConnection;
use Renesans\Quic\QuicServer;
use Renesans\Server\UdpDatagram;
use Renesans\Server\UdpSocket;
use Time\Duration;

final class MigrationUdpIntegrationTest extends TestCase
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
    public function migratesConnectionToNewLocalUdpPortAfterPathChallenge(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $server = new QuicServer('127.0.0.1:0', $certificatePem, $privateKey);
        $serverConnection = null;
        $serverStreams = [];
        $serverDatagrams = [];
        $server->onConnection(static function (QuicConnection $connection) use (&$serverConnection, &$serverStreams, &$serverDatagrams): void {
            $serverConnection = $connection;
            $connection->onStreamData(static function (int $streamId, string $data, bool $fin) use ($connection, &$serverStreams): void {
                $serverStreams[] = [$streamId, $data, $fin];
                $connection->writeStream($streamId, 'echo:' . $data, $fin);
            });
            $connection->onDatagram(static function (string $data) use (&$serverDatagrams): void {
                $serverDatagrams[] = $data;
            });
        });
        $server->start();
        $serverAddress = $server->getAddress();

        $client = QuicConnection::client(insecure: true);
        $clientStreams = [];
        $client->onStreamData(static function (int $streamId, string $data, bool $fin) use (&$clientStreams): void {
            $clientStreams[] = [$streamId, $data, $fin];
        });
        $oldSocket = new UdpSocket('127.0.0.1:0');
        $this->attachClientSocket($client, $oldSocket, $serverAddress);
        $oldSocket->start();
        $oldPeer = $oldSocket->getAddress();

        foreach ($client->start() as $wire) {
            $oldSocket->sendTo($wire, $serverAddress);
        }

        $this->waitFor(
            static function () use ($client, &$serverConnection): bool {
                return $client->isConnected()
                    && $client->isHandshakeConfirmed()
                    && $serverConnection instanceof QuicConnection
                    && $serverConnection->isConnected();
            },
            2.0,
        );
        self::assertArrayHasKey($oldPeer, $server->connections());
        self::assertCount(1, $server->connections());

        $newSocket = new UdpSocket('127.0.0.1:0');
        $this->attachClientSocket($client, $newSocket, $serverAddress);
        $newSocket->start();
        $newPeer = $newSocket->getAddress();
        self::assertNotSame($oldPeer, $newPeer);
        $oldSocket->stop();

        $streamId = $client->openBidirectionalStream();
        $client->writeStream($streamId, 'after-migration', true);

        foreach ($client->flush() as $wire) {
            $newSocket->sendTo($wire, $serverAddress);
        }

        $this->waitFor(
            static function () use ($client, &$serverConnection, &$serverStreams, &$clientStreams, $streamId): bool {
                return $serverConnection !== null
                    && $serverConnection->isPathValidated()
                    && $serverStreams !== []
                    && $clientStreams !== []
                    && $client->isStreamFinished($streamId);
            },
            3.0,
        );

        self::assertSame([[$streamId, 'after-migration', true]], $serverStreams);
        self::assertSame([[$streamId, 'echo:after-migration', true]], $clientStreams);
        self::assertSame('echo:after-migration', $client->receivedStreamData($streamId));
        self::assertNotNull($serverConnection);
        self::assertTrue($serverConnection->isPathValidated());
        self::assertCount(1, $server->connections());
        self::assertArrayHasKey($newPeer, $server->connections());
        self::assertArrayNotHasKey($oldPeer, $server->connections());

        $client->sendDatagram('migrated-datagram');

        foreach ($client->flush() as $wire) {
            $newSocket->sendTo($wire, $serverAddress);
        }

        $this->waitFor(static function () use (&$serverDatagrams): bool {
            return $serverDatagrams !== [];
        }, 2.0);
        self::assertSame(['migrated-datagram'], $serverDatagrams);

        $newSocket->stop();
        $server->stop();
    }

    private function attachClientSocket(QuicConnection $connection, UdpSocket $socket, string $serverAddress): void
    {
        $socket->onDatagram(static function (UdpDatagram $datagram) use ($connection, $socket, $serverAddress): void {
            foreach ($connection->receiveDatagram($datagram->data) as $wire) {
                $socket->sendTo($wire, $serverAddress);
            }

            foreach ($connection->flush() as $wire) {
                $socket->sendTo($wire, $serverAddress);
            }
        });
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
        $certificate = @\openssl_csr_sign($csr, null, $key, 365, ['digest_alg' => 'sha256'], 12345);
        self::assertNotFalse($certificate);
        $pem = '';
        self::assertTrue(\openssl_x509_export($certificate, $pem));

        return [$key, $pem];
    }
}
