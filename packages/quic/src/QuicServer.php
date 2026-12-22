<?php

declare(strict_types=1);

namespace Renesans\Quic;

use InvalidArgumentException;
use OpenSSLAsymmetricKey;
use Renesans\Quic\Crypto\StatelessReset;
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

    /**
     * @param OpenSSLAsymmetricKey|string $privateKey
     */
    public function __construct(
        string $address,
        private readonly string $certificate,
        private readonly OpenSSLAsymmetricKey|string $privateKey,
        private readonly ?TransportParameters $parameters = null,
        private readonly int $signatureScheme = CertificateVerify::ECDSA_SECP256R1_SHA256,
        private readonly string $alpn = 'h3',
        private readonly bool $requireRetry = false,
        private readonly ?CertificateValidator $clientCertificateValidator = null,
        private readonly ?ServerTicketStore $ticketStore = null,
        ?string $retrySecret = null,
        private readonly int $retryTokenTtl = 60,
        ?string $statelessResetSecret = null,
    ) {
        if ($this->alpn === '') {
            throw new InvalidArgumentException('ALPN must not be empty');
        }

        if ($this->retryTokenTtl < 0) {
            throw new InvalidArgumentException('Retry token TTL must not be negative');
        }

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
        $peer = $datagram->peer;
        $connection = $this->connections[$peer] ?? null;
        $created = false;
        $migrated = false;

        if ($connection === null) {
            $connection = $this->findConnectionByDestinationId($datagram->data);

            if ($connection !== null) {
                $oldPeer = \array_search($connection, $this->connections, true);
                $this->connections[$peer] = $connection;

                if (\is_string($oldPeer) && $oldPeer !== $peer) {
                    unset($this->connections[$oldPeer]);
                    $migrated = true;
                }
            }
        }

        if ($connection === null && $datagram->data !== ''
            && (\ord($datagram->data[0]) & 0x80) === 0) {
            $this->sendStatelessReset($datagram);

            return;
        }

        if ($connection === null) {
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
            $created = true;

            foreach ($this->connectionCallbacks as $callback) {
                $callback($connection);
            }
        }

        try {
            $outgoing = $connection->receiveDatagram($datagram->data);
        } catch (QuicException) {
            if ($created || !$connection->isConnected()) {
                unset($this->connections[$peer]);
            }

            return;
        }

        if ($migrated) {
            try {
                $outgoing = [...$outgoing, ...$connection->initiatePathChallenge()];
            } catch (QuicException) {
            }
        }

        foreach ($outgoing as $wire) {
            $this->socket->sendTo($wire, $peer);
        }

        if ($connection->isClosed()) {
            unset($this->connections[$peer]);
        }

        $this->scheduleTimeout();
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

        foreach ($this->connections as $connection) {
            $timeout = $connection->nextTimeout();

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

            foreach ($this->connections as $peer => $connection) {
                try {
                    $outgoing = $connection->onTimeout();
                } catch (QuicException) {
                    continue;
                }

                foreach ($outgoing as $wire) {
                    $this->socket->sendTo($wire, $peer);
                }
            }

            $this->scheduleTimeout();
        });
    }
}
