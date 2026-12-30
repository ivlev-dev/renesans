<?php

declare(strict_types=1);

namespace Renesans\Quic;

use InvalidArgumentException;
use OpenSSLAsymmetricKey;
use Renesans\Quic\Crypto\RetryIntegrity;
use Renesans\Quic\Crypto\StatelessReset;
use Renesans\Quic\Internal\ConnectionRetryTokens;
use Renesans\Quic\Internal\LongHeaderParser;
use Renesans\Quic\Internal\MonotonicClock;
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

    /** @var array<string, QuicConnection> */
    private array $connectionsByDestinationId = [];

    /** @var array<int, list<string>> */
    private array $connectionDestinationIds = [];

    /** @var array<int, string> */
    private array $connectionPeers = [];

    /** @var list<callable(QuicConnection): void> */
    private array $connectionCallbacks = [];

    private bool $running = false;

    private ?Timer $timeoutTimer = null;

    /** @var array<int, float> */
    private array $connectionDeadlines = [];

    /** @var array<int, int> */
    private array $deadlineHeap = [];

    /** @var array<int, int> */
    private array $deadlineHeapPositions = [];

    private ?float $scheduledDeadline = null;

    private ?float $nextStalePruneAt = null;

    private readonly string $retrySecret;

    private readonly string $statelessResetSecret;

    private readonly ?\Closure $clock;

    /** @var array<string, array{tokens: float, updatedAt: float}> */
    private array $rateLimitBuckets = [];

    /** @var array<int, true> */
    private array $notifiedConnections = [];

    /** @var array<int, array{peer: string, receivedBytes: int, sentBytes: int, outgoing: list<string>, challenge: list<string>, challengeData: ?string, nextRetryAt: float, deadline: float, retryInterval: float, attempts: int}> */
    private array $pendingMigrations = [];

    private const float PENDING_MIGRATION_RETRY_INTERVAL = 0.05;

    private const float PENDING_MIGRATION_MAX_RETRY_INTERVAL = 0.25;

    private const float PENDING_MIGRATION_TTL = 1.0;

    /** @var array<string, float> */
    private array $connectionCreatedAt = [];

    private const int MAX_RATE_LIMIT_BUCKETS = 4096;

    private const float UNVALIDATED_CONNECTION_TTL = 60.0;

    private const int DEFAULT_MAX_IDLE_TIMEOUT_MS = 30_000;

    private readonly TransportParameters $parameters;

    /**
     * @param string|list<string> $certificate
     * @param OpenSSLAsymmetricKey|string $privateKey
     * @param (\Closure(): float)|null    $clock optional monotonic/epoch clock for tests
     */
    public function __construct(
        string $address,
        private readonly string|array $certificate,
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
        $this->scheduledDeadline = null;

        foreach ($this->connections as $connection) {
            if (!$connection->isClosed()) {
                $connection->close();
            }
        }

        $this->connections = [];
        $this->connectionsByDestinationId = [];
        $this->connectionDestinationIds = [];
        $this->connectionPeers = [];
        $this->connectionCreatedAt = [];
        $this->notifiedConnections = [];
        $this->pendingMigrations = [];
        $this->connectionDeadlines = [];
        $this->deadlineHeap = [];
        $this->deadlineHeapPositions = [];
        $this->nextStalePruneAt = null;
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
        $active = [];

        foreach ($this->connections as $peer => $connection) {
            if (!$connection->isClosed()) {
                $active[$peer] = $connection;
            }
        }

        return $active;
    }

    private function handleDatagram(UdpDatagram $datagram): void
    {
        try {
            $this->processDatagram($datagram);
        } catch (\Throwable $error) {
            $this->handleDatagramError($datagram, $error);
        }
    }

    private function handleDatagramError(UdpDatagram $datagram, \Throwable $error): void
    {
        $now = $this->now();
        $peer = $datagram->peer;
        $connection = $this->connections[$peer] ?? null;

        if ($connection === null) {
            try {
                $connection = $this->findConnectionByDestinationId($datagram->data);
            } catch (\Throwable) {
                $connection = null;
            }
        }

        if ($connection !== null) {
            $connectionId = \spl_object_id($connection);
            $ownerPeer = $this->connectionPeers[$connectionId] ?? null;
            $pending = $this->pendingMigrations[$connectionId] ?? null;

            if ($ownerPeer !== $peer) {
                if ($pending !== null && $pending['peer'] === $peer) {
                    unset($this->pendingMigrations[$connectionId]);
                    $connection->cancelPathChallenge();
                    $this->refreshConnectionDeadline($connection, $now);
                }

                \error_log(sprintf(
                    'QUIC server rejected datagram error from %s: %s: %s',
                    $peer,
                    $error::class,
                    $error->getMessage(),
                ));

                return;
            }

            \error_log(sprintf(
                'QUIC server aborted connection for %s: %s: %s',
                $peer,
                $error::class,
                $error->getMessage(),
            ));

            try {
                $this->abortConnection($connection, $peer, $error, $now);
            } catch (\Throwable $abortError) {
                \error_log(sprintf(
                    'QUIC server cleanup failed for %s: %s: %s',
                    $peer,
                    $abortError::class,
                    $abortError->getMessage(),
                ));

                try {
                    $this->removeConnection($connection);
                } catch (\Throwable $removeError) {
                    \error_log(sprintf(
                        'QUIC server removal failed for %s: %s: %s',
                        $peer,
                        $removeError::class,
                        $removeError->getMessage(),
                    ));
                }
            }

            return;
        }

        \error_log(sprintf(
            'QUIC server dropped datagram from %s with error: %s: %s',
            $peer,
            $error::class,
            $error->getMessage(),
        ));
    }

    private function processDatagram(UdpDatagram $datagram): void
    {
        $now = $this->now();
        $peer = $datagram->peer;
        $peerIp = self::peerIp($peer);

        if (!$this->allowDatagramFrom($peerIp, $now)) {
            return;
        }

        if ($this->nextStalePruneAt === null || $now >= $this->nextStalePruneAt) {
            $this->pruneStaleConnections($now);
            $this->nextStalePruneAt = $now + 1.0;
        }

        $this->pruneExpiredPendingMigrations($now);

        if ($datagram->data === '') {
            return;
        }

        $connection = $this->connections[$peer] ?? null;
        $migrationCandidate = false;

        if ($connection === null) {
            $connection = $this->findConnectionByDestinationId($datagram->data);

            if ($connection !== null) {
                $oldPeer = $this->connectionPeers[\spl_object_id($connection)] ?? null;

                if (\is_string($oldPeer) && $oldPeer !== $peer) {
                    if ($connection->peerTransportParameters()?->disableActiveMigration === true) {
                        return;
                    }

                    $pendingId = \spl_object_id($connection);
                    $pending = $this->pendingMigrations[$pendingId] ?? null;

                    if ($pending === null) {
                        $migrationCandidate = true;
                    } elseif ($pending['peer'] !== $peer) {
                        return;
                    }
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

            $localConnectionId = null;

            if ($this->requireRetry) {
                $headerInfo = LongHeaderParser::parseLongHeaderIds($datagram->data);
                $token = LongHeaderParser::readInitialToken($datagram->data);
                $retryTokens = new ConnectionRetryTokens(
                    true,
                    $this->retrySecret,
                    $peer,
                    $this->retryTokenTtl,
                    $this->clock,
                );

                if ($token === '') {
                    $retrySource = new ConnectionId(\random_bytes(8));
                    $retryToken = $retryTokens->issueToken($headerInfo['destination'], $retrySource);
                    $retry = RetryIntegrity::sign(
                        $headerInfo['destination'],
                        $headerInfo['source'],
                        $retrySource,
                        $retryToken,
                    );
                    $this->socket->sendTo(PacketCodec::encode($retry), $peer);

                    return;
                }

                if ($retryTokens->validateIncomingToken(
                    $token,
                    $headerInfo['destination'],
                    $headerInfo['destination'],
                ) === null) {
                    return;
                }

                $localConnectionId = $headerInfo['destination'];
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
                $this->clock,
                $localConnectionId,
            );
            $this->connections[$peer] = $connection;
            $this->connectionCreatedAt[$peer] = $now;
            $this->connectionPeers[\spl_object_id($connection)] = $peer;
            $connection->setConnectionIdChangeListener(function () use ($connection): void {
                $this->syncConnectionIndex($connection);
            });
            $this->syncConnectionIndex($connection);
        }

        $connectionId = \spl_object_id($connection);
        $isPendingPeer = isset($this->pendingMigrations[$connectionId])
            && $this->pendingMigrations[$connectionId]['peer'] === $peer;

        try {
            $outgoing = $connection->receiveDatagram($datagram->data, $now);
        } catch (\Throwable $exception) {
            if ($migrationCandidate || $isPendingPeer) {
                return;
            }

            $this->abortConnection($connection, $peer, $exception, $now);

            return;
        }

        $this->syncConnectionIndex($connection);

        if ($migrationCandidate) {
            if ($connection->isClosed()) {
                if ($connection->isDrainingComplete($now)) {
                    $this->removeConnection($connection);
                }

                return;
            }

            try {
                $challenge = $connection->initiatePathChallengeDatagram(null, false);
                $challengeData = $connection->pendingPathChallenge();
            } catch (\Throwable $challengeError) {
                $connection->cancelPathChallenge();
                \error_log(sprintf(
                    'QUIC migration challenge failed for %s: %s: %s',
                    $peer,
                    $challengeError::class,
                    $challengeError->getMessage(),
                ));

                return;
            }

            $this->pendingMigrations[$connectionId] = [
                'peer' => $peer,
                'receivedBytes' => \strlen($datagram->data),
                'sentBytes' => 0,
                'outgoing' => $outgoing,
                'challenge' => $challenge,
                'challengeData' => $challengeData,
                'nextRetryAt' => $now + self::PENDING_MIGRATION_RETRY_INTERVAL,
                'deadline' => $now + self::PENDING_MIGRATION_TTL,
                'retryInterval' => self::PENDING_MIGRATION_RETRY_INTERVAL,
                'attempts' => 0,
            ];
            $this->sendPendingMigrationChallenge($connectionId, $now, false, false);
            $this->refreshConnectionDeadline($connection, $now);
            $this->scheduleTimeout();

            return;
        }

        if ($isPendingPeer) {
            if ($connection->isClosed()) {
                if ($connection->isDrainingComplete($now)) {
                    $this->removeConnection($connection);
                }

                return;
            }

            $pendingMigration = $this->pendingMigrations[$connectionId];
            $pendingMigration['receivedBytes'] += \strlen($datagram->data);
            $pendingMigration['outgoing'] = [...$pendingMigration['outgoing'], ...$outgoing];
            $this->pendingMigrations[$connectionId] = $pendingMigration;

            if (!$connection->isPathValidated()) {
                $this->sendPendingMigrationChallenge($connectionId, $now, false, false);
                $this->refreshConnectionDeadline($connection, $now);
                $this->scheduleTimeout();

                return;
            }

            $pendingOutgoing = $this->pendingMigrations[$connectionId]['outgoing'];
            unset($this->pendingMigrations[$connectionId]);
            $oldPeer = $this->connectionPeers[$connectionId] ?? null;

            $createdAt = \is_string($oldPeer)
                ? ($this->connectionCreatedAt[$oldPeer] ?? $now)
                : ($this->connectionCreatedAt[$peer] ?? $now);

            if (\is_string($oldPeer) && $oldPeer !== $peer) {
                unset($this->connections[$oldPeer], $this->connectionCreatedAt[$oldPeer]);
            }

            $this->connections[$peer] = $connection;
            $this->connectionCreatedAt[$peer] = $createdAt;
            $this->connectionPeers[$connectionId] = $peer;

            foreach ($pendingOutgoing as $wire) {
                $this->socket->sendTo($wire, $peer);
            }

            $this->refreshConnectionDeadline($connection, $now);
            $this->scheduleTimeout();

            return;
        }

        if (!$this->isConnectionNotified($connection)
            && ($connection->isAddressValidated() || $connection->isEarlyDataAccepted())) {
            $this->markConnectionNotified($connection);

            foreach ($this->connectionCallbacks as $callback) {
                $callback($connection);
            }

            $this->syncConnectionIndex($connection);
            $outgoing = [...$outgoing, ...$connection->flush($now)];
        }

        foreach ($outgoing as $wire) {
            $this->socket->sendTo($wire, $peer);
        }

        if ($connection->isClosed() && $connection->isDrainingComplete($now)) {
            $this->removeConnection($connection);
        } else {
            $this->refreshConnectionDeadline($connection, $now);
        }

        $this->scheduleTimeout();
    }

    private function sendPendingMigrationChallenge(
        int $connectionId,
        ?float $now = null,
        bool $retry = false,
        bool $force = false,
    ): void {
        $pending = $this->pendingMigrations[$connectionId] ?? null;

        if ($pending === null) {
            return;
        }

        $now ??= $this->now();
        $wires = $pending['challenge'];

        if ($wires === [] && $retry) {
            if (!$force && $now < $pending['nextRetryAt']) {
                return;
            }

            $connection = $this->connectionForId($connectionId);

            if ($connection === null || $connection->isClosed() || $pending['challengeData'] === null) {
                return;
            }

            $wires = $connection->encodePathChallengeDatagram($pending['challengeData'], false);

            if ($wires === []) {
                $this->pendingMigrations[$connectionId]['nextRetryAt'] = $now + $pending['retryInterval'];

                return;
            }
        }

        if ($wires === []) {
            return;
        }

        $challengeBytes = 0;

        foreach ($wires as $wire) {
            $challengeBytes += \strlen($wire);
        }

        if ($pending['sentBytes'] + $challengeBytes > 3 * $pending['receivedBytes']) {
            $this->pendingMigrations[$connectionId]['nextRetryAt'] = $now + $pending['retryInterval'];

            return;
        }

        foreach ($wires as $wire) {
            $this->socket->sendTo($wire, $pending['peer']);
        }

        $this->pendingMigrations[$connectionId]['sentBytes'] += $challengeBytes;
        $this->pendingMigrations[$connectionId]['challenge'] = [];
        $this->pendingMigrations[$connectionId]['attempts'] = $pending['attempts'] + 1;
        $this->pendingMigrations[$connectionId]['nextRetryAt'] = $now + $pending['retryInterval'];
        $this->pendingMigrations[$connectionId]['retryInterval'] = \min(
            self::PENDING_MIGRATION_MAX_RETRY_INTERVAL,
            $pending['retryInterval'] * 2.0,
        );
    }

    private function connectionForId(int $connectionId): ?QuicConnection
    {
        $peer = $this->connectionPeers[$connectionId] ?? null;

        if ($peer === null) {
            return null;
        }

        return $this->connections[$peer] ?? null;
    }

    private function pruneExpiredPendingMigrations(float $now): void
    {
        foreach ($this->pendingMigrations as $connectionId => $pending) {
            if ($now < $pending['deadline']) {
                continue;
            }

            unset($this->pendingMigrations[$connectionId]);
            $connection = $this->connectionForId($connectionId);

            if ($connection !== null) {
                $connection->cancelPathChallenge();
            }
        }
    }

    private function abortConnection(
        QuicConnection $connection,
        string $peer,
        \Throwable $exception,
        float $now,
    ): void {
        $code = $exception instanceof QuicException
            ? ($exception->transportErrorCode() ?? 0x0A)
            : 0x0A;
        $outgoing = [];

        try {
            $outgoing = $connection->close($code, $exception->getMessage());
        } catch (\Throwable $closeError) {
            \error_log(sprintf(
                'QUIC server close failed for %s: %s: %s',
                $peer,
                $closeError::class,
                $closeError->getMessage(),
            ));
            $outgoing = [];
        }

        if ($outgoing === []) {
            try {
                $outgoing = $connection->flush($now);
            } catch (\Throwable $flushError) {
                \error_log(sprintf(
                    'QUIC server flush failed for %s: %s: %s',
                    $peer,
                    $flushError::class,
                    $flushError->getMessage(),
                ));
                $outgoing = [];
            }
        }

        $connectionId = \spl_object_id($connection);

        if ($connection->isClosed() && isset($this->pendingMigrations[$connectionId])) {
            unset($this->pendingMigrations[$connectionId]);
            $connection->cancelPathChallenge();
        }

        foreach ($outgoing as $wire) {
            try {
                $this->socket->sendTo($wire, $peer);
            } catch (\Throwable $sendError) {
                \error_log(sprintf(
                    'QUIC server close send failed for %s: %s: %s',
                    $peer,
                    $sendError::class,
                    $sendError->getMessage(),
                ));
            }
        }

        if ($connection->isClosed() && $connection->isDrainingComplete($now)) {
            $this->removeConnection($connection);
        } else {
            $this->syncConnectionIndex($connection);
            $this->refreshConnectionDeadline($connection, $now);
            $this->scheduleTimeout();
        }
    }

    private function removeConnection(QuicConnection $connection): void
    {
        $id = \spl_object_id($connection);
        $peer = $this->connectionPeers[$id] ?? null;

        if ($peer !== null && ($this->connections[$peer] ?? null) === $connection) {
            unset($this->connections[$peer], $this->connectionCreatedAt[$peer], $this->connectionPeers[$id]);
        }

        foreach ($this->connectionDestinationIds[$id] ?? [] as $destinationId) {
            if (($this->connectionsByDestinationId[$destinationId] ?? null) === $connection) {
                unset($this->connectionsByDestinationId[$destinationId]);
            }
        }

        unset($this->connectionDestinationIds[$id]);
        unset($this->pendingMigrations[$id]);
        $this->heapRemove($id);
        unset($this->connectionDeadlines[$id]);
        $connection->setConnectionIdChangeListener(null);
        $this->forgetConnectionNotification($connection);
    }

    private function syncConnectionIndex(QuicConnection $connection): void
    {
        $id = \spl_object_id($connection);
        $previous = $this->connectionDestinationIds[$id] ?? [];
        $current = $connection->localConnectionIds();
        $currentLookup = [];

        foreach ($current as $destinationId) {
            $currentLookup[$destinationId] = true;
            $this->connectionsByDestinationId[$destinationId] = $connection;
        }

        foreach ($previous as $destinationId) {
            if (!isset($currentLookup[$destinationId])
                && ($this->connectionsByDestinationId[$destinationId] ?? null) === $connection) {
                unset($this->connectionsByDestinationId[$destinationId]);
            }
        }

        $this->connectionDestinationIds[$id] = $current;
    }

    private function now(): float
    {
        return $this->clock !== null ? ($this->clock)() : MonotonicClock::now();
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
                if ($connection->isDrainingComplete($now)) {
                    $this->removeConnection($connection);
                }

                continue;
            }

            $createdAt = $this->connectionCreatedAt[$peer] ?? null;

            if ($createdAt === null || $connection->isAddressValidated() || $connection->isConnected()) {
                continue;
            }

            if ($now - $createdAt > self::UNVALIDATED_CONNECTION_TTL) {
                $this->removeConnection($connection);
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

        $connection = $this->connectionsByDestinationId[$destinationId] ?? null;

        if ($connection !== null && $connection->matchesLocalConnectionId($destinationId)) {
            return $connection;
        }

        return null;
    }

    private function refreshConnectionDeadline(QuicConnection $connection, float $now): void
    {
        $id = \spl_object_id($connection);
        $timeout = $connection->nextTimeout($now);

        if ($timeout === null) {
            $this->heapRemove($id);
            unset($this->connectionDeadlines[$id]);

            return;
        }

        $this->heapSet($id, $now + $timeout);
    }

    private function heapSet(int $id, float $deadline): void
    {
        if (isset($this->deadlineHeapPositions[$id])) {
            $this->connectionDeadlines[$id] = $deadline;
            $index = $this->deadlineHeapPositions[$id];

            if (!$this->heapSiftUp($index)) {
                $this->heapSiftDown($index);
            }

            return;
        }

        $this->connectionDeadlines[$id] = $deadline;
        $index = \count($this->deadlineHeap);
        $this->deadlineHeap[] = $id;
        $this->deadlineHeapPositions[$id] = $index;
        $this->heapSiftUp($index);
    }

    private function heapRemove(int $id): void
    {
        if (!isset($this->deadlineHeapPositions[$id])) {
            return;
        }

        $index = $this->deadlineHeapPositions[$id];
        unset($this->deadlineHeapPositions[$id]);
        $lastIndex = \count($this->deadlineHeap) - 1;

        if ($index === $lastIndex) {
            \array_pop($this->deadlineHeap);

            return;
        }

        $lastId = $this->deadlineHeap[$lastIndex];
        \array_pop($this->deadlineHeap);
        $this->deadlineHeap[$index] = $lastId;
        $this->deadlineHeapPositions[$lastId] = $index;

        if (!$this->heapSiftUp($index)) {
            $this->heapSiftDown($index);
        }
    }

    private function heapSiftUp(int $index): bool
    {
        $moved = false;

        while ($index > 0) {
            $parent = \intdiv($index - 1, 2);

            if (!$this->heapLess($this->deadlineHeap[$index], $this->deadlineHeap[$parent])) {
                break;
            }

            $this->heapSwap($index, $parent);
            $index = $parent;
            $moved = true;
        }

        return $moved;
    }

    private function heapSiftDown(int $index): void
    {
        $count = \count($this->deadlineHeap);

        while (true) {
            $left = $index * 2 + 1;

            if ($left >= $count) {
                return;
            }

            $smallest = $left;
            $right = $left + 1;

            if ($right < $count && $this->heapLess($this->deadlineHeap[$right], $this->deadlineHeap[$left])) {
                $smallest = $right;
            }

            if (!$this->heapLess($this->deadlineHeap[$smallest], $this->deadlineHeap[$index])) {
                return;
            }

            $this->heapSwap($index, $smallest);
            $index = $smallest;
        }
    }

    private function heapSwap(int $left, int $right): void
    {
        $leftId = $this->deadlineHeap[$left];
        $rightId = $this->deadlineHeap[$right];
        $this->deadlineHeap[$left] = $rightId;
        $this->deadlineHeap[$right] = $leftId;
        $this->deadlineHeapPositions[$leftId] = $right;
        $this->deadlineHeapPositions[$rightId] = $left;
    }

    private function heapLess(int $leftId, int $rightId): bool
    {
        $left = $this->connectionDeadlines[$leftId] ?? \INF;
        $right = $this->connectionDeadlines[$rightId] ?? \INF;

        if ($left === $right) {
            return $leftId < $rightId;
        }

        return $left < $right;
    }

    private function earliestConnectionId(): ?int
    {
        return $this->deadlineHeap[0] ?? null;
    }

    private function earliestConnectionDeadline(): ?float
    {
        $id = $this->deadlineHeap[0] ?? null;

        if ($id === null) {
            return null;
        }

        return $this->connectionDeadlines[$id] ?? null;
    }

    private function scheduleTimeout(): void
    {
        if (!$this->running) {
            $this->timeoutTimer?->cancel();
            $this->timeoutTimer = null;
            $this->scheduledDeadline = null;

            return;
        }

        $now = $this->now();
        $earliest = $this->earliestConnectionDeadline();

        foreach ($this->pendingMigrations as $pending) {
            $due = \min($pending['nextRetryAt'], $pending['deadline']);

            if ($earliest === null || $due < $earliest) {
                $earliest = $due;
            }
        }

        if ($earliest === null) {
            if ($this->timeoutTimer !== null) {
                $this->timeoutTimer->cancel();
                $this->timeoutTimer = null;
                $this->scheduledDeadline = null;
            }

            return;
        }

        if ($this->timeoutTimer !== null
            && $this->scheduledDeadline !== null
            && $this->scheduledDeadline <= $earliest) {
            return;
        }

        $this->timeoutTimer?->cancel();
        $delay = \max(0.001, $earliest - $now);
        $this->scheduledDeadline = $now + $delay;
        $this->timeoutTimer = Loop::delay($delay, function (): void {
            $this->timeoutTimer = null;
            $this->scheduledDeadline = null;

            if (!$this->running) {
                return;
            }

            $now = $this->now();
            $this->pruneExpiredPendingMigrations($now);

            if ($this->nextStalePruneAt === null || $now >= $this->nextStalePruneAt) {
                $this->pruneStaleConnections($now);
                $this->nextStalePruneAt = $now + 1.0;
            }

            $dueConnections = [];

            while (($connectionId = $this->earliestConnectionId()) !== null
                && ($this->connectionDeadlines[$connectionId] ?? \INF) <= $now + 1e-9) {
                $connection = $this->connectionForId($connectionId);
                $peer = $this->connectionPeers[$connectionId] ?? null;
                $this->heapRemove($connectionId);
                unset($this->connectionDeadlines[$connectionId]);

                if ($connection === null || $peer === null) {
                    continue;
                }

                $dueConnections[$connectionId] = [$peer, $connection];
            }

            foreach ($dueConnections as $connectionId => [$peer, $connection]) {
                try {
                    $outgoing = $connection->onTimeout($now);
                } catch (\Throwable $exception) {
                    $pending = $this->pendingMigrations[$connectionId] ?? null;
                    $abortPeer = $pending['peer'] ?? $peer;
                    unset($this->pendingMigrations[$connectionId]);
                    $this->abortConnection($connection, $abortPeer, $exception, $now);
                    continue;
                }

                $pending = $this->pendingMigrations[$connectionId] ?? null;

                if ($pending !== null && $outgoing !== []) {
                    $pending['outgoing'] = [...$pending['outgoing'], ...$outgoing];
                    $this->pendingMigrations[$connectionId] = $pending;
                } else {
                    foreach ($outgoing as $wire) {
                        $this->socket->sendTo($wire, $peer);
                    }
                }

                $this->syncConnectionIndex($connection);

                if ($connection->isClosed() && $connection->isDrainingComplete($now)) {
                    $this->removeConnection($connection);
                } else {
                    $this->refreshConnectionDeadline($connection, $now);
                }
            }

            foreach (\array_keys($this->pendingMigrations) as $connectionId) {
                $pending = $this->pendingMigrations[$connectionId];
                $connection = $this->connectionForId($connectionId);

                if ($connection === null || $connection->isClosed()) {
                    unset($this->pendingMigrations[$connectionId]);

                    continue;
                }

                if ($now >= $pending['deadline']) {
                    unset($this->pendingMigrations[$connectionId]);
                    $connection->cancelPathChallenge();

                    continue;
                }

                if ($now >= $pending['nextRetryAt']) {
                    $this->sendPendingMigrationChallenge($connectionId, $now, true, false);
                }
            }

            $this->scheduleTimeout();
        });
    }
}
