<?php

declare(strict_types=1);

namespace Renesans\Quic\Tests;

use InvalidArgumentException;
use OpenSSLAsymmetricKey;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Quic\Crypto\StatelessReset;
use Renesans\Quic\Packet\RetryPacket;
use Renesans\Quic\PacketCodec;
use Renesans\Quic\QuicConnection;

final class RetryStatelessResetTest extends TestCase
{
    #[Test]
    public function statelessResetHelperCreatesAndVerifiesTokensAndPackets(): void
    {
        $secret = \str_repeat("\x42", 32);
        $connectionId = '12345678';
        $token = StatelessReset::createToken($secret, $connectionId);
        self::assertSame(16, \strlen($token));
        self::assertTrue(StatelessReset::verifyToken($secret, $connectionId, $token));
        self::assertFalse(StatelessReset::verifyToken($secret, '87654321', $token));
        self::assertFalse(StatelessReset::verifyToken('other-secret', $connectionId, $token));

        $tampered = $token;
        $tampered[0] = \chr(\ord($tampered[0]) ^ 0xFF);
        self::assertFalse(StatelessReset::verifyToken($secret, $connectionId, $tampered));

        $packet = StatelessReset::createPacket($token, 21, \str_repeat("\x00", 5));
        self::assertSame(21, \strlen($packet));
        self::assertSame(0x40, \ord($packet[0]));
        self::assertTrue(StatelessReset::matchesPacket($packet, $token));
        self::assertFalse(StatelessReset::matchesPacket($packet, $tampered));

        $badPacket = $packet;
        $badPacket[\strlen($badPacket) - 1] = \chr(\ord($badPacket[\strlen($badPacket) - 1]) ^ 0xFF);
        self::assertFalse(StatelessReset::matchesPacket($badPacket, $token));
        self::assertFalse(StatelessReset::matchesPacket(\substr($packet, 0, 20), $token));

        $this->expectException(InvalidArgumentException::class);
        StatelessReset::createPacket($token, 20, \str_repeat("\x00", 4));
    }

    #[Test]
    public function retryTokenExpiresAfterConfiguredTtl(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $now = 1000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $client = QuicConnection::client(insecure: true);
        $server = QuicConnection::server(
            $certificatePem,
            $privateKey,
            requireRetry: true,
            retryTokenTtl: 30,
            retryPeerAddress: '127.0.0.1:5000',
            clock: $clock,
        );
        $initial = $client->start();
        $retry = $server->receiveDatagram($initial[0]);
        self::assertCount(1, $retry);
        $clientRetry = $client->receiveDatagram($retry[0]);
        self::assertNotEmpty($clientRetry);

        $now = 1031;
        self::assertSame([], $server->receiveDatagram($clientRetry[0]));
        self::assertFalse($server->isConnected());
    }

    #[Test]
    public function retryTokenIsBoundToPeerAddressAndOriginalDestinationId(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $now = 2000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $secret = 'shared-retry-secret';
        $serverA = QuicConnection::server(
            $certificatePem,
            $privateKey,
            requireRetry: true,
            retrySecret: $secret,
            retryPeerAddress: '127.0.0.1:5000',
            clock: $clock,
        );
        $clientA = QuicConnection::client(insecure: true);
        $initialA = $clientA->start();
        $retryA = $serverA->receiveDatagram($initialA[0]);
        self::assertCount(1, $retryA);
        $retryPacketA = PacketCodec::decode($retryA[0]);
        self::assertInstanceOf(RetryPacket::class, $retryPacketA);
        $clientRetryA = $clientA->receiveDatagram($retryA[0]);
        self::assertNotEmpty($clientRetryA);
        $localConnectionId = $serverA->localConnectionId();

        // A fresh stateless server with the same secret/local CID/peer accepts the token.
        $statelessServer = QuicConnection::server(
            $certificatePem,
            $privateKey,
            requireRetry: true,
            retrySecret: $secret,
            retryPeerAddress: '127.0.0.1:5000',
            clock: $clock,
            localConnectionId: $localConnectionId,
        );
        self::assertNotEmpty($statelessServer->receiveDatagram($clientRetryA[0]));
        self::assertNotNull($statelessServer->peerConnectionId());

        // Same token from a different peer address is rejected.
        $otherPeerServer = QuicConnection::server(
            $certificatePem,
            $privateKey,
            requireRetry: true,
            retrySecret: $secret,
            retryPeerAddress: '127.0.0.1:5001',
            clock: $clock,
            localConnectionId: $localConnectionId,
        );
        self::assertSame([], $otherPeerServer->receiveDatagram($clientRetryA[0]));
        self::assertNull($otherPeerServer->peerConnectionId());

        // Tampered token bytes are rejected.
        $tamperedWire = $clientRetryA[0];
        $tokenPosition = \strpos($tamperedWire, $retryPacketA->retryToken);
        self::assertIsInt($tokenPosition);
        $tamperedWire[$tokenPosition + \strlen($retryPacketA->retryToken) - 1] =
            \chr(\ord($tamperedWire[$tokenPosition + \strlen($retryPacketA->retryToken) - 1]) ^ 0x01);
        $tamperedServer = QuicConnection::server(
            $certificatePem,
            $privateKey,
            requireRetry: true,
            retrySecret: $secret,
            retryPeerAddress: '127.0.0.1:5000',
            clock: $clock,
            localConnectionId: $localConnectionId,
        );
        self::assertSame([], $tamperedServer->receiveDatagram($tamperedWire));
        self::assertNull($tamperedServer->peerConnectionId());

        // A valid token minted for another original destination CID is rejected
        // by the connection that issued its Retry for a different ODCID.
        $serverOther = QuicConnection::server(
            $certificatePem,
            $privateKey,
            requireRetry: true,
            retrySecret: $secret,
            retryPeerAddress: '127.0.0.1:5000',
            clock: $clock,
            localConnectionId: $localConnectionId,
        );
        $clientB = QuicConnection::client(insecure: true);
        $initialB = $clientB->start();
        $retryB = $serverOther->receiveDatagram($initialB[0]);
        self::assertCount(1, $retryB);
        $clientRetryB = $clientB->receiveDatagram($retryB[0]);
        self::assertNotEmpty($clientRetryB);
        self::assertSame([], $serverA->receiveDatagram($clientRetryB[0]));
        self::assertFalse($serverA->isConnected());
    }

    #[Test]
    public function clientClosesConnectionOnValidStatelessReset(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $resetSecret = \str_repeat("\x77", 32);
        $client = QuicConnection::client(insecure: true);
        $server = QuicConnection::server(
            $certificatePem,
            $privateKey,
            statelessResetSecret: $resetSecret,
        );
        $closed = false;
        $client->onClose(static function () use (&$closed): void {
            $closed = true;
        });
        $this->exchange($client, $server, $client->start());
        self::assertTrue($client->isConnected());

        $token = $client->statelessResetToken();
        self::assertNotNull($token);
        self::assertSame(
            StatelessReset::createToken($resetSecret, $server->localConnectionId()->bytes),
            $token,
        );

        $client->receiveDatagram(StatelessReset::createPacket($token, 32));
        self::assertTrue($closed);
        self::assertTrue($client->isClosed());
    }

    #[Test]
    public function invalidStatelessResetTokenDoesNotCloseConnection(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $client = QuicConnection::client(insecure: true);
        $server = QuicConnection::server(
            $certificatePem,
            $privateKey,
            statelessResetSecret: \str_repeat("\x77", 32),
        );
        $this->exchange($client, $server, $client->start());
        self::assertTrue($client->isConnected());

        $wrongReset = StatelessReset::createPacket(\str_repeat("\x00", 16), 32);

        try {
            $client->receiveDatagram($wrongReset);
            self::fail('Corrupted short packet must be rejected');
        } catch (\Renesans\Quic\QuicException) {
            self::assertFalse($client->isClosed());
        }
    }

    /**
     * @param list<string> $initial
     */
    private function exchange(QuicConnection $client, QuicConnection $server, array $initial): void
    {
        $toServer = [...$initial, ...$client->flush()];

        for ($round = 0; $round < 100; $round++) {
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
