<?php

declare(strict_types=1);

namespace Renesans\Quic\Internal;

use Closure;
use OpenSSLAsymmetricKey;
use Renesans\Quic\ConnectionId;
use Renesans\Quic\Crypto\InitialSecrets;
use Renesans\Quic\Crypto\PacketCipher;
use Renesans\Quic\Crypto\PacketKeys;
use Renesans\Quic\Crypto\StatelessReset;
use Renesans\Quic\Frame\CryptoFrame;
use Renesans\Quic\QuicException;
use Renesans\Quic\Tls\CertificateMessage;
use Renesans\Quic\Tls\CertificateValidator;
use Renesans\Quic\Tls\CertificateVerify;
use Renesans\Quic\Tls\ClientResumptionTicket;
use Renesans\Quic\Tls\HandshakeOutput;
use Renesans\Quic\Tls\ServerTicketStore;
use Renesans\Quic\Tls\Tls13Client;
use Renesans\Quic\Tls\Tls13Server;
use Renesans\Quic\Tls\TrafficSecrets;
use Renesans\Quic\Transport\TransportParameters;

/**
 * TLS 1.3 endpoint state, CRYPTO stream offsets and packet key selection.
 *
 * @internal
 */
final class ConnectionCryptoState
{
    private const int LEVEL_INITIAL = 0;
    private const int LEVEL_HANDSHAKE = 1;
    private const int LEVEL_APPLICATION = 2;
    private const int LEVEL_EARLY = 3;
    private const int ERROR_CRYPTO_BUFFER_EXCEEDED = 0x0D;
    private const int DEFAULT_MAX_CRYPTO_OFFSET = 262_144;
    private const int DEFAULT_MAX_CRYPTO_BUFFER_BYTES = 65_536;
    private const int DEFAULT_MAX_CRYPTO_PENDING_CHUNKS = 1024;

    private string $clientHelloData = '';

    private ?InitialSecrets $initialSecrets = null;

    private ?PacketKeys $initialClientKeys = null;

    private ?PacketKeys $initialServerKeys = null;

    private ?Tls13Client $tlsClient = null;

    private ?Tls13Server $tlsServer = null;

    private ?ClientResumptionTicket $resumptionTicket = null;

    private ?ServerTicketStore $ticketStore = null;

    private OpenSSLAsymmetricKey|string|null $serverPrivateKey = null;

    /** @var string|list<string>|null */
    private string|array|null $serverCertificate = null;

    private ?CertificateValidator $clientCertificateValidator = null;

    private int $serverSignatureScheme = CertificateVerify::ECDSA_SECP256R1_SHA256;

    private string $alpn = 'h3';

    private ?TransportParameters $configuredTransportParameters = null;

    private bool $serverTransportParametersValidated = false;

    private bool $clientTransportParametersValidated = false;

    private bool $applicationKeyPhase = false;

    private bool $receiveKeyPhase = false;

    private ?PacketKeys $previousPeerApplicationKeys = null;

    private bool $keyUpdateQueued = false;

    private bool $keyUpdateAwaitingAck = false;

    private ?int $keyUpdateAwaitingPacketNumber = null;

    private ?string $pendingKeyUpdateBytes = null;

    /** @var array<int, int> */
    private array $sendCryptoOffsets = [
        self::LEVEL_INITIAL => 0,
        self::LEVEL_HANDSHAKE => 0,
        self::LEVEL_APPLICATION => 0,
        self::LEVEL_EARLY => 0,
    ];

    /** @var array<int, ReassemblyBufferState> */
    private array $receiveCrypto = [];

    public function __construct(
        private readonly bool $isClient,
        private readonly int $maxCryptoOffset = self::DEFAULT_MAX_CRYPTO_OFFSET,
        private readonly int $maxCryptoBufferBytes = self::DEFAULT_MAX_CRYPTO_BUFFER_BYTES,
    ) {
    }

    public function configureClient(
        ConnectionId $originalDestinationId,
        TransportParameters $parameters,
        string $alpn,
        ?CertificateValidator $certificateValidator,
        ?string $serverName,
        OpenSSLAsymmetricKey|string|null $clientPrivateKey,
        ?string $clientCertificatePem,
        int $clientSignatureScheme,
        ?ClientResumptionTicket $resumptionTicket,
        bool $insecure = false,
    ): void {
        $this->alpn = $alpn;
        $this->resumptionTicket = $resumptionTicket;
        $this->initialSecrets = InitialSecrets::derive($originalDestinationId);
        $this->tlsClient = new Tls13Client(
            $alpn,
            $parameters->encode(),
            $certificateValidator,
            $serverName,
            $clientPrivateKey,
            $clientCertificatePem,
            $clientSignatureScheme,
            $resumptionTicket,
            $insecure,
        );
    }

    /**
     * @param string|list<string> $certificate
     * @param OpenSSLAsymmetricKey|string $privateKey
     */
    public function configureServer(
        string|array $certificate,
        OpenSSLAsymmetricKey|string $privateKey,
        ?TransportParameters $parameters,
        int $signatureScheme,
        string $alpn,
        ?CertificateValidator $clientCertificateValidator,
        ?ServerTicketStore $ticketStore,
    ): void {
        $this->alpn = $alpn;
        $this->serverPrivateKey = $privateKey;
        $this->serverCertificate = $certificate;
        $this->serverSignatureScheme = $signatureScheme;
        $this->configuredTransportParameters = $parameters;
        $this->clientCertificateValidator = $clientCertificateValidator;
        $this->ticketStore = $ticketStore;
    }

    public function hasServer(): bool
    {
        return $this->tlsServer !== null;
    }

    public function initializeServer(
        ConnectionId $localConnectionId,
        ConnectionId $originalDestination,
        ConnectionId $headerDestination,
        bool $retryValidated,
        ?string $statelessResetSecret,
    ): TransportParameters {
        $this->initialSecrets = InitialSecrets::derive($headerDestination);
        $this->initialClientKeys = null;
        $this->initialServerKeys = null;
        $parameters = clone ($this->configuredTransportParameters
            ?? TransportParameters::defaults($localConnectionId));
        $parameters->initialSourceConnectionId = $localConnectionId;
        $parameters->originalDestinationConnectionId = $originalDestination;
        $parameters->retrySourceConnectionId = $retryValidated ? $localConnectionId : null;

        if ($statelessResetSecret !== null) {
            $parameters->statelessResetToken = StatelessReset::createToken(
                $statelessResetSecret,
                $localConnectionId->bytes,
            );
        }

        $privateKey = $this->serverPrivateKey;
        $certificate = $this->serverCertificate;

        if ($privateKey === null || $certificate === null) {
            throw new \LogicException('Server certificate/private key is not initialized');
        }

        $this->tlsServer = new Tls13Server(
            $privateKey,
            $certificate,
            $this->serverSignatureScheme,
            $this->alpn,
            $parameters->encode(),
            $this->clientCertificateValidator,
            $this->ticketStore,
        );

        return $parameters;
    }

    public function startClient(): HandshakeOutput
    {
        $tlsClient = $this->tlsClient;

        if ($tlsClient === null) {
            throw new QuicException('TLS client is not initialized');
        }

        return $tlsClient->start();
    }

    /**
     * @param Closure(int, list<CryptoFrame>): void $queuePacket
     */
    public function handleTlsOutput(HandshakeOutput $output, Closure $queuePacket): void
    {
        $level = $output->level->value;
        $bytes = $output->encode();

        if ($this->isClient && $level === self::LEVEL_INITIAL) {
            $this->clientHelloData = $bytes;
        }

        $offset = $this->sendCryptoOffsets[$level];
        $this->sendCryptoOffsets[$level] = $offset + \strlen($bytes);
        $queuePacket($level, [new CryptoFrame($offset, $bytes)]);
    }

    /**
     * @return list<HandshakeOutput>
     */
    public function receiveTlsData(string $data): array
    {
        $previousPeerKeys = $this->currentPeerApplicationKeys();

        if ($this->isClient) {
            $tlsClient = $this->tlsClient;

            if ($tlsClient === null) {
                throw new QuicException('TLS client is not initialized');
            }

            $outputs = $tlsClient->receive($data);
        } else {
            $tlsServer = $this->tlsServer;

            if ($tlsServer === null) {
                throw new QuicException('TLS server is not initialized');
            }

            $outputs = $tlsServer->receive($data);
        }

        $newPeerKeys = $this->currentPeerApplicationKeys();

        if ($previousPeerKeys !== null
            && $newPeerKeys !== null
            && ($previousPeerKeys->key !== $newPeerKeys->key || $previousPeerKeys->iv !== $newPeerKeys->iv)) {
            $this->previousPeerApplicationKeys = $previousPeerKeys;
            $this->receiveKeyPhase = !$this->receiveKeyPhase;
        }

        return $outputs;
    }

    public function receiveCryptoData(int $level, int $offset, string $data): string
    {
        $state = $this->receiveCrypto[$level] ??= new ReassemblyBufferState(
            self::DEFAULT_MAX_CRYPTO_PENDING_CHUNKS,
            $this->maxCryptoBufferBytes,
        );

        try {
            $result = $state->append(
                $offset,
                $data,
                $this->maxCryptoOffset,
                null,
                0,
                self::ERROR_CRYPTO_BUFFER_EXCEEDED,
            );
        } catch (QuicException $exception) {
            if ($exception->transportErrorCode() === null) {
                throw new QuicException($exception->getMessage(), self::ERROR_CRYPTO_BUFFER_EXCEEDED);
            }

            throw $exception;
        }

        return $result['appended'];
    }

    public function releaseCryptoData(int $level, int $bytes = PHP_INT_MAX): void
    {
        $state = $this->receiveCrypto[$level] ?? null;

        if ($state === null) {
            return;
        }

        $state->take($bytes);
    }

    public function bufferedCryptoBytes(int $level): int
    {
        return isset($this->receiveCrypto[$level]) ? $this->receiveCrypto[$level]->size() : 0;
    }

    public function prepareRetry(ConnectionId $newDestination, Closure $queuePacket): void
    {
        $this->initialSecrets = InitialSecrets::derive($newDestination);
        $this->initialClientKeys = null;
        $this->initialServerKeys = null;
        $this->receiveCrypto[self::LEVEL_INITIAL] = new ReassemblyBufferState(
            self::DEFAULT_MAX_CRYPTO_PENDING_CHUNKS,
            $this->maxCryptoBufferBytes,
        );
        $this->sendCryptoOffsets[self::LEVEL_INITIAL] = 0;
        $clientHello = $this->clientHelloData;

        if ($clientHello === '') {
            throw new QuicException('ClientHello is not available for Retry');
        }

        $this->sendCryptoOffsets[self::LEVEL_INITIAL] = \strlen($clientHello);
        $queuePacket(self::LEVEL_INITIAL, [new CryptoFrame(0, $clientHello)]);
    }

    public function localKeys(int $level): PacketKeys
    {
        if ($level === self::LEVEL_INITIAL) {
            return $this->isClient ? $this->initialClientKeys() : $this->initialServerKeys();
        }

        if ($level === self::LEVEL_HANDSHAKE) {
            $secrets = $this->handshakeSecrets();

            if ($secrets === null) {
                throw new QuicException('Handshake keys are not available');
            }

            return $this->isClient ? $secrets->clientKeys : $secrets->serverKeys;
        }

        if ($level === self::LEVEL_EARLY) {
            $keys = $this->tlsClient?->earlyKeys();

            if ($keys === null) {
                throw new QuicException('0-RTT keys are not available');
            }

            return $keys;
        }

        $secrets = $this->applicationSecrets();

        if ($secrets === null) {
            throw new QuicException('Application keys are not available');
        }

        return $this->isClient ? $secrets->clientKeys : $secrets->serverKeys;
    }

    public function peerHandshakeKeys(): PacketKeys
    {
        $secrets = $this->handshakeSecrets();

        if ($secrets === null) {
            throw new QuicException('Peer handshake keys are not available');
        }

        return $this->isClient ? $secrets->serverKeys : $secrets->clientKeys;
    }

    public function initialClientKeys(): PacketKeys
    {
        return $this->initialClientKeys ??= $this->initialSecrets()->clientKeys();
    }

    public function initialServerKeys(): PacketKeys
    {
        return $this->initialServerKeys ??= $this->initialSecrets()->serverKeys();
    }

    public function handshakeSecrets(): ?TrafficSecrets
    {
        return $this->isClient
            ? $this->tlsClient?->handshakeSecrets()
            : $this->tlsServer?->handshakeSecrets();
    }

    public function applicationSecrets(): ?TrafficSecrets
    {
        return $this->isClient
            ? $this->tlsClient?->applicationSecrets()
            : $this->tlsServer?->applicationSecrets();
    }

    public function applicationKeyPhase(): bool
    {
        return $this->applicationKeyPhase;
    }

    public function serverEarlyDataKeys(): ?PacketKeys
    {
        $tlsServer = $this->tlsServer;

        if ($tlsServer === null || !$tlsServer->isEarlyDataAccepted()) {
            return null;
        }

        return $tlsServer->earlyKeys();
    }

    public function isServerEarlyDataAuthenticated(): bool
    {
        if ($this->isClient || $this->tlsServer === null) {
            return false;
        }

        return $this->tlsServer->isEarlyDataAccepted() && $this->tlsServer->earlyKeys() !== null;
    }

    public function isComplete(): bool
    {
        return $this->isClient
            ? $this->tlsClient?->isComplete() === true
            : $this->tlsServer?->isComplete() === true;
    }

    public function consumeKeyUpdateRequest(): bool
    {
        return $this->isClient
            ? $this->tlsClient?->consumeKeyUpdateRequest() === true
            : $this->tlsServer?->consumeKeyUpdateRequest() === true;
    }

    public function peerTransportParameters(): ?TransportParameters
    {
        if ($this->isClient) {
            return $this->tlsClient?->peerTransportParameters()
                ?? $this->resumptionTicket?->serverTransportParameters;
        }

        return $this->tlsServer?->peerTransportParameters();
    }

    public function resumptionTicket(): ?ClientResumptionTicket
    {
        return $this->tlsClient?->resumptionTicket();
    }

    public function isEarlyDataAccepted(): bool
    {
        if ($this->isClient) {
            return $this->tlsClient?->earlyDataAccepted() === true;
        }

        return $this->tlsServer?->isEarlyDataAccepted() === true;
    }

    public function serverCertificate(): ?CertificateMessage
    {
        return $this->tlsClient?->serverCertificate();
    }

    public function clientCertificate(): ?CertificateMessage
    {
        return $this->tlsServer?->clientCertificate();
    }

    public function earlyDataTicket(): ?ClientResumptionTicket
    {
        return $this->resumptionTicket;
    }

    public function sessionTicketFrame(int $lifetime, int $ageAdd, int $maxEarlyData): CryptoFrame
    {
        if ($this->isClient) {
            throw new QuicException('Only a server can issue session tickets');
        }

        $tlsServer = $this->tlsServer;

        if ($tlsServer === null) {
            throw new QuicException('TLS server is not initialized');
        }

        $message = $tlsServer->issueNewSessionTicket($lifetime, $ageAdd, $maxEarlyData);
        $bytes = $message->encode();
        $offset = $this->sendCryptoOffsets[self::LEVEL_APPLICATION];
        $this->sendCryptoOffsets[self::LEVEL_APPLICATION] = $offset + \strlen($bytes);

        return new CryptoFrame($offset, $bytes);
    }

    /**
     * @param Closure(int, list<CryptoFrame>): void $queuePacket
     */
    public function queueKeyUpdate(bool $requestPeerUpdate, Closure $queuePacket): void
    {
        if ($this->keyUpdateQueued || $this->keyUpdateAwaitingAck) {
            throw new QuicException('Previous KeyUpdate has not been acknowledged');
        }

        if ($this->isClient) {
            $tls = $this->tlsClient;

            if ($tls === null) {
                throw new QuicException('TLS client is not initialized');
            }

            $message = $tls->createKeyUpdateMessage($requestPeerUpdate);
        } else {
            $tls = $this->tlsServer;

            if ($tls === null) {
                throw new QuicException('TLS server is not initialized');
            }

            $message = $tls->createKeyUpdateMessage($requestPeerUpdate);
        }

        $bytes = $message->encode();
        $offset = $this->sendCryptoOffsets[self::LEVEL_APPLICATION];
        $this->sendCryptoOffsets[self::LEVEL_APPLICATION] = $offset + \strlen($bytes);
        $this->pendingKeyUpdateBytes = $bytes;
        $this->keyUpdateQueued = true;
        $queuePacket(self::LEVEL_APPLICATION, [new CryptoFrame($offset, $bytes)]);
    }

    public function isPendingKeyUpdateFrame(CryptoFrame $frame): bool
    {
        return $this->keyUpdateQueued
            && $this->pendingKeyUpdateBytes !== null
            && $frame->data === $this->pendingKeyUpdateBytes;
    }

    public function confirmKeyUpdateSent(int $packetNumber): void
    {
        if (!$this->keyUpdateQueued) {
            return;
        }

        if ($this->isClient) {
            $this->tlsClient?->rotateSendApplicationSecret();
        } else {
            $this->tlsServer?->rotateSendApplicationSecret();
        }

        $this->applicationKeyPhase = !$this->applicationKeyPhase;
        $this->keyUpdateQueued = false;
        $this->pendingKeyUpdateBytes = null;
        $this->keyUpdateAwaitingAck = true;
        $this->keyUpdateAwaitingPacketNumber = $packetNumber;
    }

    public function acknowledgeKeyUpdate(int $packetNumber): void
    {
        if ($this->keyUpdateAwaitingAck && $this->keyUpdateAwaitingPacketNumber === $packetNumber) {
            $this->keyUpdateAwaitingAck = false;
            $this->keyUpdateAwaitingPacketNumber = null;
        }
    }

    public function isKeyUpdateAwaitingAck(): bool
    {
        return $this->keyUpdateAwaitingAck;
    }

    public function keyUpdateAwaitingPacketNumber(): ?int
    {
        return $this->keyUpdateAwaitingPacketNumber;
    }

    public function isKeyUpdateQueued(): bool
    {
        return $this->keyUpdateQueued;
    }

    /**
     * @return array{payload: string, packetNumber: int, sourceConnectionId: ?\Renesans\Quic\ConnectionId, keyPhase: bool, reservedBits: int}
     */
    public function openPeerApplicationPacket(
        string $datagram,
        int $shortDestinationIdLength,
        int $largestReceived,
    ): array {
        $current = $this->currentPeerApplicationKeys();

        if ($current === null) {
            throw new QuicException('QUIC 1-RTT keys are not available');
        }

        try {
            return PacketCipher::openRaw($datagram, $current, $shortDestinationIdLength, false, $largestReceived);
        } catch (QuicException $exception) {
            if ($exception->getMessage() !== 'QUIC packet authentication failed') {
                throw $exception;
            }

            $firstException = $exception;
        }

        if ($this->previousPeerApplicationKeys !== null) {
            try {
                return PacketCipher::openRaw($datagram, $this->previousPeerApplicationKeys, $shortDestinationIdLength, false, $largestReceived);
            } catch (QuicException $exception) {
                if ($exception->getMessage() !== 'QUIC packet authentication failed') {
                    throw $exception;
                }
            }
        }

        $next = $this->nextPeerApplicationKeys();

        if ($next !== null) {
            try {
                return PacketCipher::openRaw($datagram, $next, $shortDestinationIdLength, false, $largestReceived);
            } catch (QuicException $exception) {
                if ($exception->getMessage() !== 'QUIC packet authentication failed') {
                    throw $exception;
                }
            }
        }

        throw $firstException;
    }

    public function validateClientTransportParameters(ConnectionId $peerConnectionId): void
    {
        if ($this->isClient || $this->clientTransportParametersValidated) {
            return;
        }

        $parameters = $this->tlsServer?->peerTransportParameters();

        if ($parameters === null) {
            return;
        }

        $this->clientTransportParametersValidated = true;

        if ($parameters->initialSourceConnectionId === null
            || !$parameters->initialSourceConnectionId->equals($peerConnectionId)) {
            throw new QuicException('Client initial_source_connection_id transport parameter mismatch', 0x08);
        }
    }

    private function currentPeerApplicationKeys(): ?PacketKeys
    {
        $secrets = $this->applicationSecrets();

        if ($secrets === null) {
            return null;
        }

        return $this->isClient ? $secrets->serverKeys : $secrets->clientKeys;
    }

    private function nextPeerApplicationKeys(): ?PacketKeys
    {
        return $this->isClient
            ? $this->tlsClient?->nextPeerApplicationKeys()
            : $this->tlsServer?->nextPeerApplicationKeys();
    }

    public function validateServerTransportParameters(
        ConnectionId $originalDestination,
        ?ConnectionId $peerConnectionId,
        ?ConnectionId $retrySourceId,
    ): void {
        if (!$this->isClient || $this->serverTransportParametersValidated) {
            return;
        }

        $parameters = $this->tlsClient?->peerTransportParameters();

        if ($parameters === null) {
            return;
        }

        $this->serverTransportParametersValidated = true;

        if ($parameters->originalDestinationConnectionId === null
            || !$parameters->originalDestinationConnectionId->equals($originalDestination)) {
            throw new QuicException('Server original_destination_connection_id transport parameter mismatch', 0x08);
        }

        if ($parameters->initialSourceConnectionId === null
            || $peerConnectionId === null
            || !$parameters->initialSourceConnectionId->equals($peerConnectionId)) {
            throw new QuicException('Server initial_source_connection_id transport parameter mismatch', 0x08);
        }

        if ($retrySourceId !== null) {
            if ($parameters->retrySourceConnectionId === null
                || !$parameters->retrySourceConnectionId->equals($retrySourceId)) {
                throw new QuicException('Server retry_source_connection_id transport parameter mismatch', 0x08);
            }
        } elseif ($parameters->retrySourceConnectionId !== null) {
            throw new QuicException('Unexpected retry_source_connection_id in server transport parameters', 0x08);
        }
    }

    public function tlsClient(): ?Tls13Client
    {
        return $this->tlsClient;
    }

    public function tlsServer(): ?Tls13Server
    {
        return $this->tlsServer;
    }

    private function initialSecrets(): InitialSecrets
    {
        if ($this->initialSecrets === null) {
            throw new \LogicException('Initial secrets are not derived');
        }

        return $this->initialSecrets;
    }
}
