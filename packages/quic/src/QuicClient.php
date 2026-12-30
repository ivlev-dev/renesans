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
    private ?UdpSocket $socket = null;

    private readonly string|UdpSocket|null $bindAddress;

    private readonly ?\Closure $clock;

    private ?QuicConnection $connection = null;

    private ?string $serverAddress = null;

    private ?Timer $timeoutTimer = null;

    public function __construct(string|UdpSocket|null $bindAddress = null, ?\Closure $clock = null)
    {
        $this->bindAddress = $bindAddress;
        $this->clock = $clock;

        if ($bindAddress instanceof UdpSocket) {
            $this->socket = $bindAddress;
            $this->socket->onDatagram($this->handleDatagram(...));
        }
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
        ?\Closure $clock = null,
    ): QuicConnection {
        if ($this->connection !== null) {
            throw new QuicException('QUIC client is already connected');
        }

        if ($alpn === '') {
            throw new InvalidArgumentException('ALPN must not be empty');
        }

        $this->serverAddress = $address;
        $socket = $this->ensureSocket($address);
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
            $clock ?? $this->clock,
        );
        $this->connection = $connection;
        $socket->start();

        foreach ($connection->start() as $wire) {
            $socket->sendTo($wire, $address);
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
        return $this->ensureSocket(null)->getAddress();
    }

    private function ensureSocket(?string $serverAddress): UdpSocket
    {
        if ($this->socket !== null) {
            return $this->socket;
        }

        $bind = $this->bindAddress;

        if ($bind instanceof UdpSocket) {
            $this->socket = $bind;
        } elseif (\is_string($bind)) {
            $this->socket = new UdpSocket($bind);
        } elseif ($serverAddress !== null && \str_contains($serverAddress, '[')) {
            $this->socket = new UdpSocket('[::]:0');
        } elseif ($serverAddress !== null && \substr_count($serverAddress, ':') > 1) {
            $this->socket = new UdpSocket('[::]:0');
        } else {
            $this->socket = new UdpSocket('127.0.0.1:0');
        }

        $this->socket->onDatagram($this->handleDatagram(...));

        return $this->socket;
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

    public function consumeStreamData(int $streamId): string
    {
        $connection = $this->requireConnection();
        $data = $connection->consumeStreamData($streamId);
        $this->sendDatagrams($connection->flush());

        return $data;
    }

    public function closeReceiveStream(int $streamId): void
    {
        $connection = $this->requireConnection();
        $connection->closeReceiveStream($streamId);
        $this->sendDatagrams($connection->flush());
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

        $this->socket?->stop();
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
        } catch (\Throwable $exception) {
            $code = $exception instanceof QuicException
                ? ($exception->transportErrorCode() ?? 0x0A)
                : 0x0A;

            try {
                $outgoing = $connection->close($code, $exception->getMessage());
            } catch (\Throwable $closeError) {
                \error_log(sprintf(
                    'QUIC client close failed: %s: %s',
                    $closeError::class,
                    $closeError->getMessage(),
                ));
                $outgoing = [];
            }

            if ($outgoing === []) {
                try {
                    $outgoing = $connection->flush();
                } catch (\Throwable $flushError) {
                    \error_log(sprintf(
                        'QUIC client flush failed: %s: %s',
                        $flushError::class,
                        $flushError->getMessage(),
                    ));
                    $outgoing = [];
                }
            }

            $this->sendDatagrams($outgoing);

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
        $socket = $this->socket;

        if ($address === null || $socket === null) {
            return;
        }

        foreach ($datagrams as $wire) {
            $socket->sendTo($wire, $address);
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
            } catch (\Throwable $exception) {
                $code = $exception instanceof QuicException
                    ? ($exception->transportErrorCode() ?? 0x0A)
                    : 0x0A;

                try {
                    $outgoing = $connection->close($code, $exception->getMessage());
                } catch (\Throwable $closeError) {
                    \error_log(sprintf(
                        'QUIC client timeout close failed: %s: %s',
                        $closeError::class,
                        $closeError->getMessage(),
                    ));
                    $outgoing = [];
                }

                if ($outgoing === []) {
                    try {
                        $outgoing = $connection->flush();
                    } catch (\Throwable $flushError) {
                        \error_log(sprintf(
                            'QUIC client timeout flush failed: %s: %s',
                            $flushError::class,
                            $flushError->getMessage(),
                        ));
                        $outgoing = [];
                    }
                }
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
