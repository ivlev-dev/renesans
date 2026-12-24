<?php

declare(strict_types=1);

namespace Renesans\Quic;

use InvalidArgumentException;
use OpenSSLAsymmetricKey;
use Renesans\Quic\Crypto\StatelessReset;
use Renesans\Quic\Packet\LongPacketType;
use Renesans\Quic\Tls\CertificateValidator;
use Renesans\Quic\Tls\CertificateVerify;
use Renesans\Quic\Tls\ServerTicketStore;
use Renesans\EventLoop\Loop;
use Renesans\EventLoop\Timer;
use Renesans\Quic\Transport\TransportParameters;
use Renesans\Server\UdpDatagram;
use Renesans\Server\UdpSocket;

/**
 * UDP server binding QUIC connections per peer address.
 */
final class QuicServer
{
    private readonly UdpSocket $socket;

    /** @var array<string, QuicConnection> */
    private array $connections = [];

    /** @var list<callable(QuicConnection): void> */
    private array $connectionCallbacks = [];

    private bool $running = false;

    private ?Timer $timeoutTimer = null;

    private readonly string $retrySecret;

    private readonly string $statelessResetSecret;

    private readonly ?\Closure $clock;

    /** @var array<string, array{tokens: float, updatedAt: float}> */
    private array $rateLimitBuckets = [];

    /** @var array<int, true> */
    private array $notifiedConnections = [];

    /** @var array<string, float> */
    private array $connectionCreatedAt = [];

    private const int MAX_RATE_LIMIT_BUCKETS = 4096;

    private const float UNVALIDATED_CONNECTION_TTL = 60.0;

    private const int DEFAULT_MAX_IDLE_TIMEOUT_MS = 30_000;

    private readonly TransportParameters $parameters;

    /**
     * @param OpenSSLAsymmetricKey|string $privateKey
     * @param (\Closure(): float)|null    $clock optional monotonic/epoch clock for tests
     */
    public function __construct(
        string $address,
        private readonly string $certificate,
        private readonly OpenSSLAsymmetricKey|string $privateKey,
        ?TransportParameters $parameters = null,
        private readonly int $signatureScheme = CertificateVerify::ECDSA_SECP256R1_SHA256,
        private readonly string $alpn = 'h3',
        private readonly bool $requireRetry = true,
        private readonly ?CertificateValidator $clientCertificateValidator = null,
        private readonly ?ServerTicketStore $ticketStore = null,
        ?string $retrySecret = null,
        private readonly int $retryTokenTtl = 60,
        ?string $statelessResetSecret = null,
        private readonly int $maxConnections = 1024,
        private readonly int $maxConnectionsPerPeer = 8,
        private readonly float $rateLimitPerSecond = 100.0,
        private readonly int $rateLimitBurst = 200,
        ?\Closure $clock = null,
    ) {
        if ($this->alpn === '') {
            throw new InvalidArgumentException('ALPN must not be empty');
        }

        if ($this->retryTokenTtl < 0) {
            throw new InvalidArgumentException('Retry token TTL must not be negative');
        }

        if ($this->maxConnections < 1) {
            throw new InvalidArgumentException('maxConnections must be positive');
        }

        if ($this->maxConnectionsPerPeer < 1) {
            throw new InvalidArgumentException('maxConnectionsPerPeer must be positive');
        }

        if ($this->rateLimitPerSecond <= 0.0 || !\is_finite($this->rateLimitPerSecond)) {
            throw new InvalidArgumentException('rateLimitPerSecond must be positive');
        }

        if ($this->rateLimitBurst < 1) {
            throw new InvalidArgumentException('rateLimitBurst must be positive');
        }

        if ($parameters === null) {
            $parameters = TransportParameters::defaults();
            $parameters->maxIdleTimeout = self::DEFAULT_MAX_IDLE_TIMEOUT_MS;
        }

        $this->parameters = $parameters;
        $this->clock = $clock;
        $this->retrySecret = $retrySecret ?? \random_bytes(32);
        $this->statelessResetSecret = $statelessResetSecret ?? \random_bytes(32);
        $this->socket = new UdpSocket($address);
        $this->socket->onDatagram($this->handleDatagram(...));
    }

    /**
     * @param callable(QuicConnection): void $callback
     */
    public function onConnection(callable $callback): self
    {
        $this->connectionCallbacks[] = $callback;

        return $this;
    }

    public function start(): void
    {
        $this->socket->start();
        $this->running = true;
        $this->scheduleTimeout();
    }

    public function stop(): void
    {
        if (!$this->running) {
            return;
        }

        $this->timeoutTimer?->cancel();
        $this->timeoutTimer = null;

        foreach ($this->connections as $connection) {
            if (!$connection->isClosed()) {
                $connection->close();
            }
        }

        $this->connections = [];
        $this->connectionCreatedAt = [];
        $this->notifiedConnections = [];
        $this->socket->stop();
        $this->running = false;
    }

    public function isRunning(): bool
    {
        return $this->running;
    }

    public function getAddress(): string
    {
        return $this->socket->getAddress();
    }

    public function getHost(): string
    {
        return $this->socket->getHost();
    }

    public function getPort(): int
    {
        return $this->socket->getPort();
    }

    /**
     * @return array<string, QuicConnection>
     */
    public function connections(): array
    {
        return $this->connections;
    }

    private function handleDatagram(UdpDatagram $datagram): void
    {
        $now = $this->now();
        $peer = $datagram->peer;
        $peerIp = self::peerIp($peer);

        if (!$this->allowDatagramFrom($peerIp, $now)) {
            return;
        }

        $this->pruneStaleConnections($now);

        if ($datagram->data === '') {
            return;
        }

        $connection = $this->connections[$peer] ?? null;
        $created = false;
        $migrated = false;

        if ($connection === null) {
            $connection = $this->findConnectionByDestinationId($datagram->data);

            if ($connection !== null) {
                $oldPeer = \array_search($connection, $this->connections, true);
                $this->connections[$peer] = $connection;

                if (\is_string($oldPeer) && $oldPeer !== $peer) {
                    unset($this->connections[$oldPeer], $this->connectionCreatedAt[$oldPeer]);
                    $migrated = true;
                }
            }
        }

        if ($connection === null && (\ord($datagram->data[0]) & 0x80) === 0) {
            $this->sendStatelessReset($datagram);

            return;
        }

        if ($connection === null) {
            if (!self::isPlausibleInitialDatagram($datagram->data)) {
                return;
            }

            if (!$this->canAcceptNewConnection($peerIp)) {
                return;
            }

            $connection = QuicConnection::server(
                $this->certificate,
                $this->privateKey,
                $this->parameters,
                $this->signatureScheme,
                $this->alpn,
                $this->requireRetry,
                $this->retrySecret,
                $this->clientCertificateValidator,
                $this->ticketStore,
                $peer,
                $this->retryTokenTtl,
                $this->statelessResetSecret,
            );
            $this->connections[$peer] = $connection;
            $this->connectionCreatedAt[$peer] = $now;
            $created = true;
        }

        try {
            $outgoing = $connection->receiveDatagram($datagram->data, $now);
        } catch (QuicException) {
            if ($created || !$connection->isConnected() || $connection->isClosed()) {
                unset($this->connections[$peer], $this->connectionCreatedAt[$peer]);
                $this->forgetConnectionNotification($connection);
            }

            return;
        }

        if (!$this->isConnectionNotified($connection)
            && ($connection->isAddressValidated() || $connection->isEarlyDataAccepted())) {
            $this->markConnectionNotified($connection);

            foreach ($this->connectionCallbacks as $callback) {
                $callback($connection);
            }

            $outgoing = [...$outgoing, ...$connection->flush($now)];
        }

        if ($migrated) {
            try {
                $outgoing = [...$outgoing, ...$connection->initiatePathChallenge()];
            } catch (QuicException) {
                // Path challenge after migration is best-effort; loss recovery handles failures.
            }
        }

        foreach ($outgoing as $wire) {
            $this->socket->sendTo($wire, $peer);
        }

        if ($connection->isClosed()) {
            unset($this->connections[$peer], $this->connectionCreatedAt[$peer]);
            $this->forgetConnectionNotification($connection);
        }

        $this->scheduleTimeout();
    }

    private function now(): float
    {
        return $this->clock !== null ? ($this->clock)() : \microtime(true);
    }

    private function allowDatagramFrom(string $peerIp, float $now): bool
    {
        $bucket = $this->rateLimitBuckets[$peerIp] ?? [
            'tokens' => (float) $this->rateLimitBurst,
            'updatedAt' => $now,
        ];

        $elapsed = \max(0.0, $now - $bucket['updatedAt']);
        $tokens = \min(
            (float) $this->rateLimitBurst,
            $bucket['tokens'] + $elapsed * $this->rateLimitPerSecond,
        );

        if ($tokens < 1.0) {
            $this->rateLimitBuckets[$peerIp] = ['tokens' => $tokens, 'updatedAt' => $now];

            return false;
        }

        $this->rateLimitBuckets[$peerIp] = ['tokens' => $tokens - 1.0, 'updatedAt' => $now];

        if (\count($this->rateLimitBuckets) > self::MAX_RATE_LIMIT_BUCKETS) {
            $this->pruneRateLimitBuckets($now);
        }

        return true;
    }

    private function pruneRateLimitBuckets(float $now): void
    {
        foreach ($this->rateLimitBuckets as $ip => $bucket) {
            if ($now - $bucket['updatedAt'] > 60.0) {
                unset($this->rateLimitBuckets[$ip]);
            }
        }

        while (\count($this->rateLimitBuckets) > self::MAX_RATE_LIMIT_BUCKETS) {
            $oldestIp = null;
            $oldestAt = \INF;

            foreach ($this->rateLimitBuckets as $ip => $bucket) {
                if ($bucket['updatedAt'] < $oldestAt) {
                    $oldestAt = $bucket['updatedAt'];
                    $oldestIp = $ip;
                }
            }

            if ($oldestIp === null) {
                break;
            }

            unset($this->rateLimitBuckets[$oldestIp]);
        }
    }

    private function canAcceptNewConnection(string $peerIp): bool
    {
        if (\count($this->connections) >= $this->maxConnections) {
            return false;
        }

        $perPeer = 0;

        foreach (\array_keys($this->connections) as $existingPeer) {
            if (self::peerIp($existingPeer) === $peerIp) {
                $perPeer++;
            }
        }

        return $perPeer < $this->maxConnectionsPerPeer;
    }

    private function pruneStaleConnections(float $now): void
    {
        foreach ($this->connections as $peer => $connection) {
            if ($connection->isClosed()) {
                unset($this->connections[$peer], $this->connectionCreatedAt[$peer]);
                $this->forgetConnectionNotification($connection);

                continue;
            }

            $createdAt = $this->connectionCreatedAt[$peer] ?? null;

            if ($createdAt === null || $connection->isAddressValidated() || $connection->isConnected()) {
                continue;
            }

            if ($now - $createdAt > self::UNVALIDATED_CONNECTION_TTL) {
                unset($this->connections[$peer], $this->connectionCreatedAt[$peer]);
                $this->forgetConnectionNotification($connection);
            }
        }
    }

    private function isConnectionNotified(QuicConnection $connection): bool
    {
        return isset($this->notifiedConnections[\spl_object_id($connection)]);
    }

    private function markConnectionNotified(QuicConnection $connection): void
    {
        $this->notifiedConnections[\spl_object_id($connection)] = true;
    }

    private function forgetConnectionNotification(QuicConnection $connection): void
    {
        unset($this->notifiedConnections[\spl_object_id($connection)]);
    }

    private static function peerIp(string $peer): string
    {
        if (\str_starts_with($peer, '[')) {
            $end = \strpos($peer, ']');

            if ($end !== false) {
                return \substr($peer, 1, $end - 1);
            }
        }

        $colon = \strrpos($peer, ':');

        if ($colon !== false && \substr_count($peer, ':') === 1) {
            return \substr($peer, 0, $colon);
        }

        return $peer;
    }

    private static function isPlausibleInitialDatagram(string $data): bool
    {
        $length = \strlen($data);

        if ($length < 1200) {
            return false;
        }

        $first = \ord($data[0]);

        if (($first & 0xC0) !== 0xC0) {
            return false;
        }

        if (LongPacketType::fromHeaderByte($first) !== LongPacketType::Initial) {
            return false;
        }

        /** @var array{1: int}|false $unpacked */
        $unpacked = \unpack('N', $data, 1);

        if ($unpacked === false || $unpacked[1] !== PacketCodec::VERSION_1) {
            return false;
        }

        $offset = 5;
        $destinationLength = \ord($data[$offset++]);

        if ($destinationLength < 1 || $destinationLength > ConnectionId::MAX_LENGTH) {
            return false;
        }

        $offset += $destinationLength;
        $sourceLength = \ord($data[$offset++]);

        if ($sourceLength > ConnectionId::MAX_LENGTH) {
            return false;
        }

        $offset += $sourceLength;

        try {
            $tokenLength = VarInt::decode($data, $offset);

            if ($tokenLength > $length - $offset) {
                return false;
            }

            $offset += $tokenLength;
            $packetLength = VarInt::decode($data, $offset);

            return $packetLength >= 1 && $offset + $packetLength <= $length;
        } catch (QuicException) {
            return false;
        }
    }

    private function sendStatelessReset(UdpDatagram $datagram): void
    {
        $packet = $datagram->data;
        $length = \strlen($packet);

        if ($length <= StatelessReset::MIN_PACKET_LENGTH) {
            return;
        }

        $maxLength = \min($length - 1, 64);

        // Server connection IDs are 8 bytes; derive the reset token from the
        // destination CID the peer used so the peer can match it locally.
        $destinationId = \substr($packet, 1, 8);
        $token = StatelessReset::createToken($this->statelessResetSecret, $destinationId);
        $this->socket->sendTo(StatelessReset::createPacket($token, $maxLength), $datagram->peer);
    }

    private function findConnectionByDestinationId(string $datagram): ?QuicConnection
    {
        $length = \strlen($datagram);

        if ($length < 1) {
            return null;
        }

        if ((\ord($datagram[0]) & 0x80) !== 0) {
            if ($length < 6) {
                return null;
            }

            $idLength = \ord($datagram[5]);

            if ($idLength < 1 || 6 + $idLength > $length) {
                return null;
            }

            $destinationId = \substr($datagram, 6, $idLength);
        } else {
            if ($length < 9) {
                return null;
            }

            $destinationId = \substr($datagram, 1, 8);
        }

        foreach ($this->connections as $connection) {
            if ($connection->matchesLocalConnectionId($destinationId)) {
                return $connection;
            }
        }

        return null;
    }

    private function scheduleTimeout(): void
    {
        $this->timeoutTimer?->cancel();
        $this->timeoutTimer = null;

        if (!$this->running) {
            return;
        }

        $earliest = null;
        $now = $this->now();

        foreach ($this->connections as $connection) {
            $timeout = $connection->nextTimeout($now);

            if ($timeout !== null && ($earliest === null || $timeout < $earliest)) {
                $earliest = $timeout;
            }
        }

        if ($earliest === null) {
            return;
        }

        $this->timeoutTimer = Loop::delay(\max(0.001, $earliest), function (): void {
            $this->timeoutTimer = null;

            if (!$this->running) {
                return;
            }

            $now = $this->now();

            foreach ($this->connections as $peer => $connection) {
                try {
                    $outgoing = $connection->onTimeout($now);
                } catch (QuicException) {
                    continue;
                }

                foreach ($outgoing as $wire) {
                    $this->socket->sendTo($wire, $peer);
                }

                if ($connection->isClosed()) {
                    unset($this->connections[$peer], $this->connectionCreatedAt[$peer]);
                    $this->forgetConnectionNotification($connection);
                }
            }

            $this->scheduleTimeout();
        });
    }
}
