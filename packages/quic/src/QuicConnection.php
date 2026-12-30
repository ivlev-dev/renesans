<?php

declare(strict_types=1);

namespace Renesans\Quic;

use OpenSSLAsymmetricKey;
use Renesans\Quic\Congestion\CongestionController;
use Renesans\Quic\Congestion\Pacer;
use Renesans\Quic\Crypto\InitialSecrets;
use Renesans\Quic\Crypto\RetryIntegrity;
use Renesans\Quic\Crypto\StatelessReset;
use Renesans\Quic\Crypto\PacketCipher;
use Renesans\Quic\Crypto\PacketKeys;
use Renesans\Quic\Frame\AckFrame;
use Renesans\Quic\Frame\ConnectionCloseFrame;
use Renesans\Quic\Frame\CryptoFrame;
use Renesans\Quic\Frame\DataBlockedFrame;
use Renesans\Quic\Frame\DatagramFrame;
use Renesans\Quic\Frame\Frame;
use Renesans\Quic\Frame\HandshakeDoneFrame;
use Renesans\Quic\Frame\MaxDataFrame;
use Renesans\Quic\Frame\MaxStreamDataFrame;
use Renesans\Quic\Frame\MaxStreamsFrame;
use Renesans\Quic\Frame\NewConnectionIdFrame;
use Renesans\Quic\Frame\NewTokenFrame;
use Renesans\Quic\Frame\PaddingFrame;
use Renesans\Quic\Frame\PathChallengeFrame;
use Renesans\Quic\Frame\PathResponseFrame;
use Renesans\Quic\Frame\PingFrame;
use Renesans\Quic\Frame\ResetStreamAtFrame;
use Renesans\Quic\Frame\ResetStreamFrame;
use Renesans\Quic\Frame\RetireConnectionIdFrame;
use Renesans\Quic\Frame\StopSendingFrame;
use Renesans\Quic\Frame\StreamDataBlockedFrame;
use Renesans\Quic\Frame\StreamFrame;
use Renesans\Quic\Frame\StreamsBlockedFrame;
use Renesans\Quic\Internal\ConnectionAckState;
use Renesans\Quic\Internal\ConnectionCryptoState;
use Renesans\Quic\Internal\ConnectionEarlyData;
use Renesans\Quic\Internal\ConnectionEventListeners;
use Renesans\Quic\Internal\ConnectionFramePolicy;
use Renesans\Quic\Internal\ConnectionLossRecovery;
use Renesans\Quic\Internal\ConnectionPathState;
use Renesans\Quic\Internal\ConnectionPendingApplicationFrames;
use Renesans\Quic\Internal\ConnectionRetryTokens;
use Renesans\Quic\Internal\ConnectionSendScheduler;
use Renesans\Quic\Internal\ConnectionStreamState;
use Renesans\Quic\Internal\LongHeaderParser;
use Renesans\Quic\Internal\MonotonicClock;
use Renesans\Quic\Internal\PacketProtection;
use Renesans\Quic\Internal\ReassemblyBuffer;
use Renesans\Quic\Observability\QuicMetrics;
use Renesans\Quic\Packet\RetryPacket;
use Renesans\Quic\Packet\LongPacketType;
use Renesans\Quic\Packet\VersionNegotiationPacket;
use Renesans\Quic\Tls\CertificateMessage;
use Renesans\Quic\Tls\CertificateValidator;
use Renesans\Quic\Tls\CertificateVerify;
use Renesans\Quic\Tls\ClientResumptionTicket;
use Renesans\Quic\Tls\EncryptionLevel;
use Renesans\Quic\Tls\HandshakeOutput;
use Renesans\Quic\Tls\ServerTicketStore;
use Renesans\Quic\Tls\Tls13Client;
use Renesans\Quic\Tls\Tls13Server;
use Renesans\Quic\Transport\TransportParameters;

/**
 * QUIC v1 connection state machine for client and server over datagram transport.
 *
 * Handles Initial/Handshake/1-RTT packet protection, TLS 1.3 CRYPTO exchange,
 * ACK generation, transport parameters and reliable STREAM delivery/reassembly.
 * Congestion control and loss recovery timers are intentionally minimal.
 */
final class QuicConnection
{
    private const string ROLE_CLIENT = 'client';
    private const string ROLE_SERVER = 'server';
    private const int LEVEL_INITIAL = 0;
    private const int LEVEL_HANDSHAKE = 1;
    private const int LEVEL_APPLICATION = 2;
    private const int LEVEL_EARLY = 3;
    private const float GRANULARITY = 0.001;
    private const float ACK_DELAY = 0.025;
    private const int DEFAULT_RETRY_TOKEN_TTL = 60;
    private const int DEFAULT_STREAM_URGENCY = 3;
    private const int TRANSPORT_ERROR_FRAME_ENCODING = 0x07;
    private const int TRANSPORT_ERROR_PROTOCOL_VIOLATION = 0x0A;

    private ?ConnectionId $localConnectionId = null;

    private ?ConnectionId $peerConnectionId = null;

    private ?ConnectionId $originalDestinationId = null;

    private ?ConnectionId $initialDestinationId = null;

    private ?ConnectionId $retrySourceId = null;

    private string $initialToken = '';

    private ?TransportParameters $localTransportParameters = null;

    private bool $started = false;

    private bool $handshakeComplete = false;

    private bool $handshakeConfirmed = false;

    private bool $closed = false;

    private ?int $closeErrorCode = null;

    private string $closeReason = '';

    private ?ConnectionCloseFrame $closingFrame = null;

    private int $closingLevel = self::LEVEL_APPLICATION;

    private ?float $closingDeadline = null;

    private bool $draining = false;

    private bool $pendingKeyUpdateResponse = false;

    private bool $peerConnectionRegistered = false;

    private bool $peerResetTokenInitialized = false;

    private ?\Closure $connectionIdChangeListener = null;

    private ?string $statelessResetSecret = null;

    private ConnectionRetryTokens $retryTokens;

    private bool $addressValidated = false;

    private int $bytesReceived = 0;

    private int $bytesSent = 0;

    private int $packetsSent = 0;

    private int $packetsReceived = 0;

    private ?float $lastActivityAt = null;

    private readonly CongestionController $congestion;

    private readonly Pacer $pacer;

    private readonly ConnectionSendScheduler $sendScheduler;

    private readonly ConnectionAckState $ackState;

    private readonly ConnectionCryptoState $crypto;

    private readonly ConnectionStreamState $streamState;

    private readonly ConnectionPathState $pathState;

    private readonly ConnectionPendingApplicationFrames $pendingApplicationFrames;

    private readonly ConnectionEventListeners $listeners;

    private readonly ConnectionEarlyData $earlyData;

    private readonly ConnectionLossRecovery $lossRecovery;

    private bool $flushingPending = false;

    private bool $ackPending = false;

    private ?float $ackDeadline = null;

    /** @var list<string> */
    private array $outgoingDatagrams = [];

    /** @var array<int, int> */
    private array $nextPacketNumber = [
        self::LEVEL_INITIAL => 0,
        self::LEVEL_HANDSHAKE => 0,
        self::LEVEL_APPLICATION => 0,
        self::LEVEL_EARLY => 0,
    ];

    private function __construct(
        private readonly string $role,
        private readonly ?\Closure $clock = null,
    ) {
        $this->retryTokens = new ConnectionRetryTokens();
        $this->sendScheduler = new ConnectionSendScheduler();
        $this->ackState = new ConnectionAckState();
        $this->crypto = new ConnectionCryptoState($role === self::ROLE_CLIENT);
        $this->streamState = new ConnectionStreamState($role === self::ROLE_CLIENT);
        $this->pathState = new ConnectionPathState();
        $this->pendingApplicationFrames = new ConnectionPendingApplicationFrames();
        $this->listeners = new ConnectionEventListeners();
        $this->earlyData = new ConnectionEarlyData($role === self::ROLE_CLIENT);
        $this->congestion = new CongestionController();
        $this->pacer = new Pacer(10.0 * $this->congestion->maxDatagramSize());
        $this->lossRecovery = new ConnectionLossRecovery(
            $this->congestion,
            $this->pacer,
            $this->queuePacket(...),
            $this->flushPendingPackets(...),
            $this->retransmissionLevel(...),
            $clock,
        );
    }

    private function time(?float $now = null): float
    {
        if ($now !== null) {
            return $now;
        }

        return $this->clock !== null ? ($this->clock)() : MonotonicClock::now();
    }

    public static function client(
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
    ): self {
        if ($alpn === '') {
            throw new \InvalidArgumentException('ALPN must not be empty');
        }

        $connection = new self(self::ROLE_CLIENT, $clock);
        $connectionIds = \random_bytes(16);
        $connection->localConnectionId = new ConnectionId(\substr($connectionIds, 0, 8));
        $connection->pathState->registerLocalConnectionId(0, $connection->localConnectionId);
        $connection->originalDestinationId = new ConnectionId(\substr($connectionIds, 8, 8));
        $connection->initialDestinationId = $connection->originalDestinationId;
        $parameters ??= TransportParameters::defaults($connection->localConnectionId);

        if ($parameters->initialSourceConnectionId === null) {
            $parameters->initialSourceConnectionId = $connection->localConnectionId;
        }

        $connection->localTransportParameters = $parameters;
        $connection->pathState->setActiveConnectionIdLimit($parameters->activeConnectionIdLimit);
        $connection->crypto->configureClient(
            $connection->originalDestinationId,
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

        return $connection;
    }

    /**
     * @param string|list<string> $certificate
     * @param OpenSSLAsymmetricKey|string $privateKey
     */
    public static function server(
        string|array $certificate,
        OpenSSLAsymmetricKey|string $privateKey,
        ?TransportParameters $parameters = null,
        int $signatureScheme = CertificateVerify::ECDSA_SECP256R1_SHA256,
        string $alpn = 'h3',
        bool $requireRetry = false,
        ?string $retrySecret = null,
        ?CertificateValidator $clientCertificateValidator = null,
        ?ServerTicketStore $ticketStore = null,
        ?string $retryPeerAddress = null,
        int $retryTokenTtl = self::DEFAULT_RETRY_TOKEN_TTL,
        ?string $statelessResetSecret = null,
        ?\Closure $clock = null,
        ?ConnectionId $localConnectionId = null,
    ): self {
        if ($alpn === '') {
            throw new \InvalidArgumentException('ALPN must not be empty');
        }

        if ($certificate === '' || $certificate === []) {
            throw new \InvalidArgumentException('Server certificate must not be empty');
        }

        if ($retryTokenTtl < 0) {
            throw new \InvalidArgumentException('Retry token TTL must not be negative');
        }

        $connection = new self(self::ROLE_SERVER, $clock);
        $connection->localConnectionId = $localConnectionId ?? new ConnectionId(\random_bytes(8));
        $connection->pathState->registerLocalConnectionId(0, $connection->localConnectionId);
        $connection->crypto->configureServer(
            $certificate,
            $privateKey,
            $parameters,
            $signatureScheme,
            $alpn,
            $clientCertificateValidator,
            $ticketStore,
        );
        $connection->retryTokens = new ConnectionRetryTokens(
            $requireRetry,
            $retrySecret,
            $retryPeerAddress ?? '',
            $retryTokenTtl,
            $clock,
        );
        $connection->statelessResetSecret = $statelessResetSecret;
        // Servers always start unvalidated; the address becomes validated when
        // a valid Retry token is presented or a Handshake packet is decrypted.

        return $connection;
    }

    /**
     * Starts the client handshake and returns outgoing Initial datagrams.
     *
     * @return list<string>
     */
    public function start(): array
    {
        if ($this->role !== self::ROLE_CLIENT) {
            throw new QuicException('Only a client connection can be started');
        }

        if ($this->started) {
            throw new QuicException('QUIC client handshake already started');
        }

        $this->started = true;
        $this->handleTlsOutput($this->crypto->startClient());

        return $this->flush();
    }

    /**
     * @return list<string>
     */
    public function flush(?float $now = null): array
    {
        if (!$this->sendScheduler->isEmpty()) {
            $this->flushPendingPackets($now);
        }

        if ($this->ackPending && $now !== null && $this->ackDeadline !== null
            && $now >= $this->ackDeadline && !$this->closed && $this->crypto->applicationSecrets() !== null) {
            $this->sendAckOnlyPacket($now);
        }

        $datagrams = $this->outgoingDatagrams;
        $this->outgoingDatagrams = [];

        if ($datagrams !== []) {
            $this->lastActivityAt = $this->time($now);
        }

        return $datagrams;
    }

    /**
     * @return list<string>
     */
    public function receiveDatagram(string $datagram, ?float $now = null): array
    {
        if ($this->closed) {
            if ($datagram === '' || $this->draining) {
                return [];
            }

            $sampleNow = $this->time($now);

            if ($this->closingFrame === null || $this->closingDeadline === null || $sampleNow >= $this->closingDeadline) {
                return [];
            }

            return $this->encodeClosingDatagram();
        }

        if ($datagram === '') {
            return [];
        }

        $this->bytesReceived += \strlen($datagram);
        $outgoing = [];

        foreach (PacketCodec::splitDatagram($datagram, $this->localConnectionId()->length()) as $packetBytes) {
            foreach ($this->receiveSinglePacket($packetBytes, $now) as $outgoingDatagram) {
                $outgoing[] = $outgoingDatagram;
            }

            if ($this->isClosed()) {
                break;
            }
        }

        return $outgoing;
    }

    /**
     * @return list<string>
     */
    private function receiveSinglePacket(string $datagram, ?float $now = null): array
    {
        if ($this->closed || $datagram === '') {
            return [];
        }

        $first = \ord($datagram[0]);
        $isLong = ($first & 0x80) !== 0;

        if ($isLong) {
            if (\strlen($datagram) < 7) {
                throw new QuicException('Truncated QUIC long header');
            }

            /** @var array{1: int} $unpackedVersion */
            $unpackedVersion = \unpack('N', $datagram, 1);
            $version = $unpackedVersion[1];

            if ($version === 0) {
                throw new QuicException('QUIC Version Negotiation received');
            }

            if ($version !== PacketCodec::VERSION_1) {
                if ($this->role === self::ROLE_SERVER && !$this->crypto->hasServer()) {
                    $headerInfo = LongHeaderParser::parseLongHeaderIds($datagram);
                    $negotiation = new VersionNegotiationPacket(
                        $headerInfo['source'],
                        $headerInfo['destination'],
                        [PacketCodec::VERSION_1],
                    );
                    $this->outgoingDatagrams[] = PacketCodec::encode($negotiation);

                    return $this->flush();
                }

                throw new QuicException('Unsupported QUIC version');
            }

            $type = LongPacketType::fromHeaderByte($first);

            if ($type === LongPacketType::Retry) {
                if ($this->role !== self::ROLE_CLIENT) {
                    throw new QuicException('Client-only Retry packet received by server');
                }

                return $this->handleRetryPacket($datagram);
            }

            if ($type === LongPacketType::Initial) {
                if ($this->role === self::ROLE_SERVER) {
                    $headerInfo = LongHeaderParser::parseLongHeaderIds($datagram);

                    if (!$this->acceptServerInitialOrRetry($datagram, $headerInfo)) {
                        return $this->flush();
                    }

                    $this->initializeServerFromClientInitial($headerInfo);
                    $keys = $this->crypto->initialClientKeys();
                } else {
                    $keys = $this->crypto->initialServerKeys();
                }

                $level = self::LEVEL_INITIAL;
            } elseif ($type === LongPacketType::ZeroRtt) {
                if ($this->role !== self::ROLE_SERVER) {
                    throw new QuicException('Server 0-RTT packet received by client');
                }

                $earlyKeys = $this->crypto->serverEarlyDataKeys();

                if ($earlyKeys === null) {
                    // Rejected or unsupported 0-RTT is discarded; the client retransmits in 1-RTT.
                    return $this->flush();
                }

                $keys = $earlyKeys;
                $level = self::LEVEL_EARLY;
            } elseif ($type === LongPacketType::Handshake) {
                $keys = $this->crypto->peerHandshakeKeys();
                $level = self::LEVEL_HANDSHAKE;
            } else {
                throw new QuicException('Unsupported QUIC long packet type');
            }

            $largestReceived = $this->ackState->largestReceived(self::packetNumberSpace($level));

            try {
                $packet = PacketCipher::openRaw(
                    $datagram,
                    $keys,
                    0,
                    $this->peerConnectionId === null,
                    $largestReceived,
                );
            } catch (QuicException $exception) {
                if ($exception->transportErrorCode() !== null) {
                    $this->abortWithError($level, $exception->transportErrorCode(), $exception->getMessage());

                    return $this->flush($now);
                }

                throw $exception;
            }

            if ($level === self::LEVEL_HANDSHAKE && $this->role === self::ROLE_SERVER) {
                $this->addressValidated = true;
            }

            if ($packet['sourceConnectionId'] !== null) {
                $this->peerConnectionId ??= $packet['sourceConnectionId'];
            }
        } else {
            $level = self::LEVEL_APPLICATION;
            $largestReceived = $this->ackState->largestReceived(self::packetNumberSpace($level));

            try {
                $packet = $this->crypto->openPeerApplicationPacket(
                    $datagram,
                    $this->localConnectionId()->length(),
                    $largestReceived,
                );
            } catch (QuicException $exception) {
                if ($this->handleStatelessReset($datagram)) {
                    return $this->flush();
                }

                if ($exception->transportErrorCode() !== null) {
                    $this->abortWithError($level, $exception->transportErrorCode(), $exception->getMessage());

                    return $this->flush($now);
                }

                throw $exception;
            }
        }

        $numberSpace = self::packetNumberSpace($level);
        $packetNumber = $packet['packetNumber'];

        if (!$this->ackState->registerReceived($level, $numberSpace, $packetNumber)) {
            return $this->flush();
        }

        $this->packetsReceived++;
        $this->lastActivityAt = $this->time($now);

        $payload = $packet['payload'];

        try {
            $frames = FrameCodec::decodeAll($payload);
        } catch (\Throwable $exception) {
            $this->abortWithError(
                $level,
                $this->transportErrorCode($exception, self::TRANSPORT_ERROR_FRAME_ENCODING),
                $exception->getMessage(),
            );

            return $this->flush($now);
        }

        $ackEliciting = false;

        foreach ($frames as $frame) {
            $violation = ConnectionFramePolicy::violation(
                $level,
                $frame,
                $this->role === self::ROLE_CLIENT,
                $this->isEarlyDataAuthenticated(),
            );

            if ($violation !== null) {
                $this->abortWithError($level, self::TRANSPORT_ERROR_PROTOCOL_VIOLATION, $violation);

                return $this->flush($now);
            }

            if (!$ackEliciting && ConnectionFramePolicy::isAckEliciting($frame)) {
                $ackEliciting = true;
            }
        }

        if (($level === self::LEVEL_APPLICATION
                || ($level === self::LEVEL_EARLY && $this->handshakeComplete))
            && $ackEliciting) {
            $this->ackPending = true;

            if ($this->ackDeadline === null && $now !== null) {
                $this->ackDeadline = $now + self::ACK_DELAY;
            }
        }

        foreach ($frames as $frame) {
            if ($this->closed) {
                break;
            }

            try {
                $this->handleFrame($level, $frame, $now);
            } catch (QuicException $exception) {
                $this->abortWithError(
                    $level,
                    $this->transportErrorCode($exception, self::TRANSPORT_ERROR_PROTOCOL_VIOLATION),
                    $exception->getMessage(),
                );

                if ($frame instanceof CryptoFrame) {
                    throw $exception;
                }

                break;
            } catch (\InvalidArgumentException|\ValueError $exception) {
                $this->abortWithError(
                    $level,
                    self::TRANSPORT_ERROR_FRAME_ENCODING,
                    $exception->getMessage(),
                );

                if ($frame instanceof CryptoFrame) {
                    throw $exception;
                }

                break;
            }
        }

        if ($this->sendScheduler->isEmpty() && !$this->ackPending) {
            $datagrams = $this->outgoingDatagrams;
            $this->outgoingDatagrams = [];

            return $datagrams;
        }

        return $this->flush($now);
    }

    /**
     * @param callable(QuicConnection): void $callback
     */
    public function onConnected(callable $callback): self
    {
        $this->listeners->onConnected($callback, $this->handshakeComplete, $this);

        return $this;
    }

    /**
     * @param callable(int, string, bool): void $callback
     */
    public function onStreamData(callable $callback): self
    {
        $this->streamState->onStreamData($callback);

        return $this;
    }

    /**
     * @param callable(string): void $callback
     */
    public function onDatagram(callable $callback): self
    {
        $this->listeners->onDatagram($callback);

        return $this;
    }

    public function sendDatagram(string $data): void
    {
        $level = $this->applicationDataLevel();
        $peerParameters = $this->peerTransportParameters();

        if ($peerParameters === null || $peerParameters->maxDatagramFrameSize === null) {
            throw new QuicException('Peer does not support QUIC DATAGRAM frames');
        }

        if (\strlen($data) > $peerParameters->maxDatagramFrameSize) {
            throw new QuicException('Datagram exceeds peer max_datagram_frame_size');
        }

        if ($level === self::LEVEL_EARLY) {
            $this->earlyData->reserveSendBytes(\strlen($data), $this->crypto->earlyDataTicket());
        }

        $frame = new DatagramFrame($data, true);

        if ($level === self::LEVEL_EARLY) {
            $this->earlyData->recordOutboundFrame($frame);
        }

        $this->queuePacket($level, [$frame]);
    }

    /**
     * @param callable(QuicConnection): void $callback
     */
    public function onClose(callable $callback): self
    {
        $this->listeners->onClose($callback);

        return $this;
    }

    public function isConnected(): bool
    {
        return $this->handshakeComplete;
    }

    public function isAddressValidated(): bool
    {
        return $this->addressValidated;
    }

    public function isHandshakeConfirmed(): bool
    {
        return $this->handshakeConfirmed;
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    public function localConnectionId(): ConnectionId
    {
        if ($this->localConnectionId === null) {
            throw new \LogicException('Local connection ID is not initialized');
        }

        return $this->localConnectionId;
    }

    public function peerConnectionId(): ?ConnectionId
    {
        return $this->peerConnectionId;
    }

    public function peerTransportParameters(): ?TransportParameters
    {
        return $this->crypto->peerTransportParameters();
    }

    public function localTransportParameters(): ?TransportParameters
    {
        return $this->localTransportParameters;
    }

    public function statelessResetToken(): ?string
    {
        if ($this->role === self::ROLE_SERVER) {
            $secret = $this->statelessResetSecret;
            $connectionId = $this->localConnectionId;

            if ($secret === null || $connectionId === null) {
                return null;
            }

            return StatelessReset::createToken($secret, $connectionId->bytes);
        }

        return $this->pathState->activePeerToken()
            ?? $this->peerTransportParameters()?->statelessResetToken;
    }

    public function resumptionTicket(): ?ClientResumptionTicket
    {
        return $this->crypto->resumptionTicket();
    }

    public function isEarlyDataAccepted(): bool
    {
        return $this->crypto->isEarlyDataAccepted();
    }

    public function serverCertificate(): ?CertificateMessage
    {
        return $this->crypto->serverCertificate();
    }

    public function clientCertificate(): ?CertificateMessage
    {
        return $this->crypto->clientCertificate();
    }

    public function openBidirectionalStream(): int
    {
        $this->applicationDataLevel();
        $this->initializeSendLimits();

        return $this->streamState->openBidirectional($this->role === self::ROLE_CLIENT ? 0 : 1);
    }

    public function openUnidirectionalStream(): int
    {
        $this->applicationDataLevel();
        $this->initializeSendLimits();

        return $this->streamState->openUnidirectional($this->role === self::ROLE_CLIENT ? 2 : 3);
    }

    public function writeStream(int $streamId, string $data, bool $fin = false): void
    {
        $level = $this->applicationDataLevel();
        $this->initializeSendLimits();
        $this->streamState->assertWritable($streamId);
        $offset = $this->streamState->sendOffset($streamId);

        if ($data === '') {
            if ($fin) {
                $frame = new StreamFrame($streamId, $offset, '', true, true);

                if ($level === self::LEVEL_EARLY) {
                    $this->earlyData->recordOutboundFrame($frame);
                }

                $this->queuePacket($level, [$frame]);
            }

            return;
        }

        $length = \strlen($data);
        $position = 0;

        while ($position < $length) {
            $chunkLength = $length - $position;

            if ($chunkLength > 1000) {
                $chunkLength = 1000;
            }

            $chunk = $chunkLength === $length ? $data : \substr($data, $position, $chunkLength);
            $this->streamState->assertSendCapacity($streamId, $offset, $chunkLength);

            if ($level === self::LEVEL_EARLY) {
                $this->earlyData->reserveSendBytes($chunkLength, $this->crypto->earlyDataTicket());
            }

            $position += $chunkLength;
            $this->streamState->recordStreamBytesSent($chunkLength);
            $isLast = $position >= $length;
            $frame = new StreamFrame($streamId, $offset, $chunk, $isLast && $fin, true);

            if ($level === self::LEVEL_EARLY) {
                $this->earlyData->recordOutboundFrame($frame);
            }

            $this->queuePacket($level, [$frame]);
            $offset += $chunkLength;
        }

        $this->streamState->setSendOffset($streamId, $offset);
    }

    /**
     * Sets RFC 9218 stream priority used by the application-data send scheduler.
     *
     * Lower urgency is sent first, non-incremental streams are preferred over
     * incremental streams with the same urgency, and equal priorities preserve
     * FIFO order (and therefore STREAM offsets within one stream).
     */
    public function setStreamPriority(int $streamId, int $urgency = self::DEFAULT_STREAM_URGENCY, bool $incremental = false): void
    {
        $this->sendScheduler->setPriority($streamId, $urgency, $incremental);
    }

    /**
     * @return array{urgency: int, incremental: bool}
     */
    public function streamPriority(int $streamId): array
    {
        return $this->sendScheduler->priority($streamId);
    }

    /**
     * Number of packet-sized entries waiting in the send scheduler queue.
     */
    public function pendingSendFrameCount(): int
    {
        return $this->sendScheduler->count();
    }

    /**
     * Stream IDs in the order their queued STREAM frames will be sent.
     *
     * Control-frame entries are not represented by a stream ID and are omitted.
     *
     * @return list<int>
     */
    public function pendingStreamOrder(): array
    {
        return $this->sendScheduler->pendingStreamOrder();
    }

    public function receivedStreamData(int $streamId): string
    {
        return $this->streamState->receivedStreamData($streamId);
    }

    public function consumeStreamData(int $streamId): string
    {
        $data = $this->streamState->consumeStreamData($streamId);

        if ($data !== '' && $this->handshakeComplete && !$this->closed) {
            $this->queuePacket(self::LEVEL_APPLICATION, []);
        }

        return $data;
    }

    public function closeReceiveStream(int $streamId): void
    {
        $this->streamState->closeReceiveStream($streamId);

        if ($this->handshakeComplete && !$this->closed) {
            $this->queuePacket(self::LEVEL_APPLICATION, []);
        }
    }

    public function bufferedStreamBytes(): int
    {
        return $this->streamState->bufferedStreamBytes();
    }

    public function isStreamFinished(int $streamId): bool
    {
        return $this->streamState->isStreamFinished($streamId);
    }

    public function isStreamReset(int $streamId): bool
    {
        return $this->streamState->isStreamReset($streamId);
    }

    public function resetErrorCode(int $streamId): ?int
    {
        return $this->streamState->resetErrorCode($streamId);
    }

    public function resetReliableSize(int $streamId): ?int
    {
        return $this->streamState->resetReliableSize($streamId);
    }

    public function stopSendingErrorCode(int $streamId): ?int
    {
        return $this->streamState->stopSendingErrorCode($streamId);
    }

    /**
     * @param callable(int, int, int|null): void $callback Receives stream ID, error code and reliable size for RESET_STREAM_AT.
     */
    public function onStreamReset(callable $callback): self
    {
        $this->streamState->onStreamReset($callback);

        return $this;
    }

    /**
     * @param callable(int, int): void $callback Receives stream ID and error code from STOP_SENDING.
     */
    public function onStopSending(callable $callback): self
    {
        $this->streamState->onStopSending($callback);

        return $this;
    }

    public function resetStream(int $streamId, int $errorCode = 0): void
    {
        $this->assertConnected();
        $finalSize = $this->streamState->markResetStream($streamId, $errorCode);
        $this->queuePacket(self::LEVEL_APPLICATION, [new ResetStreamFrame($streamId, $errorCode, $finalSize)]);
    }

    public function resetStreamAt(int $streamId, int $errorCode, int $reliableSize): void
    {
        $this->assertConnected();
        $reset = $this->streamState->markResetStreamAt($streamId, $errorCode, $reliableSize);
        $this->queuePacket(self::LEVEL_APPLICATION, [
            new ResetStreamAtFrame($streamId, $errorCode, $reset['finalSize'], $reset['reliableSize']),
        ]);
    }

    public function stopSending(int $streamId, int $errorCode = 0): void
    {
        $this->assertConnected();
        $this->queuePacket(self::LEVEL_APPLICATION, [new StopSendingFrame($streamId, $errorCode)]);
    }

    public function issueNewConnectionId(): int
    {
        $this->assertConnected();
        $issued = $this->pathState->issueLocalConnectionId();
        $token = $this->statelessResetSecret !== null
            ? StatelessReset::createToken($this->statelessResetSecret, $issued['connectionId']->bytes)
            : \random_bytes(16);
        $this->queuePacket(self::LEVEL_APPLICATION, [
            new NewConnectionIdFrame(
                $issued['sequence'],
                0,
                $issued['connectionId'],
                $token,
            ),
        ]);

        if ($this->connectionIdChangeListener !== null) {
            ($this->connectionIdChangeListener)();
        }

        return $issued['sequence'];
    }

    /**
     * @return list<string>
     */
    public function rotatePeerConnectionId(): array
    {
        $this->assertConnected();
        $rotation = $this->pathState->rotatePeerConnectionId();

        if ($rotation === null) {
            throw new QuicException('No alternate peer connection ID is available');
        }

        $this->peerConnectionId = $rotation['connectionId'];
        $this->queuePacket(self::LEVEL_APPLICATION, [new RetireConnectionIdFrame($rotation['oldSequence'])]);

        return $this->flush();
    }

    public function setConnectionIdChangeListener(?callable $listener): void
    {
        $this->connectionIdChangeListener = $listener === null ? null : \Closure::fromCallable($listener);
    }

    public function isDrainingComplete(?float $now = null): bool
    {
        if (!$this->closed) {
            return false;
        }

        if ($this->closingDeadline === null) {
            return true;
        }

        return $this->time($now) >= $this->closingDeadline;
    }

    /**
     * @return list<string>
     */
    public function initiatePathChallenge(?string $data = null): array
    {
        $this->assertConnected();
        $challenge = $this->pathState->startPathChallenge($data);
        $this->queuePacket(self::LEVEL_APPLICATION, [new PathChallengeFrame($challenge)]);

        return $this->flush();
    }

    /**
     * @return list<string>
     */
    public function initiatePathChallengeDatagram(?string $data = null, bool $trackLossRecovery = true): array
    {
        $this->assertConnected();
        $challenge = $this->pathState->startPathChallenge($data);

        return $this->encodePathChallengeDatagram($challenge, $trackLossRecovery);
    }

    /**
     * @return list<string>
     */
    public function encodePathChallengeDatagram(?string $challenge = null, bool $trackLossRecovery = false): array
    {
        $challenge ??= $this->pathState->pendingPathChallenge();

        if ($challenge === null) {
            return [];
        }

        $this->assertConnected();
        $payload = FrameCodec::encode(new PathChallengeFrame($challenge));
        $packetNumber = $this->nextPacketNumber[self::LEVEL_APPLICATION];
        $keys = $this->crypto->localKeys(self::LEVEL_APPLICATION);
        $protected = $this->protectPacket(self::LEVEL_APPLICATION, $packetNumber, $payload, $keys);
        $packetSize = \strlen($protected);

        if ($this->exceedsAntiAmplificationLimit($packetSize)) {
            return [];
        }

        $this->nextPacketNumber[self::LEVEL_APPLICATION]++;
        $this->lossRecovery->recordSentPacketNumber(self::LEVEL_APPLICATION, $packetNumber);

        if ($trackLossRecovery) {
            $this->lossRecovery->recordSent(
                self::LEVEL_APPLICATION,
                $packetNumber,
                $this->time(),
                $packetSize,
                [new PathChallengeFrame($challenge)],
                self::LEVEL_APPLICATION,
            );
        }

        $this->bytesSent += $packetSize;
        $this->packetsSent++;

        return [$protected];
    }

    public function pendingPathChallenge(): ?string
    {
        return $this->pathState->pendingPathChallenge();
    }

    public function cancelPathChallenge(): void
    {
        $this->pathState->cancelPathChallenge();
    }

    public function isPathValidated(): bool
    {
        return $this->pathState->isPathValidated();
    }

    public function congestionWindow(): int
    {
        return $this->congestion->window();
    }

    public function bytesInFlight(): int
    {
        return $this->congestion->bytesInFlight();
    }

    public function matchesLocalConnectionId(string $bytes): bool
    {
        return $this->pathState->matchesLocalConnectionId($bytes);
    }

    /**
     * @return list<string>
     */
    public function localConnectionIds(): array
    {
        return $this->pathState->localConnectionIdBytes();
    }

    /**
     * Sends a TLS 1.3 KeyUpdate in 1-RTT CRYPTO stream and rotates this endpoint's send keys.
     *
     * @return list<string>
     */
    public function sendKeyUpdate(bool $requestPeerUpdate = false): array
    {
        $this->assertConnected();

        if ($this->crypto->isKeyUpdateAwaitingAck()) {
            throw new QuicException('Previous KeyUpdate has not been acknowledged');
        }

        $this->queueKeyUpdate($requestPeerUpdate);

        return $this->flush();
    }

    /**
     * Issues a TLS 1.3 NewSessionTicket in the 1-RTT CRYPTO stream.
     *
     * @return list<string>
     */
    public function issueNewSessionTicket(int $lifetime = 86_400, int $ageAdd = 0, int $maxEarlyData = 0): array
    {
        $this->assertConnected();
        $frame = $this->crypto->sessionTicketFrame($lifetime, $ageAdd, $maxEarlyData);
        $this->queuePacket(self::LEVEL_APPLICATION, [$frame]);

        return $this->flush();
    }

    public function nextTimeout(?float $now = null): ?float
    {
        if ($this->closed) {
            if ($this->closingDeadline === null) {
                return null;
            }

            $now ??= $this->time();

            return \max(0.0, $this->closingDeadline - $now);
        }

        $now ??= $this->time();

        if ($this->ackPending && $this->ackDeadline === null) {
            $this->ackDeadline = $now + self::ACK_DELAY;
        }

        $earliest = $this->lossRecovery->earliestDeadline($now, $this->peerMaxAckDelay());
        $idleDeadline = $this->idleDeadline();

        if ($idleDeadline !== null && ($earliest === null || $idleDeadline < $earliest)) {
            $earliest = $idleDeadline;
        }

        $head = $this->sendScheduler->peek();

        if ($head !== null) {
            $size = $this->estimateFramesSize($head['frames']);

            if ($this->congestion->canSend($size)) {
                $rate = $this->pacingRate();

                if ($rate > 0.0) {
                    $delay = $this->pacer->delay($now, $size, $rate);

                    if ($delay > 0.0) {
                        $deadline = $now + $delay;

                        if ($earliest === null || $deadline < $earliest) {
                            $earliest = $deadline;
                        }
                    }
                }
            }
        }

        if ($this->ackPending) {
            if ($earliest === null || $this->ackDeadline < $earliest) {
                $earliest = $this->ackDeadline;
            }
        }

        if ($earliest === null) {
            return null;
        }

        return \max(0.0, $earliest - $now);
    }

    /**
     * @return list<string>
     */
    public function onTimeout(?float $now = null): array
    {
        $now ??= $this->time();

        if ($this->closed) {
            if ($this->closingDeadline !== null && $now >= $this->closingDeadline) {
                $this->closingFrame = null;
                $this->closingDeadline = null;
                $this->draining = false;
            }

            return [];
        }

        $idleDeadline = $this->idleDeadline();

        if ($idleDeadline !== null && $now >= $idleDeadline) {
            $this->closed = true;
            $this->listeners->notifyClose($this);

            return [];
        }

        $this->lossRecovery->onTimeout($now, $this->peerMaxAckDelay());

        if ($this->lossRecovery->ptoTimedOut()) {
            return $this->close(0x10, 'No viable path');
        }

        if ($this->ackPending && ($this->ackDeadline === null || $now >= $this->ackDeadline)) {
            $this->ackDeadline = $now;
        }

        return $this->flush($now);
    }

    /**
     * @return list<string>
     */
    public function retransmitUnacked(): array
    {
        if ($this->closed) {
            return [];
        }

        $now = $this->time() + 1_000_000_000.0;
        $this->lossRecovery->onTimeout($now, $this->peerMaxAckDelay());

        if ($this->lossRecovery->ptoTimedOut()) {
            return $this->close(0x10, 'No viable path');
        }

        return $this->flush();
    }

    private function idleDeadline(): ?float
    {
        if ($this->lastActivityAt === null) {
            return null;
        }

        $timeout = $this->effectiveIdleTimeout();

        if ($timeout === null || $timeout <= 0.0) {
            return null;
        }

        $floor = 3.0 * $this->lossRecovery->probeTimeout($this->peerMaxAckDelay());

        return $this->lastActivityAt + \max($timeout, $floor);
    }

    private function effectiveIdleTimeout(): ?float
    {
        $timeoutMs = null;

        foreach ([$this->localTransportParameters, $this->peerTransportParameters()] as $parameters) {
            if ($parameters === null || $parameters->maxIdleTimeout <= 0) {
                continue;
            }

            $timeoutMs = $timeoutMs === null
                ? $parameters->maxIdleTimeout
                : \min($timeoutMs, $parameters->maxIdleTimeout);
        }

        return $timeoutMs === null ? null : $timeoutMs / 1000.0;
    }

    /**
     * @return list<string>
     */
    public function close(int $errorCode = 0, string $reason = '', bool $flush = true, bool $application = false): array
    {
        if ($this->closed) {
            return [];
        }

        $level = $this->closingLevelForClose();

        if ($level !== self::LEVEL_APPLICATION) {
            $application = false;
        }

        $frame = new ConnectionCloseFrame($errorCode, 0, $reason, $application);

        try {
            $this->queuePacket($level, [$frame]);
        } catch (\Throwable $error) {
            \error_log(sprintf(
                'QUIC %s failed to enqueue CONNECTION_CLOSE: %s: %s',
                $this->role,
                $error::class,
                $error->getMessage(),
            ));
        }

        $this->setClosingState($level, $frame, $errorCode, $reason, false);
        $this->listeners->notifyClose($this);

        return $flush ? $this->flush() : [];
    }

    private function closingLevelForClose(): int
    {
        if ($this->handshakeComplete && $this->crypto->applicationSecrets() !== null) {
            return self::LEVEL_APPLICATION;
        }

        if ($this->crypto->handshakeSecrets() !== null) {
            return self::LEVEL_HANDSHAKE;
        }

        return self::LEVEL_INITIAL;
    }

    private function setClosingState(
        int $level,
        ?ConnectionCloseFrame $frame,
        int $errorCode,
        string $reason,
        bool $draining,
    ): void {
        $this->closed = true;
        $this->closeErrorCode = $errorCode;
        $this->closeReason = $reason;
        $this->closingFrame = $draining ? null : $frame;
        $this->closingLevel = $level;
        $this->draining = $draining;
        $this->closingDeadline = $this->time()
            + 3.0 * $this->lossRecovery->probeTimeout($this->peerMaxAckDelay());
    }

    /**
     * @return list<string>
     */
    private function encodeClosingDatagram(): array
    {
        $frame = $this->closingFrame;

        if ($frame === null) {
            return [];
        }

        try {
            $payload = FrameCodec::encode($frame);
            $packetNumber = $this->nextPacketNumber[self::packetNumberSpace($this->closingLevel)];
            $keys = $this->crypto->localKeys($this->closingLevel);
            $protected = $this->protectPacket($this->closingLevel, $packetNumber, $payload, $keys);
        } catch (\Throwable $error) {
            \error_log(sprintf(
                'QUIC %s failed to encode closing datagram: %s: %s',
                $this->role,
                $error::class,
                $error->getMessage(),
            ));

            return [];
        }

        if ($this->exceedsAntiAmplificationLimit(\strlen($protected))) {
            return [];
        }

        $closingSpace = self::packetNumberSpace($this->closingLevel);
        $this->lossRecovery->recordSentPacketNumber($closingSpace, $packetNumber);
        $this->nextPacketNumber[$closingSpace]++;
        $this->bytesSent += \strlen($protected);
        $this->packetsSent++;

        return [$protected];
    }

    public function closeErrorCode(): ?int
    {
        return $this->closeErrorCode;
    }

    public function closeReason(): string
    {
        return $this->closeReason;
    }

    /**
     * True when this server connection accepted and authenticated a 0-RTT
     * ticket (validated ticket/replay state and derived early traffic keys).
     */
    public function isEarlyDataAuthenticated(): bool
    {
        return $this->crypto->isServerEarlyDataAuthenticated();
    }

    private function abortWithError(int $level, int $errorCode, string $reason): void
    {
        if ($this->closed) {
            return;
        }

        $frame = new ConnectionCloseFrame($errorCode, 0, $reason, false);
        $sendLevel = $level;

        if ($level === self::LEVEL_APPLICATION) {
            if (!$this->handshakeComplete || $this->crypto->applicationSecrets() === null) {
                $sendLevel = $this->crypto->handshakeSecrets() !== null
                    ? self::LEVEL_HANDSHAKE
                    : self::LEVEL_INITIAL;
            }
        } elseif ($level === self::LEVEL_HANDSHAKE && $this->crypto->handshakeSecrets() === null) {
            $sendLevel = self::LEVEL_INITIAL;
        } elseif ($level === self::LEVEL_EARLY) {
            $sendLevel = self::LEVEL_INITIAL;
        }

        try {
            $this->queuePacket($sendLevel, [$frame]);
        } catch (\Throwable $error) {
            \error_log(sprintf(
                'QUIC %s failed to enqueue error CONNECTION_CLOSE (%d): %s: %s',
                $this->role,
                $errorCode,
                $error::class,
                $error->getMessage(),
            ));
        }

        $this->setClosingState($sendLevel, $frame, $errorCode, $reason, false);
        $this->listeners->notifyClose($this);
    }

    private function bufferApplicationFrame(Frame $frame): void
    {
        if (!$this->pendingApplicationFrames->buffer($frame)) {
            $this->abortWithError(
                self::LEVEL_APPLICATION,
                self::TRANSPORT_ERROR_PROTOCOL_VIOLATION,
                'Too many application frames before handshake completion',
            );
        }
    }

    private function flushPendingApplicationFrames(): void
    {
        if (!$this->handshakeComplete || $this->pendingApplicationFrames->isEmpty()) {
            return;
        }

        foreach ($this->pendingApplicationFrames->drain() as $frame) {
            if ($this->closed) {
                return;
            }

            $this->handleFrame(self::LEVEL_APPLICATION, $frame);
        }
    }

    private function handleFrame(int $level, Frame $frame, ?float $now = null): void
    {
        if ($this->closed) {
            return;
        }

        if ($level === self::LEVEL_APPLICATION
            && !$this->handshakeComplete
            && ConnectionFramePolicy::requiresApplicationAuthentication($frame)) {
            $this->bufferApplicationFrame($frame);

            return;
        }

        if ($frame instanceof AckFrame) {
            $this->lossRecovery->acknowledge(
                self::packetNumberSpace($level),
                $frame,
                $now,
                $this->peerAckDelayExponent(),
                $this->peerMaxAckDelay(),
            );
            $this->handleKeyUpdateAcknowledged($frame);

            return;
        }
        if ($frame instanceof PaddingFrame) {
            return;
        }
        if ($frame instanceof CryptoFrame) {
            $newData = $this->crypto->receiveCryptoData($level, $frame->offset, $frame->data);

            if ($newData !== '') {
                $this->processTlsData($newData);
                $this->crypto->releaseCryptoData($level);
            }

            return;
        }

        if ($frame instanceof StreamFrame) {
            if ($level === self::LEVEL_EARLY) {
                $this->earlyData->recordReceivedBytes(\strlen($frame->data), $this->crypto->tlsServer());
            }

            $this->initializeReceiveLimits();
            $this->streamState->handleStreamFrame($frame);

            return;
        }

        if ($frame instanceof DatagramFrame) {
            if ($level === self::LEVEL_EARLY) {
                $this->earlyData->recordReceivedBytes(\strlen($frame->data), $this->crypto->tlsServer());
            }

            $this->listeners->notifyDatagram($frame->data);

            return;
        }

        if ($frame instanceof HandshakeDoneFrame) {
            $this->handshakeConfirmed = true;

            if ($this->role === self::ROLE_CLIENT && $this->crypto->applicationSecrets() !== null) {
                $this->queuePacket(self::LEVEL_APPLICATION, []);
            }

            return;
        }

        $this->initializeReceiveLimits();

        if ($this->streamState->applyControlFrame($frame)) {
            return;
        }

        if ($this->pathState->applyControlFrame($frame)) {
            $this->syncPathEvents();

            if ($this->connectionIdChangeListener !== null && $frame instanceof RetireConnectionIdFrame) {
                ($this->connectionIdChangeListener)();
            }
        }

        if ($frame instanceof PathChallengeFrame) {
            $this->queuePacket(self::LEVEL_APPLICATION, [new PathResponseFrame($frame->data)]);

            return;
        }

        if ($frame instanceof ConnectionCloseFrame) {
            $draining = $frame->application;
            $this->setClosingState(
                $frame->application ? self::LEVEL_APPLICATION : $level,
                null,
                $frame->errorCode,
                $frame->reason,
                true,
            );
            $this->listeners->notifyClose($this);
        }
    }

    private function handleKeyUpdateAcknowledged(AckFrame $ack): void
    {
        $through = $this->crypto->keyUpdateAwaitingPacketNumber();

        if ($through !== null && self::acknowledgesPacketNumber($ack, $through)) {
            $this->crypto->acknowledgeKeyUpdate($through);

            if ($this->pendingKeyUpdateResponse) {
                $this->pendingKeyUpdateResponse = false;

                try {
                    $this->queueKeyUpdate(false);
                } catch (QuicException) {
                    $this->pendingKeyUpdateResponse = true;
                }
            }
        }
    }

    private static function acknowledgesPacketNumber(AckFrame $ack, int $packetNumber): bool
    {
        if ($packetNumber > $ack->largestAcknowledged) {
            return false;
        }

        $lowest = $ack->largestAcknowledged - $ack->firstAckRange;

        if ($packetNumber >= $lowest) {
            return true;
        }

        $nextLargest = $lowest - 2;

        foreach ($ack->ackRanges as $range) {
            $rangeLargest = $nextLargest - $range['gap'];
            $rangeSmallest = $rangeLargest - $range['length'];

            if ($packetNumber >= $rangeSmallest && $packetNumber <= $rangeLargest) {
                return true;
            }

            if ($rangeSmallest < 0) {
                break;
            }

            $nextLargest = $rangeSmallest - 2;
        }

        return false;
    }

    private function syncPathEvents(): void
    {
        foreach ($this->pathState->takeRetiredPeerSequences() as $sequence) {
            $this->queuePacket(self::LEVEL_APPLICATION, [new RetireConnectionIdFrame($sequence)]);
        }

        $change = $this->pathState->takeActivePeerChange();

        if ($change !== null) {
            $this->peerConnectionId = $change['connectionId'];
        }
    }

    private function peerAckDelayExponent(): int
    {
        $parameters = $this->peerTransportParameters();

        return $parameters === null ? 3 : $parameters->ackDelayExponent;
    }

    private function processTlsData(string $data): void
    {
        foreach ($this->crypto->receiveTlsData($data) as $output) {
            $this->handleTlsOutput($output);
        }

        $this->earlyData->resolve(
            $this->crypto->tlsClient(),
            $this->lossRecovery->discardEarlySentPackets(...),
            function (): void {
                $this->dropEarlyPendingPackets();
            },
        );
        $this->maybeCompleteHandshake();
        $this->crypto->validateServerTransportParameters(
            $this->originalDestinationId(),
            $this->peerConnectionId,
            $this->retrySourceId,
        );

        if ($this->role === self::ROLE_SERVER && $this->peerConnectionId !== null) {
            $this->crypto->validateClientTransportParameters($this->peerConnectionId);
        }

        $this->registerPeerConnectionState();
        $this->initializePeerResetToken();

        if ($this->handshakeComplete && $this->crypto->consumeKeyUpdateRequest()) {
            try {
                $this->queueKeyUpdate(false);
            } catch (QuicException) {
                $this->pendingKeyUpdateResponse = true;
            }
        }
    }

    private function registerPeerConnectionState(): void
    {
        $peerConnectionId = $this->peerConnectionId;

        if ($peerConnectionId === null || $this->peerConnectionRegistered) {
            return;
        }

        $this->peerConnectionRegistered = true;
        $this->pathState->registerActivePeerConnection($peerConnectionId, null);
    }

    private function initializePeerResetToken(): void
    {
        if ($this->role !== self::ROLE_CLIENT || $this->peerResetTokenInitialized || $this->peerConnectionId === null) {
            return;
        }

        $token = $this->peerTransportParameters()?->statelessResetToken;

        if ($token === null) {
            return;
        }

        $this->peerResetTokenInitialized = true;
        $this->pathState->registerActivePeerConnection($this->peerConnectionId, $token);
    }

    private function handleTlsOutput(HandshakeOutput $output): void
    {
        $this->crypto->handleTlsOutput($output, $this->queuePacket(...));
    }

    private function maybeCompleteHandshake(): void
    {
        if ($this->handshakeComplete) {
            return;
        }

        if (!$this->crypto->isComplete()) {
            return;
        }

        $this->handshakeComplete = true;

        if ($this->role === self::ROLE_SERVER) {
            if ($this->ackState->hasPackets(self::LEVEL_HANDSHAKE)) {
                $this->queuePacket(self::LEVEL_HANDSHAKE, []);
            }

            $this->queuePacket(self::LEVEL_APPLICATION, [new HandshakeDoneFrame()]);
            $this->handshakeConfirmed = true;
        } else {
            $this->flushEarlyFallback();
        }

        $this->listeners->notifyConnected($this);

        $this->flushPendingApplicationFrames();
    }

    /**
     * @param list<Frame> $frames
     */
    private function queuePacket(int $level, array $frames): void
    {
        if ($level === self::LEVEL_APPLICATION
            && \count($frames) === 1
            && ($frames[0] instanceof DatagramFrame || $frames[0] instanceof StreamFrame)
            && $this->sendScheduler->isEmpty()
            && $this->streamState->pendingMaxData() === null
            && $this->streamState->pendingMaxStreamData() === []) {
            if ($this->sendFastApplicationFrame($frames[0])) {
                return;
            }

            $this->enqueuePendingPacket($level, $frames);

            return;
        }

        $ackEliciting = ConnectionFramePolicy::framesAreAckEliciting($frames);

        if ($level === self::LEVEL_APPLICATION && $ackEliciting && !$this->sendScheduler->isEmpty()) {
            $this->enqueuePendingPacket($level, $frames);

            return;
        }

        if (!$this->sendPacket($level, $frames, null, $ackEliciting)) {
            $this->enqueuePendingPacket($level, $frames);
        }
    }

    /**
     * @param list<Frame> $frames
     */
    private function enqueuePendingPacket(int $level, array $frames): void
    {
        $this->sendScheduler->enqueue($level, $frames);
    }

    /**
     * @param list<Frame> $frames
     */
    private function sendPacket(int $level, array $frames, ?float $now = null, ?bool $ackEliciting = null): bool
    {
        $flowFrames = [];
        $pendingMaxData = $this->streamState->pendingMaxData();

        if ($pendingMaxData !== null) {
            $flowFrames[] = new MaxDataFrame($pendingMaxData);
        }

        foreach ($this->streamState->pendingMaxStreamData() as $streamId => $maxData) {
            $flowFrames[] = new MaxStreamDataFrame($streamId, $maxData);
        }

        $trackedFrames = $flowFrames === [] ? $frames : [...$frames, ...$flowFrames];
        $retransmittable = ConnectionFramePolicy::retransmittableFrames($trackedFrames);
        $ackEliciting = ($ackEliciting ?? ConnectionFramePolicy::framesAreAckEliciting($frames))
            || $flowFrames !== [];
        $numberSpace = self::packetNumberSpace($level);
        $needsTimestamp = $ackEliciting
            && ($numberSpace !== self::LEVEL_APPLICATION || $retransmittable !== []);

        if ($needsTimestamp && $now === null) {
            $now = $this->time();
        }

        $ackPayload = $this->ackState->buildPayload($level);
        $payload = $ackPayload ?? '';
        $flowPayload = '';

        foreach ($flowFrames as $flowFrame) {
            $flowPayload .= FrameCodec::encode($flowFrame);
        }

        foreach ($frames as $frame) {
            $payload .= FrameCodec::encode($frame);
        }

        if ($numberSpace === self::LEVEL_APPLICATION && $ackEliciting) {
            $estimatedSize = \strlen($payload) + \strlen($flowPayload) + 64;

            if (!$this->canSendApplicationPacket($estimatedSize, $now)) {
                return false;
            }
        }

        if ($flowPayload !== '') {
            $payload .= $flowPayload;
        }

        if ($level === self::LEVEL_INITIAL && ($this->role === self::ROLE_CLIENT || $ackEliciting)) {
            if ($this->role === self::ROLE_CLIENT) {
                $initialDestination = $this->initialDestinationId();
                $initialToken = $this->initialToken;
            } else {
                $initialDestination = $this->peerConnectionId;

                if ($initialDestination === null) {
                    return false;
                }

                $initialToken = '';
            }

            $payload = PacketProtection::padClientInitialPayload(
                $payload,
                $initialDestination,
                $this->localConnectionId(),
                $initialToken,
            );
        }

        $packetNumber = $this->nextPacketNumber[$numberSpace];
        $keys = $this->crypto->localKeys($level);
        $protected = $this->protectPacket($level, $packetNumber, $payload, $keys);
        $packetSize = \strlen($protected);

        if ($this->exceedsAntiAmplificationLimit($packetSize)) {
            return false;
        }

        if ($flowPayload !== '') {
            $this->streamState->clearPendingFlowControl();
        }

        $this->nextPacketNumber[$numberSpace]++;
        $this->lossRecovery->recordSentPacketNumber($numberSpace, $packetNumber);
        $this->bytesSent += $packetSize;
        $this->packetsSent++;
        $this->outgoingDatagrams[] = $protected;

        foreach ($frames as $frame) {
            if ($frame instanceof CryptoFrame && $this->crypto->isPendingKeyUpdateFrame($frame)) {
                $this->crypto->confirmKeyUpdateSent($packetNumber);
                break;
            }
        }

        if ($level === self::LEVEL_APPLICATION && $ackPayload !== null) {
            $this->ackPending = false;
            $this->ackDeadline = null;
        }

        if ($ackEliciting) {
            if ($numberSpace === self::LEVEL_APPLICATION) {
                $this->congestion->onPacketSent($packetSize);
                $this->pacer->onPacketSent($packetSize);
            }

            $this->lossRecovery->recordSent($numberSpace, $packetNumber, $now, $packetSize, $retransmittable, $level);
        }

        return true;
    }

    private function sendFastApplicationFrame(DatagramFrame|StreamFrame $frame): bool
    {
        $ackPayload = $this->ackState->buildPayload(self::LEVEL_APPLICATION);
        $payload = FrameCodec::encodePrefixed($frame, $ackPayload ?? '');
        $retransmittable = $frame instanceof StreamFrame;
        $timestamp = $retransmittable ? $this->time() : null;

        if (!$this->canSendApplicationPacket(\strlen($payload) + 64, $timestamp)) {
            return false;
        }

        $packetNumber = $this->nextPacketNumber[self::LEVEL_APPLICATION];
        $keys = $this->crypto->localKeys(self::LEVEL_APPLICATION);
        $protected = $this->protectPacket(self::LEVEL_APPLICATION, $packetNumber, $payload, $keys);
        $packetSize = \strlen($protected);

        if ($this->exceedsAntiAmplificationLimit($packetSize)) {
            return false;
        }

        $this->nextPacketNumber[self::LEVEL_APPLICATION]++;
        $this->bytesSent += $packetSize;
        $this->packetsSent++;
        $this->outgoingDatagrams[] = $protected;

        if ($ackPayload !== null) {
            $this->ackPending = false;
            $this->ackDeadline = null;
        }

        $this->congestion->onPacketSent($packetSize);
        $this->pacer->onPacketSent($packetSize);
        $this->lossRecovery->recordSent(
            self::LEVEL_APPLICATION,
            $packetNumber,
            $timestamp,
            $packetSize,
            $retransmittable ? [$frame] : [],
            self::LEVEL_APPLICATION,
        );

        return true;
    }

    private function flushPendingPackets(?float $now = null): void
    {
        if ($this->flushingPending || $this->sendScheduler->isEmpty()) {
            return;
        }

        $this->flushingPending = true;

        try {
            while (($item = $this->sendScheduler->peek()) !== null) {
                if (!$this->sendPacket($item['level'], $item['frames'], $now)) {
                    break;
                }

                $this->sendScheduler->dequeue();
            }
        } finally {
            $this->flushingPending = false;
        }
    }

    /**
     * @param list<Frame> $frames
     */
    private function estimateFramesSize(array $frames): int
    {
        $size = 64;

        foreach ($frames as $frame) {
            $size += FrameCodec::encodedSize($frame);
        }

        return $size;
    }

    private function canSendApplicationPacket(int $bytes, ?float $now): bool
    {
        if (!$this->congestion->canSend($bytes)) {
            return false;
        }

        $rate = $this->pacingRate();

        if ($rate <= 0.0) {
            return true;
        }

        if ($now === null) {
            if ($this->pacer->canSendBurst($bytes)) {
                return true;
            }

            $now = $this->time();
        }

        return $this->pacer->canSend($now, $bytes, $rate);
    }

    private function pacingRate(): float
    {
        $smoothedRtt = $this->lossRecovery->smoothedRtt();

        if ($smoothedRtt <= 0.0) {
            return 0.0;
        }

        return 1.25 * (float) $this->congestion->window() / \max($smoothedRtt, self::GRANULARITY);
    }

    private function sendAckOnlyPacket(?float $now = null): void
    {
        $now ??= $this->time();
        $ackPayload = $this->ackState->buildPayload(self::LEVEL_APPLICATION);

        if ($ackPayload === null) {
            return;
        }

        $packetNumber = $this->nextPacketNumber[self::LEVEL_APPLICATION];
        $keys = $this->crypto->localKeys(self::LEVEL_APPLICATION);
        $protected = $this->protectPacket(self::LEVEL_APPLICATION, $packetNumber, $ackPayload, $keys);
        $packetSize = \strlen($protected);

        if ($this->exceedsAntiAmplificationLimit($packetSize)) {
            return;
        }

        $this->lossRecovery->recordSentPacketNumber(self::LEVEL_APPLICATION, $packetNumber);
        $this->nextPacketNumber[self::LEVEL_APPLICATION]++;
        $this->bytesSent += $packetSize;
        $this->packetsSent++;
        $this->outgoingDatagrams[] = $protected;
        $this->ackPending = false;
        $this->ackDeadline = null;
    }

    private function exceedsAntiAmplificationLimit(int $packetSize): bool
    {
        if ($this->role !== self::ROLE_SERVER || $this->addressValidated) {
            return false;
        }

        return $this->bytesSent + $packetSize > 3 * $this->bytesReceived;
    }

    private function protectPacket(int $level, int $packetNumber, string $payload, PacketKeys $keys): string
    {
        return PacketProtection::protect(
            $level,
            $packetNumber,
            $payload,
            $keys,
            $this->role === self::ROLE_CLIENT,
            $this->localConnectionId(),
            $this->peerConnectionId,
            $this->initialDestinationId,
            $this->initialToken,
            $this->crypto->applicationKeyPhase(),
        );
    }

    /**
     * @param array{version: int, destination: ConnectionId, source: ConnectionId} $headerInfo
     */
    private function initializeServerFromClientInitial(array $headerInfo): void
    {
        if ($this->crypto->hasServer()) {
            return;
        }

        $clientSource = $headerInfo['source'];
        $retryValidated = $this->retryTokens->isRetryValidated();
        $originalDestination = $retryValidated && $this->originalDestinationId !== null
            ? $this->originalDestinationId
            : $headerInfo['destination'];
        $this->originalDestinationId = $originalDestination;
        $this->peerConnectionId = $clientSource;
        $this->localTransportParameters = $this->crypto->initializeServer(
            $this->localConnectionId(),
            $originalDestination,
            $headerInfo['destination'],
            $retryValidated,
            $this->statelessResetSecret,
        );
        $this->pathState->setActiveConnectionIdLimit($this->localTransportParameters->activeConnectionIdLimit);
        $this->pathState->registerActivePeerConnection($clientSource, null);
        $this->peerConnectionRegistered = true;
    }

    /**
     * @return list<string>
     */
    private function handleRetryPacket(string $datagram): array
    {
        $packet = PacketCodec::decode($datagram);

        if (!$packet instanceof RetryPacket) {
            throw new QuicException('Invalid QUIC Retry packet');
        }

        if ($this->initialToken !== '') {
            throw new QuicException('Unexpected second QUIC Retry packet');
        }

        if (!RetryIntegrity::verify($this->originalDestinationId(), $packet)) {
            throw new QuicException('QUIC Retry integrity tag verification failed');
        }

        if ($packet->sourceConnectionId->isEmpty()) {
            throw new QuicException('QUIC Retry has empty source connection ID');
        }

        $this->retrySourceId = $packet->sourceConnectionId;
        $this->initialDestinationId = $packet->sourceConnectionId;
        $this->peerConnectionId = $packet->sourceConnectionId;
        $this->initialToken = $packet->retryToken;
        $this->nextPacketNumber[self::LEVEL_INITIAL] = 0;
        $this->ackState->reset(self::LEVEL_INITIAL);
        $this->crypto->prepareRetry($packet->sourceConnectionId, $this->queuePacket(...));

        return $this->flush();
    }

    /**
     * @param array{version: int, destination: ConnectionId, source: ConnectionId} $headerInfo
     */
    private function acceptServerInitialOrRetry(string $datagram, array $headerInfo): bool
    {
        if (!$this->retryTokens->requiresValidation()) {
            return true;
        }

        $token = LongHeaderParser::readInitialToken($datagram);

        if (!$this->retryTokens->hasIssuedToken() && $token === '') {
            $originalDestination = $headerInfo['destination'];
            $token = $this->retryTokens->issueToken($originalDestination, $this->localConnectionId);
            $retry = RetryIntegrity::sign(
                $originalDestination,
                $headerInfo['source'],
                $this->localConnectionId(),
                $token,
            );
            $wire = PacketCodec::encode($retry);

            if ($this->exceedsAntiAmplificationLimit(\strlen($wire))) {
                return false;
            }

            $this->bytesSent += \strlen($wire);
            $this->outgoingDatagrams[] = $wire;

            return false;
        }

        if ($token === '') {
            return false;
        }

        $originalDestination = $this->retryTokens->validateIncomingToken(
            $token,
            $headerInfo['destination'],
            $this->localConnectionId(),
        );

        if ($originalDestination === null) {
            return false;
        }

        $this->addressValidated = true;
        $this->originalDestinationId = $originalDestination;

        return true;
    }

    private function handleStatelessReset(string $datagram): bool
    {
        $token = $this->statelessResetToken();

        if ($token === null || !StatelessReset::matchesPacket($datagram, $token)) {
            return false;
        }

        if ($this->closed) {
            return true;
        }

        $this->closed = true;

        $this->listeners->notifyClose($this);

        return true;
    }

    private function initialDestinationId(): ConnectionId
    {
        if ($this->initialDestinationId === null) {
            throw new \LogicException('Initial destination connection ID is not set');
        }

        return $this->initialDestinationId;
    }

    private function queueKeyUpdate(bool $requestPeerUpdate): void
    {
        $this->crypto->queueKeyUpdate($requestPeerUpdate, $this->queuePacket(...));
    }

    private function peerMaxAckDelay(): float
    {
        $peerParameters = $this->peerTransportParameters();

        if ($peerParameters === null) {
            return 0.025;
        }

        return $peerParameters->maxAckDelay / 1000.0;
    }

    private function initializeSendLimits(): void
    {
        $parameters = $this->peerTransportParameters();

        if ($parameters === null) {
            throw new QuicException('Peer transport parameters are not available');
        }

        $this->streamState->initializeSendLimits($parameters);
    }

    private function initializeReceiveLimits(): void
    {
        $parameters = $this->localTransportParameters();

        if ($parameters === null) {
            throw new QuicException('Local transport parameters are not available');
        }

        $this->streamState->initializeReceiveLimits($parameters);
    }

    private function originalDestinationId(): ConnectionId
    {
        if ($this->originalDestinationId === null) {
            throw new \LogicException('Original destination connection ID is not set');
        }

        return $this->originalDestinationId;
    }

    private function applicationDataLevel(): int
    {
        if ($this->handshakeComplete) {
            $this->assertConnected();

            return self::LEVEL_APPLICATION;
        }

        if ($this->closed) {
            throw new QuicException('QUIC connection is closed');
        }

        if ($this->canSendEarlyData()) {
            return self::LEVEL_EARLY;
        }

        throw new QuicException('QUIC handshake is not complete');
    }

    private function canSendEarlyData(): bool
    {
        return $this->earlyData->canSend(
            $this->closed,
            $this->started,
            $this->handshakeComplete,
            $this->crypto->tlsClient(),
        );
    }

    private function dropEarlyPendingPackets(): void
    {
        $this->sendScheduler->dropLevel(self::LEVEL_EARLY);
    }

    private function retransmissionLevel(int $level): ?int
    {
        if ($level !== self::LEVEL_EARLY) {
            return $level;
        }

        if ($this->earlyData->isRejected()) {
            return null;
        }

        if ($this->crypto->applicationSecrets() !== null) {
            return self::LEVEL_APPLICATION;
        }

        return self::LEVEL_EARLY;
    }

    private static function packetNumberSpace(int $level): int
    {
        // RFC 9000 Section 12.3: 0-RTT and 1-RTT share the Application Data
        // packet number space.
        return $level === self::LEVEL_EARLY ? self::LEVEL_APPLICATION : $level;
    }

    private function flushEarlyFallback(): void
    {
        foreach ($this->earlyData->takeFallbackFrames() as $frame) {
            $this->lossRecovery->recordRetransmission();
            $this->queuePacket(self::LEVEL_APPLICATION, [$frame]);
        }
    }

    public function metrics(): QuicMetrics
    {
        return new QuicMetrics(
            role: $this->role,
            connected: $this->handshakeComplete,
            closed: $this->closed,
            earlyDataAccepted: $this->isEarlyDataAccepted(),
            pathValidated: $this->pathState->isPathValidated(),
            smoothedRttMs: $this->lossRecovery->smoothedRtt() * 1000.0,
            latestRttMs: $this->lossRecovery->latestRtt() * 1000.0,
            minRttMs: $this->lossRecovery->minRtt() * 1000.0,
            congestionWindow: $this->congestion->window(),
            bytesInFlight: $this->congestion->bytesInFlight(),
            slowStartThreshold: $this->congestion->slowStartThreshold(),
            packetsSent: $this->packetsSent,
            packetsReceived: $this->packetsReceived,
            packetsLost: $this->lossRecovery->packetsLost(),
            retransmissions: $this->lossRecovery->retransmissions(),
            bytesSent: $this->bytesSent,
            bytesReceived: $this->bytesReceived,
            pendingSendFrames: $this->sendScheduler->count(),
        );
    }

    private function transportErrorCode(\Throwable $exception, int $default): int
    {
        if ($exception instanceof QuicException) {
            return $exception->transportErrorCode() ?? $default;
        }

        return $default;
    }

    private function assertConnected(): void
    {
        if (!$this->handshakeComplete) {
            throw new QuicException('QUIC handshake is not complete');
        }

        if ($this->closed) {
            throw new QuicException('QUIC connection is closed');
        }
    }
}
