<?php

declare(strict_types=1);

namespace Renesans\Quic;

use InvalidArgumentException;
use OpenSSLAsymmetricKey;
use Renesans\Quic\Tls\CertificateValidator;
use Renesans\Quic\Tls\CertificateVerify;
use Renesans\Quic\Tls\ClientResumptionTicket;
use Renesans\EventLoop\Loop;
use Renesans\EventLoop\Timer;
use Renesans\Quic\Transport\TransportParameters;
use Renesans\Server\UdpDatagram;
use Renesans\Server\UdpSocket;

/**
 * UDP client wrapping a single QUIC connection.
 */
final class QuicClient
{
    private readonly UdpSocket $socket;

    private ?QuicConnection $connection = null;

    private ?string $serverAddress = null;

    private ?Timer $timeoutTimer = null;

    public function __construct()
    {
        $this->socket = new UdpSocket('127.0.0.1:0');
        $this->socket->onDatagram($this->handleDatagram(...));
    }

    public function connect(
        string $address,
        ?TransportParameters $parameters = null,
        string $alpn = 'h3',
        ?CertificateValidator $certificateValidator = null,
        ?string $serverName = null,
        OpenSSLAsymmetricKey|string|null $clientPrivateKey = null,
        ?string $clientCertificatePem = null,
        int $clientSignatureScheme = CertificateVerify::ECDSA_SECP256R1_SHA256,
        ?ClientResumptionTicket $resumptionTicket = null,
        bool $insecure = false,
    ): QuicConnection {
        if ($this->connection !== null) {
            throw new QuicException('QUIC client is already connected');
        }

        if ($alpn === '') {
            throw new InvalidArgumentException('ALPN must not be empty');
        }

        $this->serverAddress = $address;
        $connection = QuicConnection::client(
            $parameters,
            $alpn,
            $certificateValidator,
            $serverName,
            $clientPrivateKey,
            $clientCertificatePem,
            $clientSignatureScheme,
            $resumptionTicket,
            $insecure,
        );
        $this->connection = $connection;
        $this->socket->start();

        foreach ($connection->start() as $wire) {
            $this->socket->sendTo($wire, $address);
        }

        $this->scheduleTimeout();

        return $connection;
    }

    public function connection(): ?QuicConnection
    {
        return $this->connection;
    }

    public function resumptionTicket(): ?ClientResumptionTicket
    {
        return $this->connection?->resumptionTicket();
    }

    public function isEarlyDataAccepted(): bool
    {
        return $this->connection?->isEarlyDataAccepted() === true;
    }

    public function getAddress(): string
    {
        return $this->socket->getAddress();
    }

    public function openBidirectionalStream(): int
    {
        return $this->requireConnection()->openBidirectionalStream();
    }

    public function openUnidirectionalStream(): int
    {
        return $this->requireConnection()->openUnidirectionalStream();
    }

    public function writeStream(int $streamId, string $data, bool $fin = false): void
    {
        $connection = $this->requireConnection();
        $connection->writeStream($streamId, $data, $fin);
        $this->sendDatagrams($connection->flush());
    }

    /**
     * @param callable(string): void $callback
     */
    public function onDatagram(callable $callback): self
    {
        $this->requireConnection()->onDatagram($callback);

        return $this;
    }

    public function sendDatagram(string $data): void
    {
        $connection = $this->requireConnection();
        $connection->sendDatagram($data);
        $this->sendDatagrams($connection->flush());
    }

    public function receivedStreamData(int $streamId): string
    {
        return $this->requireConnection()->receivedStreamData($streamId);
    }

    public function isStreamFinished(int $streamId): bool
    {
        return $this->requireConnection()->isStreamFinished($streamId);
    }

    public function flush(): void
    {
        if ($this->connection === null) {
            return;
        }

        $this->sendDatagrams($this->connection->flush());
    }

    public function stop(): void
    {
        $this->timeoutTimer?->cancel();
        $this->timeoutTimer = null;

        if ($this->connection !== null && !$this->connection->isClosed()) {
            $this->sendDatagrams($this->connection->close());
        }

        $this->socket->stop();
        $this->connection = null;
        $this->serverAddress = null;
    }

    private function handleDatagram(UdpDatagram $datagram): void
    {
        $connection = $this->connection;

        if ($connection === null) {
            return;
        }

        try {
            $outgoing = $connection->receiveDatagram($datagram->data);
        } catch (QuicException) {
            return;
        }

        $this->sendDatagrams($outgoing);
    }

    /**
     * @param list<string> $datagrams
     */
    private function sendDatagrams(array $datagrams): void
    {
        $address = $this->serverAddress;

        if ($address === null) {
            return;
        }

        foreach ($datagrams as $wire) {
            $this->socket->sendTo($wire, $address);
        }

        $this->scheduleTimeout();
    }

    private function scheduleTimeout(): void
    {
        $this->timeoutTimer?->cancel();
        $this->timeoutTimer = null;
        $connection = $this->connection;

        if ($connection === null || $this->serverAddress === null) {
            return;
        }

        $timeout = $connection->nextTimeout();

        if ($timeout === null) {
            return;
        }

        $this->timeoutTimer = Loop::delay(\max(0.001, $timeout), function (): void {
            $this->timeoutTimer = null;
            $connection = $this->connection;

            if ($connection === null) {
                return;
            }

            try {
                $outgoing = $connection->onTimeout();
            } catch (QuicException) {
                return;
            }

            $this->sendDatagrams($outgoing);
        });
    }

    private function requireConnection(): QuicConnection
    {
        if ($this->connection === null) {
            throw new QuicException('QUIC client is not connected');
        }

        return $this->connection;
    }
}
