<?php

declare(strict_types=1);

namespace Renesans\Quic\Tests;

use OpenSSLAsymmetricKey;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Renesans\Quic\ConnectionId;
use Renesans\Quic\Tls\CertificateVerify;
use Renesans\Quic\Tls\EarlyDataReplayCache;
use Renesans\Quic\Tls\InMemoryEarlyDataReplayCache;
use Renesans\Quic\Tls\Internal\RedisEarlyDataReplayCache;
use Renesans\Quic\Tls\ServerTicketStore;
use Renesans\Quic\Tls\Tls13Client;
use Renesans\Quic\Tls\Tls13Server;
use Renesans\Quic\Transport\TransportParameters;

final class EarlyDataReplayCacheTest extends TestCase
{
    #[Test]
    public function redisAdapterSharesReplayStateBetweenTicketStoreReplicas(): void
    {
        $now = 1_000_000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $backend = [];
        $ttlCalls = [];
        $setNxPx = static function (string $key, string $value, int $ttlMs) use (&$backend, &$now, &$ttlCalls): bool {
            $ttlCalls[] = $ttlMs;

            if (isset($backend[$key]) && $backend[$key]['expiresAt'] > $now) {
                return false;
            }

            $backend[$key] = ['value' => $value, 'expiresAt' => $now + $ttlMs];

            return true;
        };
        $cache = new RedisEarlyDataReplayCache($setNxPx, 'replay:', $clock);
        $replicaA = new ServerTicketStore($cache, $clock);
        $replicaB = new ServerTicketStore($cache, $clock);
        $ticket = 'shared-session-ticket';
        $psk = \str_repeat("\x11", 32);

        $replicaA->store($ticket, $psk, 60, 4096);
        $replicaB->store($ticket, $psk, 60, 4096);

        self::assertTrue($replicaA->consumeEarlyData($ticket));
        self::assertFalse($replicaB->consumeEarlyData($ticket));
        self::assertFalse($replicaA->consumeEarlyData($ticket));

        // PSK resumption remains available; only 0-RTT early data is consumed.
        self::assertNotNull($replicaB->get($ticket));
        self::assertCount(1, $backend);
        self::assertNotEmpty($ttlCalls);
        self::assertSame([60_000, 60_000], $ttlCalls);
        $key = (string) \array_key_first($backend);
        self::assertStringStartsWith('replay:', $key);
        self::assertStringNotContainsString($ticket, $key);
    }

    #[Test]
    public function expiredTicketsAndExpiredCacheClaimsAreRejected(): void
    {
        $now = 2_000_000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $backend = [];
        $setNxPx = static function (string $key, string $value, int $ttlMs) use (&$backend, &$now): bool {
            if (isset($backend[$key]) && $backend[$key]['expiresAt'] > $now) {
                return false;
            }

            $backend[$key] = ['value' => $value, 'expiresAt' => $now + $ttlMs];

            return true;
        };
        $cache = new RedisEarlyDataReplayCache($setNxPx, 'replay:', $clock);
        $store = new ServerTicketStore($cache, $clock);
        $ticket = 'expiring-ticket';
        $store->store($ticket, \str_repeat("\x22", 32), 10, 4096);

        $now += 11;
        self::assertFalse($store->consumeEarlyData($ticket));
        self::assertNull($store->get($ticket));
        self::assertFalse($cache->claim('another-ticket', $now));
        self::assertSame([], $backend);

        $now += 40;
        self::assertFalse($cache->claim('expired-ticket', $now - 1));
        self::assertSame([], $backend);
    }

    #[Test]
    public function defaultInMemoryCacheIsAtomicAndPrunesExpiredClaims(): void
    {
        $now = 3_000_000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $cache = new InMemoryEarlyDataReplayCache($clock);
        self::assertInstanceOf(EarlyDataReplayCache::class, $cache);

        self::assertTrue($cache->claim('ticket-1', $now + 10));
        self::assertFalse($cache->claim('ticket-1', $now + 10));
        self::assertSame(1, $cache->claimCount());

        $now += 11;
        self::assertSame(0, $cache->claimCount());
        self::assertTrue($cache->claim('ticket-1', $now + 10));
        self::assertFalse($cache->claim('ticket-expired', $now));
    }

    #[Test]
    public function resumedTlsHandshakeAcrossReplicasRejectsReplayedEarlyData(): void
    {
        [$privateKey, $certificatePem] = self::generateCertificate();
        $now = 4_000_000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $backend = [];
        $setNxPx = static function (string $key, string $value, int $ttlMs) use (&$backend, &$now): bool {
            if (isset($backend[$key]) && $backend[$key]['expiresAt'] > $now) {
                return false;
            }

            $backend[$key] = ['value' => $value, 'expiresAt' => $now + $ttlMs];

            return true;
        };
        $cache = new RedisEarlyDataReplayCache($setNxPx, 'replay:', $clock);
        $replicaA = new ServerTicketStore($cache, $clock);
        $serverParameters = TransportParameters::defaults(new ConnectionId('server'))->encode();
        $clientParameters = TransportParameters::defaults(new ConnectionId('client'))->encode();

        $server = new Tls13Server(
            $privateKey,
            $certificatePem,
            CertificateVerify::ECDSA_SECP256R1_SHA256,
            'h3',
            $serverParameters,
            null,
            $replicaA,
        );
        $client = new Tls13Client('h3', $clientParameters, insecure: true);
        $this->tlsHandshake($client, $server);
        $client->receive($server->issueNewSessionTicket(3600, 0, 4096)->encode());
        $ticket = $client->resumptionTicket();
        self::assertNotNull($ticket);

        $replicaB = new ServerTicketStore($cache, $clock);
        $replicaB->store($ticket->ticket, $ticket->psk, 3600, 4096);

        $acceptedServer = new Tls13Server(
            $privateKey,
            $certificatePem,
            CertificateVerify::ECDSA_SECP256R1_SHA256,
            'h3',
            $serverParameters,
            null,
            $replicaA,
        );
        $acceptedClient = new Tls13Client('h3', $clientParameters, resumptionTicket: $ticket, insecure: true);
        $acceptedOutputs = $acceptedServer->receive($acceptedClient->start()->encode());
        self::assertTrue($acceptedServer->isEarlyDataAccepted());
        self::assertNotNull($acceptedServer->earlyKeys());
        foreach ($acceptedOutputs as $output) {
            $acceptedClient->receive($output->encode());
        }
        self::assertTrue($acceptedClient->earlyDataAccepted());

        $replayServer = new Tls13Server(
            $privateKey,
            $certificatePem,
            CertificateVerify::ECDSA_SECP256R1_SHA256,
            'h3',
            $serverParameters,
            null,
            $replicaB,
        );
        $replayClient = new Tls13Client('h3', $clientParameters, resumptionTicket: $ticket, insecure: true);
        $replayOutputs = $replayServer->receive($replayClient->start()->encode());
        self::assertFalse($replayServer->isEarlyDataAccepted());
        self::assertNull($replayServer->earlyKeys());
        foreach ($replayOutputs as $output) {
            $replayClient->receive($output->encode());
        }
        self::assertFalse($replayClient->earlyDataAccepted());
    }

    private function tlsHandshake(Tls13Client $client, Tls13Server $server): void
    {
        $serverOutputs = $server->receive($client->start()->encode());
        $clientOutputs = [];

        foreach ($serverOutputs as $output) {
            $clientOutputs = [...$clientOutputs, ...$client->receive($output->encode())];
        }

        foreach ($clientOutputs as $output) {
            $server->receive($output->encode());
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
