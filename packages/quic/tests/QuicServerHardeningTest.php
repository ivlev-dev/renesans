<?php

declare(strict_types=1);

namespace Renesans\Quic\Tests;

use OpenSSLAsymmetricKey;
use OpenSSLCertificate;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\EventLoop\EventLoop;
use Renesans\EventLoop\Loop;
use Renesans\Quic\PacketCodec;
use Renesans\Quic\QuicClient;
use Renesans\Quic\QuicConnection;
use Renesans\Quic\QuicServer;
use Renesans\Server\UdpDatagram;
use Renesans\Server\UdpSocket;
use Renesans\Quic\Packet\RetryPacket;
use Time\Duration;

final class QuicServerHardeningTest extends TestCase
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
    public function serverStartsUnvalidatedAndCompletesHandshakeWithoutRetryWithinThreeTimesLimit(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $client = QuicConnection::client(insecure: true);
        $server = QuicConnection::server($certificatePem, $privateKey, requireRetry: false);
        self::assertFalse($server->isAddressValidated());

        $initial = $client->start();
        self::assertNotEmpty($initial);
        $outgoing = [];

        foreach ($initial as $datagram) {
            $outgoing = [...$outgoing, ...$server->receiveDatagram($datagram)];
        }

        $sentBytes = \array_sum(\array_map(\strlen(...), $outgoing));
        self::assertGreaterThan(0, $sentBytes);
        self::assertLessThanOrEqual(3 * \strlen($initial[0]), $sentBytes);
        self::assertFalse($server->isClosed());

        $toServer = [];

        foreach ($outgoing as $datagram) {
            $toServer = [...$toServer, ...$client->receiveDatagram($datagram)];
        }

        for ($round = 0; $round < 20 && (!$client->isConnected() || !$server->isConnected()); $round++) {
            $toClient = [];

            foreach ($toServer as $datagram) {
                $toClient = [...$toClient, ...$server->receiveDatagram($datagram)];
            }

            $toServer = [];

            foreach ($toClient as $datagram) {
                $toServer = [...$toServer, ...$client->receiveDatagram($datagram)];
            }
        }

        self::assertTrue($client->isConnected());
        self::assertTrue($server->isConnected());
        self::assertTrue($server->isAddressValidated());
    }

    #[Test]
    public function serverNeverSendsMoreThanThreeTimesReceivedBeforeAddressValidation(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate(largeExtension: true);
        $client = QuicConnection::client(insecure: true);
        $server = QuicConnection::server($certificatePem, $privateKey, requireRetry: false);
        $initial = $client->start();
        self::assertNotEmpty($initial);

        $outgoing = [];

        foreach ($initial as $datagram) {
            $outgoing = [...$outgoing, ...$server->receiveDatagram($datagram)];
        }

        self::assertFalse($server->isAddressValidated());
        self::assertFalse($server->isClosed());
        self::assertLessThanOrEqual(3 * \strlen($initial[0]), \array_sum(\array_map(\strlen(...), $outgoing)));
    }

    #[Test]
    public function garbageDatagramsDoNotCreateConnectionsOrInvokeCallbacks(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $server = new QuicServer('127.0.0.1:0', $certificatePem, $privateKey);
        $callbackCount = 0;
        $server->onConnection(static function () use (&$callbackCount): void {
            $callbackCount++;
        });
        $server->start();
        $sender = new UdpSocket('127.0.0.1:0');
        $sender->start();

        try {
            $serverAddress = $server->getAddress();
            $sender->sendTo('', $serverAddress);
            $sender->sendTo('garbage', $serverAddress);
            $sender->sendTo("\x00\x01\x02\x03", $serverAddress);
            $sender->sendTo("\xE0" . \str_repeat("\x00", 1199), $serverAddress);
            $this->waitFor(static function (): bool {
                return false;
            }, 0.05, allowTimeout: true);

            self::assertSame(0, $callbackCount);
            self::assertSame([], $server->connections());
        } finally {
            $sender->stop();
            $server->stop();
        }
    }

    #[Test]
    public function connectionCallbackRunsOnlyAfterAddressValidationAndDefaultRetryIsEnabled(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $server = new QuicServer('127.0.0.1:0', $certificatePem, $privateKey);
        $callbackCalls = [];
        $serverConnected = false;
        $server->onConnection(static function (QuicConnection $connection) use (&$callbackCalls, &$serverConnected): void {
            $callbackCalls[] = [
                'validated' => $connection->isAddressValidated(),
                'connected' => $connection->isConnected(),
            ];
            $connection->onConnected(static function () use (&$serverConnected): void {
                $serverConnected = true;
            });
        });
        $server->start();
        $client = new QuicClient();

        try {
            $connection = $client->connect($server->getAddress(), insecure: true);
            $this->waitFor(static function () use ($connection, &$serverConnected): bool {
                return $connection->isConnected() && $connection->isHandshakeConfirmed() && $serverConnected;
            }, 2.0);

            self::assertCount(1, $callbackCalls);
            self::assertTrue($callbackCalls[0]['validated']);
            self::assertFalse($callbackCalls[0]['connected']);
            self::assertCount(1, $server->connections());
        } finally {
            $client->stop();
            $server->stop();
        }
    }

    #[Test]
    public function enforcesMaxConnectionsLimitForNewPeers(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $server = new QuicServer('127.0.0.1:0', $certificatePem, $privateKey, maxConnections: 1);
        $callbacks = 0;
        $server->onConnection(static function () use (&$callbacks): void {
            $callbacks++;
        });
        $server->start();
        $serverAddress = $server->getAddress();
        $firstClient = new QuicClient();
        $clientB = QuicConnection::client(insecure: true);
        $initialB = $clientB->start();
        $socketB = new UdpSocket('127.0.0.1:0');
        $socketB->start();

        try {
            $first = $firstClient->connect($serverAddress, insecure: true);
            $this->waitFor(static function () use ($first): bool {
                return $first->isConnected() && $first->isHandshakeConfirmed();
            }, 2.0);
            self::assertCount(1, $server->connections());
            self::assertSame(1, $callbacks);

            $socketB->sendTo($initialB[0], $serverAddress);
            $this->waitFor(static function (): bool {
                return false;
            }, 0.05, allowTimeout: true);

            self::assertCount(1, $server->connections());
            self::assertSame(1, $callbacks);
        } finally {
            $firstClient->stop();
            $socketB->stop();
            $server->stop();
        }
    }

    #[Test]
    public function enforcesMaxConnectionsPerPeerLimit(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $server = new QuicServer(
            '127.0.0.1:0',
            $certificatePem,
            $privateKey,
            maxConnections: 10,
            maxConnectionsPerPeer: 1,
        );
        $server->start();
        $client = new QuicClient();
        $secondClient = new QuicClient();

        try {
            $first = $client->connect($server->getAddress(), insecure: true);
            $this->waitFor(static function () use ($first): bool {
                return $first->isConnected() && $first->isHandshakeConfirmed();
            }, 2.0);
            self::assertCount(1, $server->connections());

            $second = $secondClient->connect($server->getAddress(), insecure: true);
            $deadline = \hrtime(true) + 150_000_000;

            while (\hrtime(true) < $deadline && !$second->isConnected()) {
                $this->loop->runOnce(Duration::fromMilliseconds(10));
            }

            self::assertFalse($second->isConnected());
            self::assertCount(1, $server->connections());
        } finally {
            $client->stop();
            $secondClient->stop();
            $server->stop();
        }
    }

    #[Test]
    public function enforcesPerIpRateLimitForNewInitialPackets(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $now = 1_000.0;
        $clock = static function () use (&$now): float {
            return $now;
        };
        $server = new QuicServer(
            '127.0.0.1:0',
            $certificatePem,
            $privateKey,
            rateLimitPerSecond: 0.001,
            rateLimitBurst: 1,
            clock: $clock,
        );
        $server->start();
        $serverAddress = $server->getAddress();
        $clientA = QuicConnection::client(insecure: true);
        $clientB = QuicConnection::client(insecure: true);
        $initialA = $clientA->start();
        $initialB = $clientB->start();
        $socketA = new UdpSocket('127.0.0.1:0');
        $socketB = new UdpSocket('127.0.0.1:0');
        $responses = [];
        $socketA->onDatagram(static function (UdpDatagram $datagram) use (&$responses): void {
            $responses[] = $datagram->data;
        });
        $socketA->start();
        $socketB->start();

        try {
            $socketA->sendTo($initialA[0], $serverAddress);
            $this->waitFor(static function () use (&$responses): bool {
                return $responses !== [];
            }, 1.0);
            self::assertInstanceOf(RetryPacket::class, PacketCodec::decode($responses[0]));

            $socketB->sendTo($initialB[0], $serverAddress);
            $this->waitFor(static function (): bool {
                return false;
            }, 0.05, allowTimeout: true);

            self::assertCount(0, $server->connections());
        } finally {
            $socketA->stop();
            $socketB->stop();
            $server->stop();
        }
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

    /**
     * @return array{0: OpenSSLAsymmetricKey, 1: string}
     */
    private static function generateCertificate(bool $largeExtension = false): array
    {
        $key = @\openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name' => 'prime256v1',
        ]);
        self::assertInstanceOf(OpenSSLAsymmetricKey::class, $key);

        if (!$largeExtension) {
            $csr = @\openssl_csr_new(['commonName' => 'localhost'], $key, ['digest_alg' => 'sha256']);
            self::assertInstanceOf(\OpenSSLCertificateSigningRequest::class, $csr);
            $certificate = @\openssl_csr_sign($csr, null, $key, 30, ['digest_alg' => 'sha256'], 12345);
            self::assertNotFalse($certificate);
            $pem = '';
            self::assertTrue(\openssl_x509_export($certificate, $pem));

            return [$key, $pem];
        }

        $config = \tempnam(\sys_get_temp_dir(), 'quic-large-cert-');
        self::assertIsString($config);
        $extensions = "[req]\ndistinguished_name=dn\n[dn]\n[ext]\n"
            . "basicConstraints=CA:FALSE\n"
            . "keyUsage=digitalSignature\n"
            . "extendedKeyUsage=serverAuth\n"
            . "subjectAltName=DNS:localhost\n"
            . "1.2.3.4=ASN1:UTF8String:" . \str_repeat('A', 8000) . "\n";
        self::assertNotFalse(\file_put_contents($config, $extensions));
        $csr = @\openssl_csr_new(
            ['commonName' => 'localhost'],
            $key,
            ['digest_alg' => 'sha256', 'config' => $config, 'req_extensions' => 'ext'],
        );
        self::assertInstanceOf(\OpenSSLCertificateSigningRequest::class, $csr);
        $certificate = @\openssl_csr_sign(
            $csr,
            null,
            $key,
            30,
            ['digest_alg' => 'sha256', 'config' => $config, 'x509_extensions' => 'ext'],
            12345,
        );
        @\unlink($config);
        self::assertNotFalse($certificate);
        $pem = '';
        self::assertTrue(\openssl_x509_export($certificate, $pem));

        return [$key, $pem];
    }
}
