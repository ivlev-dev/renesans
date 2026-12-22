<?php

declare(strict_types=1);

namespace Renesans\Quic;

use InvalidArgumentException;
use OpenSSLAsymmetricKey;
use Renesans\Quic\Tls\CertificateVerify;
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
    ) {
        if ($this->alpn === '') {
            throw new InvalidArgumentException('ALPN must not be empty');
        }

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

        if ($connection === null) {
            $connection = QuicConnection::server(
                $this->certificate,
                $this->privateKey,
                $this->parameters,
                $this->signatureScheme,
                $this->alpn,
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

        foreach ($outgoing as $wire) {
            $this->socket->sendTo($wire, $peer);
        }

        if ($connection->isClosed()) {
            unset($this->connections[$peer]);
        }
    }
}
