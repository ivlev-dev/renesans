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
    private const int PACKET_THRESHOLD = 3;
    private const float TIME_THRESHOLD = 1.125;
    private const float GRANULARITY = 0.001;
    private const float ACK_DELAY = 0.025;
    private const int DEFAULT_RETRY_TOKEN_TTL = 60;
    private const int DEFAULT_STREAM_URGENCY = 3;
    private const int MAX_STREAM_URGENCY = 7;
    private const int TRANSPORT_ERROR_PROTOCOL_VIOLATION = 0x0A;
    private const int MAX_PENDING_APPLICATION_FRAMES = 256;
    private const int MAX_PENDING_APPLICATION_FRAME_BYTES = 1_048_576;

    private ?ConnectionId $localConnectionId = null;

    private ?ConnectionId $peerConnectionId = null;

    private ?ConnectionId $originalDestinationId = null;

    private ?ConnectionId $initialDestinationId = null;

    private ?ConnectionId $retrySourceId = null;

    private string $initialToken = '';

    private string $clientHelloData = '';

    private ?InitialSecrets $initialSecrets = null;

    private ?PacketKeys $initialClientKeys = null;

    private ?PacketKeys $initialServerKeys = null;

    private ?Tls13Client $tlsClient = null;

    private ?Tls13Server $tlsServer = null;

    private ?ClientResumptionTicket $resumptionTicket = null;

    private ?ServerTicketStore $ticketStore = null;

    private bool $earlyDataRejected = false;

    private bool $earlyDecisionHandled = false;

    /** @var list<Frame> */
    private array $earlyFrames = [];

    /** @var list<Frame> */
    private array $earlyFallbackFrames = [];

    private int $earlyDataBytesSent = 0;

    private int $earlyDataBytesReceived = 0;

    private OpenSSLAsymmetricKey|string|null $serverPrivateKey = null;

    private ?string $serverCertificate = null;

    private ?CertificateValidator $clientCertificateValidator = null;

    private int $serverSignatureScheme = CertificateVerify::ECDSA_SECP256R1_SHA256;

    private string $alpn = 'h3';

    private ?TransportParameters $configuredTransportParameters = null;

    private ?TransportParameters $localTransportParameters = null;

    private bool $started = false;

    private bool $handshakeComplete = false;

    private bool $handshakeConfirmed = false;

    private bool $closed = false;

    private bool $requireRetry = false;

    private string $retrySecret = '';

    private bool $retrySecretInitialized = false;

    private string $retryPeerAddress = '';

    private int $retryTokenTtl = self::DEFAULT_RETRY_TOKEN_TTL;

    private ?string $statelessResetSecret = null;

    /** @var \Closure(): int */
    private ?\Closure $clock = null;

    private ?string $issuedRetryToken = null;

    private ?ConnectionId $retryOriginalDestinationId = null;

    private bool $retryValidated = false;

    private bool $addressValidated = false;

    /** @var list<Frame> Frames received before the handshake is authenticated. */
    private array $pendingApplicationFrames = [];

    private int $pendingApplicationFrameBytes = 0;

    private int $bytesReceived = 0;

    private int $bytesSent = 0;

    private int $packetsSent = 0;

    private int $packetsReceived = 0;

    private int $packetsLost = 0;

    private int $retransmissions = 0;

    private bool $serverTransportParametersValidated = false;

    private bool $applicationKeyPhase = false;

    private readonly CongestionController $congestion;

    private readonly Pacer $pacer;

    /** @var array<int, array{urgency: int, incremental: bool}> Stream ID => RFC 9218 priority. */
    private array $streamPriorities = [];

    /** @var list<array{level: int, frames: list<Frame>, sequence: int}> */
    private array $pendingSendFrames = [];

    private int $nextPendingSendSequence = 0;

    private bool $pendingSendQueueDirty = false;

    private bool $flushingPending = false;

    private bool $ackPending = false;

    private ?float $ackDeadline = null;

    private int $ackSampleCounter = 0;

    private ?float $untimedPacketSince = null;

    private float $smoothedRtt = 0.0;

    private float $rttVariance = 0.0;

    private float $minRtt = 0.0;

    private float $latestRtt = 0.0;

    private bool $rttInitialized = false;

    private int $nextLocalConnectionIdSequence = 0;

    /** @var array<int, ConnectionId> */
    private array $localConnectionIds = [];

    /** @var array<int, array{cid: ConnectionId, token: string}> */
    private array $peerConnectionIds = [];

    private int $activePeerConnectionSequence = 0;

    private ?string $pendingPathChallenge = null;

    private bool $pathValidated = false;

    /** @var list<string> */
    private array $outgoingDatagrams = [];

    /** @var array<int, string|null> */
    private array $ackPayloadCache = [];

    /** @var array<int, int> */
    private array $nextPacketNumber = [
        self::LEVEL_INITIAL => 0,
        self::LEVEL_HANDSHAKE => 0,
        self::LEVEL_APPLICATION => 0,
        self::LEVEL_EARLY => 0,
    ];

    /** @var array<int, array<int, true>> */
    private array $receivedPacketNumbers = [
        self::LEVEL_INITIAL => [],
        self::LEVEL_HANDSHAKE => [],
        self::LEVEL_APPLICATION => [],
        self::LEVEL_EARLY => [],
    ];

    /** @var array<int, int> */
    private array $largestReceived = [
        self::LEVEL_INITIAL => -1,
        self::LEVEL_HANDSHAKE => -1,
        self::LEVEL_APPLICATION => -1,
        self::LEVEL_EARLY => -1,
    ];

    /** @var array<int, int> */
    private array $sendCryptoOffsets = [
        self::LEVEL_INITIAL => 0,
        self::LEVEL_HANDSHAKE => 0,
        self::LEVEL_APPLICATION => 0,
        self::LEVEL_EARLY => 0,
    ];

    /** @var array<int, array{buffer: string, pending: array<int, string>}> */
    private array $receiveCrypto = [];

    /** @var array<int, array{data: string, pending: array<int, string>, fin: bool}> */
    private array $receiveStreams = [];

    /** @var array<int, int> */
    private array $sendStreamOffsets = [];

    private bool $sendLimitsInitialized = false;

    private ?int $peerMaxData = null;

    /** @var array<int, int> */
    private array $peerStreamMaxData = [];

    private ?int $peerMaxStreamsBidi = null;

    private ?int $peerMaxStreamsUni = null;

    private int $sendTotalStreamBytes = 0;

    private bool $receiveLimitsInitialized = false;

    private int $localMaxData = 0;

    private int $localTotalReceived = 0;

    /** @var array<int, int> */
    private array $localStreamReceiveMax = [];

    private ?int $pendingMaxData = null;

    /** @var array<int, int> */
    private array $pendingMaxStreamData = [];

    /** @var array<int, int> */
    private array $resetStreams = [];

    /** @var array<int, int|null> */
    private array $resetReliableSizes = [];

    /** @var array<int, int> */
    private array $sendStoppedStreams = [];

    /** @var list<callable(int, int, int|null): void> */
    private array $streamResetCallbacks = [];

    /** @var list<callable(int, int): void> */
    private array $stopSendingCallbacks = [];

    /** @var array<int, array<int, array{sentAt: float|null, size: int, frames: list<Frame>, level: int}>> */
    private array $sentPackets = [];

    /** @var array<int, int> */
    private array $ptoCount = [
        self::LEVEL_INITIAL => 0,
        self::LEVEL_HANDSHAKE => 0,
        self::LEVEL_APPLICATION => 0,
        self::LEVEL_EARLY => 0,
    ];

    private int $nextBidirectionalStreamIndex = 0;

    private int $nextUnidirectionalStreamIndex = 0;

    /** @var list<callable(QuicConnection): void> */
    private array $connectedCallbacks = [];

    /** @var list<callable(int, string, bool): void> */
    private array $streamCallbacks = [];

    /** @var list<callable(QuicConnection): void> */
    private array $closeCallbacks = [];

    /** @var list<callable(string): void> */
    private array $datagramCallbacks = [];

    private function __construct(private readonly string $role)
    {
        $this->congestion = new CongestionController();
        $this->pacer = new Pacer(10.0 * $this->congestion->maxDatagramSize());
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
    ): self {
        if ($alpn === '') {
            throw new \InvalidArgumentException('ALPN must not be empty');
        }

        $connection = new self(self::ROLE_CLIENT);
        $connection->alpn = $alpn;
        $connection->resumptionTicket = $resumptionTicket;
        $connectionIds = \random_bytes(16);
        $connection->localConnectionId = new ConnectionId(\substr($connectionIds, 0, 8));
        $connection->localConnectionIds[0] = $connection->localConnectionId;
        $connection->originalDestinationId = new ConnectionId(\substr($connectionIds, 8, 8));
        $connection->initialDestinationId = $connection->originalDestinationId;
        $connection->initialSecrets = InitialSecrets::derive($connection->originalDestinationId);
        $parameters ??= TransportParameters::defaults($connection->localConnectionId);

        if ($parameters->initialSourceConnectionId === null) {
            $parameters->initialSourceConnectionId = $connection->localConnectionId;
        }

        $connection->localTransportParameters = $parameters;
        $connection->tlsClient = new Tls13Client(
            $alpn,
            $parameters->encode(),
            $certificateValidator,
            $serverName,
            $clientPrivateKey,
            $clientCertificatePem,
            $clientSignatureScheme,
            $resumptionTicket,
        );

        return $connection;
    }

    /**
     * @param OpenSSLAsymmetricKey|string $privateKey
     */
    public static function server(
        string $certificate,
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

        if ($certificate === '') {
            throw new \InvalidArgumentException('Server certificate must not be empty');
        }

        if ($retryTokenTtl < 0) {
            throw new \InvalidArgumentException('Retry token TTL must not be negative');
        }

        $connection = new self(self::ROLE_SERVER);
        $connection->alpn = $alpn;
        $connection->localConnectionId = $localConnectionId ?? new ConnectionId(\random_bytes(8));
        $connection->localConnectionIds[0] = $connection->localConnectionId;
        $connection->serverPrivateKey = $privateKey;
        $connection->serverCertificate = $certificate;
        $connection->serverSignatureScheme = $signatureScheme;
        $connection->configuredTransportParameters = $parameters;
        $connection->requireRetry = $requireRetry;
        if ($retrySecret !== null) {
            $connection->retrySecret = $retrySecret;
            $connection->retrySecretInitialized = true;
        }
        $connection->retryPeerAddress = $retryPeerAddress ?? '';
        $connection->retryTokenTtl = $retryTokenTtl;
        $connection->statelessResetSecret = $statelessResetSecret;
        $connection->clientCertificateValidator = $clientCertificateValidator;
        $connection->ticketStore = $ticketStore;
        // Servers always start unvalidated; the address becomes validated when
        // a valid Retry token is presented or a Handshake packet is decrypted.

        if ($clock !== null) {
            $connection->clock = $clock;
        }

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
        $tlsClient = $this->tlsClient;

        if ($tlsClient === null) {
            throw new QuicException('TLS client is not initialized');
        }

        $this->handleTlsOutput($tlsClient->start());

        return $this->flush();
    }

    /**
     * @return list<string>
     */
    public function flush(?float $now = null): array
    {
        if ($this->pendingSendFrames !== []) {
            $this->flushPendingPackets($now);
        }

        if ($this->ackPending && $now !== null && $this->ackDeadline !== null
            && $now >= $this->ackDeadline && !$this->closed && $this->applicationSecrets() !== null) {
            $this->sendAckOnlyPacket($now);
        }

        $datagrams = $this->outgoingDatagrams;
        $this->outgoingDatagrams = [];

        return $datagrams;
    }

    /**
     * @return list<string>
     */
    public function receiveDatagram(string $datagram, ?float $now = null): array
    {
        if ($this->closed || $datagram === '') {
            return [];
        }

        $this->bytesReceived += \strlen($datagram);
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
                if ($this->role === self::ROLE_SERVER && $this->tlsServer === null) {
                    $headerInfo = self::parseLongHeaderIds($datagram);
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
                    $headerInfo = self::parseLongHeaderIds($datagram);

                    if (!$this->acceptServerInitialOrRetry($datagram, $headerInfo)) {
                        return $this->flush();
                    }

                    $this->initializeServerFromClientInitial($headerInfo);
                    $keys = $this->initialClientKeys();
                } else {
                    $keys = $this->initialServerKeys();
                }

                $level = self::LEVEL_INITIAL;
            } elseif ($type === LongPacketType::ZeroRtt) {
                if ($this->role !== self::ROLE_SERVER) {
                    throw new QuicException('Server 0-RTT packet received by client');
                }

                $tlsServer = $this->tlsServer;
                $earlyKeys = $tlsServer?->earlyKeys();

                if ($tlsServer === null || !$tlsServer->isEarlyDataAccepted() || $earlyKeys === null) {
                    // Rejected or unsupported 0-RTT is discarded; the client retransmits in 1-RTT.
                    return $this->flush();
                }

                $keys = $earlyKeys;
                $level = self::LEVEL_EARLY;
            } elseif ($type === LongPacketType::Handshake) {
                $keys = $this->peerHandshakeKeys();
                $level = self::LEVEL_HANDSHAKE;
            } else {
                throw new QuicException('Unsupported QUIC long packet type');
            }

            $packet = PacketCipher::openRaw(
                $datagram,
                $keys,
                0,
                $this->peerConnectionId === null,
            );

            if ($level === self::LEVEL_HANDSHAKE && $this->role === self::ROLE_SERVER) {
                $this->addressValidated = true;
            }

            if ($packet['sourceConnectionId'] !== null) {
                $this->peerConnectionId ??= $packet['sourceConnectionId'];
            }
        } else {
            $keys = $this->role === self::ROLE_CLIENT
                ? $this->applicationSecrets()?->serverKeys
                : $this->applicationSecrets()?->clientKeys;

            if ($keys === null) {
                throw new QuicException('QUIC 1-RTT keys are not available');
            }

            try {
                $packet = PacketCipher::openRaw($datagram, $keys, $this->localConnectionId()->length());
            } catch (QuicException $exception) {
                if ($this->handleStatelessReset($datagram)) {
                    return $this->flush();
                }

                throw $exception;
            }
            $level = self::LEVEL_APPLICATION;
        }

        $numberSpace = self::packetNumberSpace($level);
        $packetNumber = $packet['packetNumber'];

        if (isset($this->receivedPacketNumbers[$numberSpace][$packetNumber])) {
            return $this->flush();
        }

        $this->receivedPacketNumbers[$numberSpace][$packetNumber] = true;
        $this->packetsReceived++;
        unset($this->ackPayloadCache[$level]);

        if ($packetNumber > $this->largestReceived[$numberSpace]) {
            $this->largestReceived[$numberSpace] = $packetNumber;
        }

        $payload = $packet['payload'];

        $frames = FrameCodec::decodeAll($payload);

        foreach ($frames as $frame) {
            $violation = $this->frameLevelViolation($level, $frame);

            if ($violation !== null) {
                $this->abortWithError($level, self::TRANSPORT_ERROR_PROTOCOL_VIOLATION, $violation);

                return $this->flush($now);
            }
        }

        if (($level === self::LEVEL_APPLICATION
                || ($level === self::LEVEL_EARLY && $this->handshakeComplete))
            && self::framesAreAckEliciting($frames)) {
            $this->ackPending = true;

            if ($this->ackDeadline === null && $now !== null) {
                $this->ackDeadline = $now + self::ACK_DELAY;
            }
        }

        foreach ($frames as $frame) {
            if ($this->closed) {
                break;
            }

            $this->handleFrame($level, $frame, $now);
        }

        if ($this->pendingSendFrames === [] && !$this->ackPending) {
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
        if ($this->handshakeComplete) {
            $callback($this);

            return $this;
        }

        $this->connectedCallbacks[] = $callback;

        return $this;
    }

    /**
     * @param callable(int, string, bool): void $callback
     */
    public function onStreamData(callable $callback): self
    {
        $this->streamCallbacks[] = $callback;

        return $this;
    }

    /**
     * @param callable(string): void $callback
     */
    public function onDatagram(callable $callback): self
    {
        $this->datagramCallbacks[] = $callback;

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
            $this->reserveEarlyDataBytes(\strlen($data));
        }

        $frame = new DatagramFrame($data, true);

        if ($level === self::LEVEL_EARLY) {
            $this->earlyFrames[] = $frame;
        }

        $this->queuePacket($level, [$frame]);
    }

    /**
     * @param callable(QuicConnection): void $callback
     */
    public function onClose(callable $callback): self
    {
        $this->closeCallbacks[] = $callback;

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
        if ($this->role === self::ROLE_CLIENT) {
            return $this->tlsClient?->peerTransportParameters()
                ?? $this->resumptionTicket?->serverTransportParameters;
        }

        return $this->tlsServer?->peerTransportParameters();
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

        return $this->peerTransportParameters()?->statelessResetToken;
    }

    public function resumptionTicket(): ?ClientResumptionTicket
    {
        return $this->tlsClient?->resumptionTicket();
    }

    public function isEarlyDataAccepted(): bool
    {
        if ($this->role === self::ROLE_CLIENT) {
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

    public function openBidirectionalStream(): int
    {
        $this->applicationDataLevel();
        $this->initializeSendLimits();

        if ($this->peerMaxStreamsBidi !== null && $this->nextBidirectionalStreamIndex >= $this->peerMaxStreamsBidi) {
            throw new QuicException('Peer bidirectional stream limit exceeded');
        }

        $base = $this->role === self::ROLE_CLIENT ? 0 : 1;

        return $base + 4 * $this->nextBidirectionalStreamIndex++;
    }

    public function openUnidirectionalStream(): int
    {
        $this->applicationDataLevel();
        $this->initializeSendLimits();

        if ($this->peerMaxStreamsUni !== null && $this->nextUnidirectionalStreamIndex >= $this->peerMaxStreamsUni) {
            throw new QuicException('Peer unidirectional stream limit exceeded');
        }

        $base = $this->role === self::ROLE_CLIENT ? 2 : 3;

        return $base + 4 * $this->nextUnidirectionalStreamIndex++;
    }

    public function writeStream(int $streamId, string $data, bool $fin = false): void
    {
        $level = $this->applicationDataLevel();
        $this->initializeSendLimits();

        if (isset($this->resetStreams[$streamId])) {
            throw new QuicException('Cannot write to a reset QUIC stream');
        }

        if (isset($this->sendStoppedStreams[$streamId])) {
            throw new QuicException('QUIC stream was stopped by peer');
        }

        if (($streamId & 0x03) === 0x02 && $this->role !== self::ROLE_CLIENT) {
            throw new QuicException('Server cannot send data on a client-initiated unidirectional stream');
        }

        if (($streamId & 0x03) === 0x03 && $this->role !== self::ROLE_SERVER) {
            throw new QuicException('Client cannot send data on a server-initiated unidirectional stream');
        }

        $offset = $this->sendStreamOffsets[$streamId] ?? 0;

        if ($data === '') {
            if ($fin) {
                $frame = new StreamFrame($streamId, $offset, '', true, true);

                if ($level === self::LEVEL_EARLY) {
                    $this->earlyFrames[] = $frame;
                }

                $this->queuePacket($level, [$frame]);
            }

            return;
        }

        $length = \strlen($data);
        $position = 0;
        $streamLimit = $this->streamSendLimit($streamId);

        while ($position < $length) {
            $chunk = \substr($data, $position, 1000);
            $chunkLength = \strlen($chunk);

            if ($offset + $chunkLength > $streamLimit) {
                throw new QuicException('Stream send flow control limit exceeded');
            }

            if ($this->peerMaxData !== null && $this->sendTotalStreamBytes + $chunkLength > $this->peerMaxData) {
                throw new QuicException('Connection send flow control limit exceeded');
            }

            if ($level === self::LEVEL_EARLY) {
                $this->reserveEarlyDataBytes($chunkLength);
            }

            $position += $chunkLength;
            $this->sendTotalStreamBytes += $chunkLength;
            $isLast = $position >= $length;
            $frame = new StreamFrame($streamId, $offset, $chunk, $isLast && $fin, true);

            if ($level === self::LEVEL_EARLY) {
                $this->earlyFrames[] = $frame;
            }

            $this->queuePacket($level, [$frame]);
            $offset += $chunkLength;
        }

        $this->sendStreamOffsets[$streamId] = $offset;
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
        if ($streamId < 0) {
            throw new QuicException('QUIC stream ID must not be negative');
        }

        if ($urgency < 0 || $urgency > self::MAX_STREAM_URGENCY) {
            throw new QuicException('QUIC stream urgency must be between 0 and 7');
        }

        $this->streamPriorities[$streamId] = [
            'urgency' => $urgency,
            'incremental' => $incremental,
        ];
        $this->pendingSendQueueDirty = true;
    }

    /**
     * @return array{urgency: int, incremental: bool}
     */
    public function streamPriority(int $streamId): array
    {
        if ($streamId < 0) {
            throw new QuicException('QUIC stream ID must not be negative');
        }

        return $this->streamPriorities[$streamId] ?? [
            'urgency' => self::DEFAULT_STREAM_URGENCY,
            'incremental' => false,
        ];
    }

    /**
     * Number of packet-sized entries waiting in the send scheduler queue.
     */
    public function pendingSendFrameCount(): int
    {
        return \count($this->pendingSendFrames);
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
        $this->ensurePendingSendQueueOrdered();
        $order = [];

        foreach ($this->pendingSendFrames as $item) {
            foreach ($item['frames'] as $frame) {
                if ($frame instanceof StreamFrame) {
                    $order[] = $frame->streamId;
                    break;
                }
            }
        }

        return $order;
    }

    public function receivedStreamData(int $streamId): string
    {
        return $this->receiveStreams[$streamId]['data'] ?? '';
    }

    public function isStreamFinished(int $streamId): bool
    {
        return $this->receiveStreams[$streamId]['fin'] ?? false;
    }

    public function isStreamReset(int $streamId): bool
    {
        return isset($this->resetStreams[$streamId]);
    }

    public function resetErrorCode(int $streamId): ?int
    {
        return $this->resetStreams[$streamId] ?? null;
    }

    public function resetReliableSize(int $streamId): ?int
    {
        return $this->resetReliableSizes[$streamId] ?? null;
    }

    public function stopSendingErrorCode(int $streamId): ?int
    {
        return $this->sendStoppedStreams[$streamId] ?? null;
    }

    /**
     * @param callable(int, int, int|null): void $callback Receives stream ID, error code and reliable size for RESET_STREAM_AT.
     */
    public function onStreamReset(callable $callback): self
    {
        $this->streamResetCallbacks[] = $callback;

        foreach ($this->resetStreams as $streamId => $errorCode) {
            $callback($streamId, $errorCode, $this->resetReliableSizes[$streamId] ?? null);
        }

        return $this;
    }

    /**
     * @param callable(int, int): void $callback Receives stream ID and error code from STOP_SENDING.
     */
    public function onStopSending(callable $callback): self
    {
        $this->stopSendingCallbacks[] = $callback;

        foreach ($this->sendStoppedStreams as $streamId => $errorCode) {
            $callback($streamId, $errorCode);
        }

        return $this;
    }

    public function resetStream(int $streamId, int $errorCode = 0): void
    {
        $this->assertConnected();
        $finalSize = $this->sendStreamOffsets[$streamId] ?? 0;
        $this->resetStreams[$streamId] = $errorCode;
        $this->resetReliableSizes[$streamId] = null;
        $this->queuePacket(self::LEVEL_APPLICATION, [new ResetStreamFrame($streamId, $errorCode, $finalSize)]);
    }

    public function resetStreamAt(int $streamId, int $errorCode, int $reliableSize): void
    {
        $this->assertConnected();
        $finalSize = $this->sendStreamOffsets[$streamId] ?? 0;
        $reliableSize = \max(0, \min($reliableSize, $finalSize));
        $this->resetStreams[$streamId] = $errorCode;
        $this->resetReliableSizes[$streamId] = $reliableSize;
        $this->queuePacket(self::LEVEL_APPLICATION, [
            new ResetStreamAtFrame($streamId, $errorCode, $finalSize, $reliableSize),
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
        $sequence = ++$this->nextLocalConnectionIdSequence;
        $connectionId = new ConnectionId(\random_bytes(8));
        $this->localConnectionIds[$sequence] = $connectionId;
        $this->queuePacket(self::LEVEL_APPLICATION, [
            new NewConnectionIdFrame($sequence, 0, $connectionId, \random_bytes(16)),
        ]);

        return $sequence;
    }

    /**
     * @return list<string>
     */
    public function rotatePeerConnectionId(): array
    {
        $this->assertConnected();
        $candidates = [];

        foreach ($this->peerConnectionIds as $sequence => $entry) {
            if ($sequence !== $this->activePeerConnectionSequence) {
                $candidates[$sequence] = $entry;
            }
        }

        if ($candidates === []) {
            throw new QuicException('No alternate peer connection ID is available');
        }

        \ksort($candidates);
        $newSequence = (int) \array_key_first($candidates);
        $newEntry = $candidates[$newSequence];
        $oldSequence = $this->activePeerConnectionSequence;
        $this->peerConnectionId = $newEntry['cid'];
        $this->activePeerConnectionSequence = $newSequence;
        unset($this->peerConnectionIds[$newSequence]);
        $this->queuePacket(self::LEVEL_APPLICATION, [new RetireConnectionIdFrame($oldSequence)]);

        return $this->flush();
    }

    /**
     * @return list<string>
     */
    public function initiatePathChallenge(?string $data = null): array
    {
        $this->assertConnected();
        $challenge = $data ?? \random_bytes(8);

        if (\strlen($challenge) !== 8) {
            throw new \InvalidArgumentException('PATH_CHALLENGE data must be 8 bytes');
        }

        $this->pendingPathChallenge = $challenge;
        $this->pathValidated = false;
        $this->queuePacket(self::LEVEL_APPLICATION, [new PathChallengeFrame($challenge)]);

        return $this->flush();
    }

    public function isPathValidated(): bool
    {
        return $this->pathValidated;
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
        foreach ($this->localConnectionIds as $connectionId) {
            if ($connectionId->bytes === $bytes) {
                return true;
            }
        }

        return false;
    }

    /**
     * Sends a TLS 1.3 KeyUpdate in 1-RTT CRYPTO stream and rotates this endpoint's send keys.
     *
     * @return list<string>
     */
    public function sendKeyUpdate(bool $requestPeerUpdate = false): array
    {
        $this->assertConnected();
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

        if ($this->role !== self::ROLE_SERVER) {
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
        $this->queuePacket(self::LEVEL_APPLICATION, [new CryptoFrame($offset, $bytes)]);

        return $this->flush();
    }

    public function nextTimeout(?float $now = null): ?float
    {
        $now ??= \microtime(true);

        if ($this->ackPending && $this->ackDeadline === null) {
            $this->ackDeadline = $now + self::ACK_DELAY;
        }

        $earliest = null;

        $hasUntimed = false;

        foreach ($this->sentPackets as $level => $packets) {
            if ($packets === []) {
                continue;
            }

            $timeout = $this->ptoTimeout($level);

            foreach ($packets as $packet) {
                if ($packet['sentAt'] === null) {
                    $hasUntimed = true;

                    continue;
                }

                $deadline = $packet['sentAt'] + $timeout;

                if ($earliest === null || $deadline < $earliest) {
                    $earliest = $deadline;
                }
            }
        }

        if ($hasUntimed) {
            $this->untimedPacketSince ??= $now;
            $deadline = $this->untimedPacketSince + self::ACK_DELAY;

            if ($earliest === null || $deadline < $earliest) {
                $earliest = $deadline;
            }
        } else {
            $this->untimedPacketSince = null;
        }

        if ($this->pendingSendFrames !== []) {
            $this->ensurePendingSendQueueOrdered();
            $head = $this->pendingSendFrames[0];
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
        $now ??= \microtime(true);
        $due = [];
        $congestionLoss = false;

        foreach ($this->sentPackets as $level => $packets) {
            if ($packets === []) {
                continue;
            }

            $timeout = $this->ptoTimeout($level);

            foreach ($packets as $packetNumber => $packet) {
                $sentAt = $packet['sentAt'];

                if ($sentAt !== null && $sentAt + $timeout > $now) {
                    continue;
                }

                $this->packetsLost++;

                if ($level === self::LEVEL_APPLICATION) {
                    $this->congestion->onPacketsLost($packet['size']);
                    $congestionLoss = true;
                }

                if ($packet['frames'] !== []) {
                    $retransmitLevel = $this->retransmissionLevel($packet['level']);

                    if ($retransmitLevel !== null) {
                        $due[] = [$retransmitLevel, $packet['frames']];
                    }
                }

                unset($this->sentPackets[$level][$packetNumber]);
            }
        }

        if ($congestionLoss) {
            $this->congestion->onCongestionEvent();
        }

        $this->untimedPacketSince = null;

        foreach ($due as [$level, $frames]) {
            $this->retransmissions++;
            $this->ptoCount[self::packetNumberSpace($level)]++;
            $this->queuePacket($level, $frames);
        }

        if ($this->pendingSendFrames !== []) {
            $this->flushPendingPackets($now);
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
        return $this->onTimeout(\microtime(true) + 1_000_000_000.0);
    }

    /**
     * @return list<string>
     */
    public function close(int $errorCode = 0, string $reason = ''): array
    {
        if ($this->closed) {
            return [];
        }

        if ($this->handshakeComplete && $this->applicationSecrets() !== null) {
            $this->queuePacket(self::LEVEL_APPLICATION, [
                new ConnectionCloseFrame($errorCode, 0, $reason, false),
            ]);
        }

        $this->closed = true;

        foreach ($this->closeCallbacks as $callback) {
            $callback($this);
        }

        return $this->flush();
    }

    private function frameLevelViolation(int $level, Frame $frame): ?string
    {
        $allowed = match ($level) {
            self::LEVEL_INITIAL, self::LEVEL_HANDSHAKE => $frame instanceof PaddingFrame
                || $frame instanceof PingFrame
                || $frame instanceof AckFrame
                || $frame instanceof CryptoFrame
                || ($frame instanceof ConnectionCloseFrame && !$frame->application),
            self::LEVEL_EARLY => $frame instanceof PaddingFrame
                || $frame instanceof PingFrame
                || $frame instanceof ConnectionCloseFrame
                || $frame instanceof StreamFrame
                || $frame instanceof DatagramFrame
                || $frame instanceof ResetStreamFrame
                || $frame instanceof ResetStreamAtFrame
                || $frame instanceof StopSendingFrame
                || $frame instanceof MaxDataFrame
                || $frame instanceof MaxStreamDataFrame
                || $frame instanceof MaxStreamsFrame
                || $frame instanceof DataBlockedFrame
                || $frame instanceof StreamDataBlockedFrame
                || $frame instanceof StreamsBlockedFrame,
            self::LEVEL_APPLICATION => true,
            default => false,
        };

        if (!$allowed) {
            return 'Frame ' . $frame::class . ' is not allowed at encryption level ' . $level;
        }

        if ($level === self::LEVEL_EARLY && !$this->isEarlyDataAuthenticated()) {
            return '0-RTT frame received without an authenticated early-data ticket';
        }

        if ($frame instanceof HandshakeDoneFrame && $this->role !== self::ROLE_CLIENT) {
            return 'HANDSHAKE_DONE received by server';
        }

        if ($frame instanceof NewTokenFrame && $this->role === self::ROLE_SERVER) {
            return 'NEW_TOKEN received by server';
        }

        return null;
    }

    private function isEarlyDataAuthenticated(): bool
    {
        return $this->role === self::ROLE_SERVER
            && $this->tlsServer !== null
            && $this->tlsServer->isEarlyDataAccepted()
            && $this->tlsServer->earlyKeys() !== null;
    }

    private function abortWithError(int $level, int $errorCode, string $reason): void
    {
        if ($this->closed) {
            return;
        }

        $frame = new ConnectionCloseFrame($errorCode, 0, $reason, false);

        try {
            if ($level === self::LEVEL_INITIAL || $level === self::LEVEL_HANDSHAKE) {
                $this->queuePacket($level, [$frame]);
            } elseif ($this->handshakeComplete && $this->applicationSecrets() !== null) {
                $this->queuePacket(self::LEVEL_APPLICATION, [$frame]);
            }
        } catch (QuicException) {
        }

        $this->closed = true;

        foreach ($this->closeCallbacks as $callback) {
            $callback($this);
        }
    }

    private function requiresApplicationAuthentication(Frame $frame): bool
    {
        return $frame instanceof StreamFrame
            || $frame instanceof DatagramFrame
            || $frame instanceof ResetStreamFrame
            || $frame instanceof ResetStreamAtFrame
            || $frame instanceof StopSendingFrame
            || $frame instanceof HandshakeDoneFrame;
    }

    private function bufferApplicationFrame(Frame $frame): void
    {
        $bytes = match (true) {
            $frame instanceof StreamFrame => \strlen($frame->data),
            $frame instanceof DatagramFrame => \strlen($frame->data),
            default => 0,
        };

        if (\count($this->pendingApplicationFrames) >= self::MAX_PENDING_APPLICATION_FRAMES
            || $this->pendingApplicationFrameBytes + $bytes > self::MAX_PENDING_APPLICATION_FRAME_BYTES) {
            $this->abortWithError(
                self::LEVEL_APPLICATION,
                self::TRANSPORT_ERROR_PROTOCOL_VIOLATION,
                'Too many application frames before handshake completion',
            );

            return;
        }

        $this->pendingApplicationFrames[] = $frame;
        $this->pendingApplicationFrameBytes += $bytes;
    }

    private function flushPendingApplicationFrames(): void
    {
        if (!$this->handshakeComplete || $this->pendingApplicationFrames === []) {
            return;
        }

        $frames = $this->pendingApplicationFrames;
        $this->pendingApplicationFrames = [];
        $this->pendingApplicationFrameBytes = 0;

        foreach ($frames as $frame) {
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
            && $this->requiresApplicationAuthentication($frame)) {
            $this->bufferApplicationFrame($frame);

            return;
        }

        if ($frame instanceof AckFrame) {
            $this->processAck(self::packetNumberSpace($level), $frame, $now);

            return;
        }
        if ($frame instanceof PaddingFrame) {
            return;
        }
        if ($frame instanceof CryptoFrame) {
            if (!isset($this->receiveCrypto[$level])) {
                $this->receiveCrypto[$level] = ['buffer' => '', 'pending' => []];
            }

            $state = &$this->receiveCrypto[$level];
            $newData = self::appendReassembled($state['buffer'], $state['pending'], $frame->offset, $frame->data);

            if ($newData !== '') {
                $this->processTlsData($newData);
            }

            return;
        }

        if ($frame instanceof StreamFrame) {
            if ($level === self::LEVEL_EARLY) {
                $this->recordEarlyDataReceived(\strlen($frame->data));
            }

            $this->handleStreamFrame($frame);

            return;
        }

        if ($frame instanceof DatagramFrame) {
            if ($level === self::LEVEL_EARLY) {
                $this->recordEarlyDataReceived(\strlen($frame->data));
            }

            foreach ($this->datagramCallbacks as $callback) {
                $callback($frame->data);
            }

            return;
        }

        if ($frame instanceof HandshakeDoneFrame) {
            $this->handshakeConfirmed = true;

            if ($this->role === self::ROLE_CLIENT && $this->applicationSecrets() !== null) {
                $this->queuePacket(self::LEVEL_APPLICATION, []);
            }

            return;
        }

        if ($frame instanceof MaxDataFrame) {
            $this->peerMaxData = \max($this->peerMaxData ?? 0, $frame->maxData);

            return;
        }

        if ($frame instanceof MaxStreamDataFrame) {
            $current = $this->peerStreamMaxData[$frame->streamId] ?? 0;
            $this->peerStreamMaxData[$frame->streamId] = \max($current, $frame->maxStreamData);

            return;
        }

        if ($frame instanceof MaxStreamsFrame) {
            if ($frame->bidirectional) {
                $this->peerMaxStreamsBidi = \max($this->peerMaxStreamsBidi ?? 0, $frame->maxStreams);
            } else {
                $this->peerMaxStreamsUni = \max($this->peerMaxStreamsUni ?? 0, $frame->maxStreams);
            }

            return;
        }

        if ($frame instanceof ResetStreamFrame) {
            $this->resetStreams[$frame->streamId] = $frame->errorCode;
            $this->resetReliableSizes[$frame->streamId] = null;
            $this->receiveStreams[$frame->streamId]['fin'] = true;

            foreach ($this->streamResetCallbacks as $callback) {
                $callback($frame->streamId, $frame->errorCode, null);
            }

            return;
        }

        if ($frame instanceof ResetStreamAtFrame) {
            $this->resetStreams[$frame->streamId] = $frame->errorCode;
            $this->resetReliableSizes[$frame->streamId] = $frame->reliableSize;
            $this->receiveStreams[$frame->streamId]['fin'] = true;

            foreach ($this->streamResetCallbacks as $callback) {
                $callback($frame->streamId, $frame->errorCode, $frame->reliableSize);
            }

            return;
        }

        if ($frame instanceof StopSendingFrame) {
            $this->sendStoppedStreams[$frame->streamId] = $frame->errorCode;

            foreach ($this->stopSendingCallbacks as $callback) {
                $callback($frame->streamId, $frame->errorCode);
            }

            return;
        }

        if ($frame instanceof NewConnectionIdFrame) {
            if (!isset($this->peerConnectionIds[$frame->sequenceNumber])) {
                $this->peerConnectionIds[$frame->sequenceNumber] = [
                    'cid' => $frame->connectionId,
                    'token' => $frame->statelessResetToken,
                ];
            }

            foreach (\array_keys($this->peerConnectionIds) as $sequence) {
                if ($sequence < $frame->retirePriorTo) {
                    unset($this->peerConnectionIds[$sequence]);
                }
            }

            return;
        }

        if ($frame instanceof RetireConnectionIdFrame) {
            unset($this->localConnectionIds[$frame->sequenceNumber]);

            return;
        }

        if ($frame instanceof PathChallengeFrame) {
            $this->queuePacket(self::LEVEL_APPLICATION, [new PathResponseFrame($frame->data)]);

            return;
        }

        if ($frame instanceof PathResponseFrame) {
            if ($this->pendingPathChallenge !== null && \hash_equals($this->pendingPathChallenge, $frame->data)) {
                $this->pathValidated = true;
                $this->pendingPathChallenge = null;
            }

            return;
        }

        if ($frame instanceof ConnectionCloseFrame) {
            $this->closed = true;

            foreach ($this->closeCallbacks as $callback) {
                $callback($this);
            }
        }
    }

    private function processTlsData(string $data): void
    {
        if ($this->role === self::ROLE_CLIENT) {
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

        foreach ($outputs as $output) {
            $this->handleTlsOutput($output);
        }

        $this->maybeResolveEarlyData();
        $this->maybeCompleteHandshake();
        $this->validateServerTransportParameters();

        if ($this->handshakeComplete) {
            $requested = $this->role === self::ROLE_CLIENT
                ? $this->tlsClient?->consumeKeyUpdateRequest() === true
                : $this->tlsServer?->consumeKeyUpdateRequest() === true;

            if ($requested) {
                $this->queueKeyUpdate(false);
            }
        }
    }

    private function handleTlsOutput(HandshakeOutput $output): void
    {
        $level = $output->level->value;
        $bytes = $output->encode();

        if ($this->role === self::ROLE_CLIENT && $level === self::LEVEL_INITIAL) {
            $this->clientHelloData = $bytes;
        }

        $offset = $this->sendCryptoOffsets[$level];
        $this->sendCryptoOffsets[$level] = $offset + \strlen($bytes);
        $this->queuePacket($level, [new CryptoFrame($offset, $bytes)]);
    }

    private function maybeCompleteHandshake(): void
    {
        if ($this->handshakeComplete) {
            return;
        }

        $complete = $this->role === self::ROLE_CLIENT
            ? $this->tlsClient?->isComplete() === true
            : $this->tlsServer?->isComplete() === true;

        if (!$complete) {
            return;
        }

        $this->handshakeComplete = true;

        if ($this->role === self::ROLE_SERVER) {
            if ($this->receivedPacketNumbers[self::LEVEL_HANDSHAKE] !== []) {
                $this->queuePacket(self::LEVEL_HANDSHAKE, []);
            }

            $this->queuePacket(self::LEVEL_APPLICATION, [new HandshakeDoneFrame()]);
            $this->handshakeConfirmed = true;
        } else {
            $this->flushEarlyFallback();
        }

        foreach ($this->connectedCallbacks as $callback) {
            $callback($this);
        }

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
            && $this->pendingSendFrames === []
            && $this->pendingMaxData === null
            && $this->pendingMaxStreamData === []) {
            if ($this->sendFastApplicationFrame($frames[0])) {
                return;
            }

            $this->enqueuePendingPacket($level, $frames);

            return;
        }

        $ackEliciting = self::framesAreAckEliciting($frames);

        if ($level === self::LEVEL_APPLICATION && $ackEliciting && $this->pendingSendFrames !== []) {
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
        $this->pendingSendFrames[] = [
            'level' => $level,
            'frames' => $frames,
            'sequence' => $this->nextPendingSendSequence++,
        ];
        $this->pendingSendQueueDirty = true;
    }

    /**
     * Rebuilds the pending queue in scheduler order when priorities or membership changed.
     *
     * Control frames form the first group, then data groups ordered by urgency,
     * non-incremental before incremental, and FIFO sequence inside each group.
     * Incremental groups of equal urgency are interleaved round-robin by stream
     * while preserving per-stream FIFO order, avoiding one incremental stream
     * monopolizing the congestion window.
     */
    private function ensurePendingSendQueueOrdered(): void
    {
        if (!$this->pendingSendQueueDirty) {
            return;
        }

        if (\count($this->pendingSendFrames) < 2) {
            $this->pendingSendQueueDirty = false;

            return;
        }

        $control = [];
        /** @var list<array{item: array{level: int, frames: list<Frame>, sequence: int}, urgency: int, incremental: bool, streamId: ?int, offset: ?int}> $data */
        $data = [];

        foreach ($this->pendingSendFrames as $item) {
            $priority = $this->pendingFramesPriority($item['frames']);

            if ($priority['control']) {
                $control[] = $item;

                continue;
            }

            $data[] = [
                'item' => $item,
                'urgency' => $priority['urgency'],
                'incremental' => $priority['incremental'],
                'streamId' => $priority['streamId'],
                'offset' => $priority['offset'],
            ];
        }

        \usort($control, static fn (array $left, array $right): int => $left['sequence'] <=> $right['sequence']);
        \usort($data, static function (array $left, array $right): int {
            $urgency = $left['urgency'] <=> $right['urgency'];

            if ($urgency !== 0) {
                return $urgency;
            }

            $incremental = ($left['incremental'] ? 1 : 0) <=> ($right['incremental'] ? 1 : 0);

            if ($incremental !== 0) {
                return $incremental;
            }

            $sequence = $left['item']['sequence'] <=> $right['item']['sequence'];

            if ($sequence !== 0) {
                return $sequence;
            }

            $streamId = ($left['streamId'] ?? \PHP_INT_MAX) <=> ($right['streamId'] ?? \PHP_INT_MAX);

            if ($streamId !== 0) {
                return $streamId;
            }

            $offset = ($left['offset'] ?? \PHP_INT_MAX) <=> ($right['offset'] ?? \PHP_INT_MAX);

            if ($offset !== 0) {
                return $offset;
            }

            return $left['item']['level'] <=> $right['item']['level'];
        });

        $ordered = $control;
        $groups = [];

        foreach ($data as $entry) {
            $groups[$entry['urgency']][] = $entry;
        }

        foreach ($groups as $entries) {
            $incremental = [];

            foreach ($entries as $entry) {
                if (!$entry['incremental']) {
                    $ordered[] = $entry['item'];

                    continue;
                }

                $incremental[] = $entry;
            }

            if ($incremental === []) {
                continue;
            }

            $buckets = [];
            $keys = [];

            foreach ($incremental as $entry) {
                $key = $entry['streamId'] !== null
                    ? 'stream:' . $entry['streamId']
                    : 'item:' . $entry['item']['sequence'];

                if (!isset($buckets[$key])) {
                    $buckets[$key] = [];
                    $keys[] = $key;
                }

                $buckets[$key][] = $entry['item'];
            }

            $positions = [];

            foreach ($keys as $key) {
                $positions[$key] = 0;
            }

            $remaining = \count($incremental);

            while ($remaining > 0) {
                foreach ($keys as $key) {
                    $position = $positions[$key];

                    if (!isset($buckets[$key][$position])) {
                        continue;
                    }

                    $ordered[] = $buckets[$key][$position];
                    $positions[$key] = $position + 1;
                    $remaining--;
                }
            }
        }

        $this->pendingSendFrames = $ordered;
        $this->pendingSendQueueDirty = false;
    }

    /**
     * @param list<Frame> $frames
     * @return array{control: bool, urgency: int, incremental: bool, streamId: ?int, offset: ?int}
     */
    private function pendingFramesPriority(array $frames): array
    {
        $control = false;
        $urgency = null;
        $incremental = false;
        $streamId = null;
        $offset = null;
        $multipleStreams = false;

        foreach ($frames as $frame) {
            if ($frame instanceof StreamFrame) {
                $priority = $this->streamPriorities[$frame->streamId] ?? [
                    'urgency' => self::DEFAULT_STREAM_URGENCY,
                    'incremental' => false,
                ];

                if ($urgency === null
                    || $priority['urgency'] < $urgency
                    || ($priority['urgency'] === $urgency && $incremental && !$priority['incremental'])) {
                    $urgency = $priority['urgency'];
                    $incremental = $priority['incremental'];
                }

                if ($offset === null || $frame->offset < $offset) {
                    $offset = $frame->offset;
                }

                if ($streamId === null) {
                    $streamId = $frame->streamId;
                } elseif ($streamId !== $frame->streamId) {
                    $multipleStreams = true;
                }

                continue;
            }

            if ($frame instanceof DatagramFrame) {
                if ($urgency === null) {
                    $urgency = self::DEFAULT_STREAM_URGENCY;
                    $incremental = true;
                }

                continue;
            }

            $control = true;
        }

        if ($control) {
            return [
                'control' => true,
                'urgency' => -1,
                'incremental' => false,
                'streamId' => null,
                'offset' => null,
            ];
        }

        return [
            'control' => false,
            'urgency' => $urgency ?? self::DEFAULT_STREAM_URGENCY,
            'incremental' => $incremental,
            'streamId' => $multipleStreams ? null : $streamId,
            'offset' => $multipleStreams ? null : $offset,
        ];
    }

    /**
     * @param list<Frame> $frames
     */
    private function sendPacket(int $level, array $frames, ?float $now = null, ?bool $ackEliciting = null): bool
    {
        $retransmittable = [];

        foreach ($frames as $frame) {
            if ($frame instanceof CryptoFrame
                || $frame instanceof StreamFrame
                || $frame instanceof HandshakeDoneFrame
                || $frame instanceof ResetStreamFrame
                || $frame instanceof StopSendingFrame) {
                $retransmittable[] = $frame;
            }
        }

        $ackEliciting ??= self::framesAreAckEliciting($frames);
        $numberSpace = self::packetNumberSpace($level);
        $needsTimestamp = $ackEliciting
            && ($numberSpace !== self::LEVEL_APPLICATION || $retransmittable !== []);

        if ($needsTimestamp && $now === null) {
            $now = \microtime(true);
        }

        $ackPayload = $this->buildAckPayload($level);
        $payload = $ackPayload ?? '';
        $flowPayload = '';

        if ($this->pendingMaxData !== null) {
            $flowPayload .= FrameCodec::encode(new MaxDataFrame($this->pendingMaxData));
        }

        if ($this->pendingMaxStreamData !== []) {
            foreach ($this->pendingMaxStreamData as $streamId => $maxData) {
                $flowPayload .= FrameCodec::encode(new MaxStreamDataFrame($streamId, $maxData));
            }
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

        if ($this->role === self::ROLE_CLIENT && $level === self::LEVEL_INITIAL) {
            $payload = $this->padClientInitialPayload($payload);
        }

        $packetNumber = $this->nextPacketNumber[$numberSpace];
        $keys = $this->localKeys($level);
        $protected = $this->protectPacket($level, $packetNumber, $payload, $keys);
        $packetSize = \strlen($protected);

        if ($this->exceedsAntiAmplificationLimit($packetSize)) {
            return false;
        }

        if ($flowPayload !== '') {
            $this->pendingMaxData = null;
            $this->pendingMaxStreamData = [];
        }

        $this->nextPacketNumber[$numberSpace]++;
        $this->bytesSent += $packetSize;
        $this->packetsSent++;
        $this->outgoingDatagrams[] = $protected;

        if ($level === self::LEVEL_APPLICATION && $ackPayload !== null) {
            $this->ackPending = false;
            $this->ackDeadline = null;
        }

        if ($ackEliciting) {
            if ($numberSpace === self::LEVEL_APPLICATION) {
                $this->congestion->onPacketSent($packetSize);
                $this->pacer->onPacketSent($packetSize);
            }

            $this->sentPackets[$numberSpace][$packetNumber] = [
                'sentAt' => $now,
                'size' => $packetSize,
                'frames' => $retransmittable,
                'level' => $level,
            ];
        }

        return true;
    }

    private function sendFastApplicationFrame(DatagramFrame|StreamFrame $frame): bool
    {
        $ackPayload = $this->buildAckPayload(self::LEVEL_APPLICATION);
        $payload = FrameCodec::encodePrefixed($frame, $ackPayload ?? '');
        $retransmittable = $frame instanceof StreamFrame;
        $timestamp = $retransmittable ? \microtime(true) : null;

        if (!$this->canSendApplicationPacket(\strlen($payload) + 64, $timestamp)) {
            return false;
        }

        $packetNumber = $this->nextPacketNumber[self::LEVEL_APPLICATION];
        $keys = $this->localKeys(self::LEVEL_APPLICATION);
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
        $this->sentPackets[self::LEVEL_APPLICATION][$packetNumber] = [
            'sentAt' => $timestamp,
            'size' => $packetSize,
            'frames' => $retransmittable ? [$frame] : [],
            'level' => self::LEVEL_APPLICATION,
        ];

        return true;
    }

    private function flushPendingPackets(?float $now = null): void
    {
        if ($this->flushingPending || $this->pendingSendFrames === []) {
            return;
        }

        $this->flushingPending = true;

        try {
            $this->ensurePendingSendQueueOrdered();

            while ($this->pendingSendFrames !== []) {
                $item = $this->pendingSendFrames[0];

                if (!$this->sendPacket($item['level'], $item['frames'], $now)) {
                    break;
                }

                \array_shift($this->pendingSendFrames);
            }
        } finally {
            $this->flushingPending = false;
        }
    }

    /**
     * @param list<Frame> $frames
     */
    private static function framesAreAckEliciting(array $frames): bool
    {
        foreach ($frames as $frame) {
            if (!$frame instanceof AckFrame
                && !$frame instanceof PaddingFrame
                && !$frame instanceof ConnectionCloseFrame) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<Frame> $frames
     */
    private function estimateFramesSize(array $frames): int
    {
        $size = 64;

        foreach ($frames as $frame) {
            $size += \strlen(FrameCodec::encode($frame));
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

            $now = \microtime(true);
        }

        return $this->pacer->canSend($now, $bytes, $rate);
    }

    private function pacingRate(): float
    {
        if ($this->smoothedRtt <= 0.0) {
            return 0.0;
        }

        return 1.25 * (float) $this->congestion->window() / \max($this->smoothedRtt, self::GRANULARITY);
    }

    private function sendAckOnlyPacket(?float $now = null): void
    {
        $now ??= \microtime(true);
        $ackPayload = $this->buildAckPayload(self::LEVEL_APPLICATION);

        if ($ackPayload === null) {
            return;
        }

        $packetNumber = $this->nextPacketNumber[self::LEVEL_APPLICATION];
        $keys = $this->localKeys(self::LEVEL_APPLICATION);
        $protected = $this->protectPacket(self::LEVEL_APPLICATION, $packetNumber, $ackPayload, $keys);
        $packetSize = \strlen($protected);

        if ($this->exceedsAntiAmplificationLimit($packetSize)) {
            return;
        }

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
        $local = $this->localConnectionId();
        $payloadLength = \strlen($payload) + 16;

        if ($level === self::LEVEL_INITIAL) {
            $destination = $this->role === self::ROLE_CLIENT
                ? $this->initialDestinationId()
                : $this->requirePeerConnectionId();
            $token = $this->role === self::ROLE_CLIENT ? $this->initialToken : '';
            $headerBytes = PacketCodec::longHeaderBytes(
                LongPacketType::Initial,
                PacketCodec::VERSION_1,
                $destination,
                $local,
                $token,
                $packetNumber,
                4,
                $payloadLength,
            );

            return PacketCipher::protectRaw($headerBytes, $payload, $packetNumber, 4, true, $keys);
        }

        if ($level === self::LEVEL_HANDSHAKE) {
            $headerBytes = PacketCodec::longHeaderBytes(
                LongPacketType::Handshake,
                PacketCodec::VERSION_1,
                $this->requirePeerConnectionId(),
                $local,
                null,
                $packetNumber,
                4,
                $payloadLength,
            );

            return PacketCipher::protectRaw($headerBytes, $payload, $packetNumber, 4, true, $keys);
        }

        if ($level === self::LEVEL_EARLY) {
            $headerBytes = PacketCodec::longHeaderBytes(
                LongPacketType::ZeroRtt,
                PacketCodec::VERSION_1,
                $this->peerConnectionId ?? $this->initialDestinationId(),
                $local,
                null,
                $packetNumber,
                4,
                $payloadLength,
            );

            return PacketCipher::protectRaw($headerBytes, $payload, $packetNumber, 4, true, $keys);
        }

        $peerConnectionId = $this->requirePeerConnectionId();
        $firstByte = 0x43 | ($this->applicationKeyPhase ? 0x04 : 0);
        $headerBytes = \chr($firstByte)
            . $peerConnectionId->bytes
            . \pack('N', $packetNumber & 0xFFFF_FFFF);

        return PacketCipher::protectRaw($headerBytes, $payload, $packetNumber, 4, false, $keys);
    }

    private function padClientInitialPayload(string $payload): string
    {
        $destination = $this->initialDestinationId();
        $local = $this->localConnectionId();
        $token = $this->initialToken;
        $fixedLength = 1 + 4 + 1 + $destination->length() + 1 + $local->length()
            + \strlen(VarInt::encode(\strlen($token))) + \strlen($token) + 4;
        $payloadLength = \strlen($payload);

        for ($attempt = 0; $attempt < 8; $attempt++) {
            $lengthFieldLength = \strlen(VarInt::encode(4 + $payloadLength + 16));
            $total = $fixedLength + $lengthFieldLength + $payloadLength + 16;

            if ($total >= 1200) {
                break;
            }

            $payload .= \str_repeat("\0", 1200 - $total);
            $payloadLength = \strlen($payload);
        }

        return $payload;
    }

    private function localKeys(int $level): PacketKeys
    {
        if ($level === self::LEVEL_INITIAL) {
            return $this->role === self::ROLE_CLIENT
                ? $this->initialClientKeys()
                : $this->initialServerKeys();
        }

        if ($level === self::LEVEL_HANDSHAKE) {
            $secrets = $this->handshakeSecrets();

            if ($secrets === null) {
                throw new QuicException('Handshake keys are not available');
            }

            return $this->role === self::ROLE_CLIENT ? $secrets->clientKeys : $secrets->serverKeys;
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

        return $this->role === self::ROLE_CLIENT ? $secrets->clientKeys : $secrets->serverKeys;
    }

    private function peerHandshakeKeys(): PacketKeys
    {
        $secrets = $this->handshakeSecrets();

        if ($secrets === null) {
            throw new QuicException('Peer handshake keys are not available');
        }

        return $this->role === self::ROLE_CLIENT ? $secrets->serverKeys : $secrets->clientKeys;
    }

    private function handshakeSecrets(): ?\Renesans\Quic\Tls\TrafficSecrets
    {
        return $this->role === self::ROLE_CLIENT
            ? $this->tlsClient?->handshakeSecrets()
            : $this->tlsServer?->handshakeSecrets();
    }

    private function applicationSecrets(): ?\Renesans\Quic\Tls\TrafficSecrets
    {
        return $this->role === self::ROLE_CLIENT
            ? $this->tlsClient?->applicationSecrets()
            : $this->tlsServer?->applicationSecrets();
    }

    /**
     * @param array{version: int, destination: ConnectionId, source: ConnectionId} $headerInfo
     */
    private function initializeServerFromClientInitial(array $headerInfo): void
    {
        if ($this->tlsServer !== null) {
            return;
        }

        $clientSource = $headerInfo['source'];
        $originalDestination = $this->retryValidated && $this->originalDestinationId !== null
            ? $this->originalDestinationId
            : $headerInfo['destination'];
        $this->originalDestinationId = $originalDestination;
        $this->peerConnectionId = $clientSource;
        $this->initialSecrets = InitialSecrets::derive($headerInfo['destination']);
        $this->initialClientKeys = null;
        $this->initialServerKeys = null;
        $parameters = clone ($this->configuredTransportParameters
            ?? TransportParameters::defaults($this->localConnectionId()));
        $parameters->initialSourceConnectionId = $this->localConnectionId();
        $parameters->originalDestinationConnectionId = $originalDestination;
        $parameters->retrySourceConnectionId = $this->retryValidated ? $this->localConnectionId() : null;

        if ($this->statelessResetSecret !== null) {
            $parameters->statelessResetToken = StatelessReset::createToken(
                $this->statelessResetSecret,
                $this->localConnectionId()->bytes,
            );
        }

        $this->localTransportParameters = $parameters;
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
    }

    private function handleStreamFrame(StreamFrame $frame): void
    {
        if (isset($this->resetStreams[$frame->streamId])) {
            return;
        }

        $this->initializeReceiveLimits();
        $streamMax = $this->localStreamReceiveMax[$frame->streamId] ??= $this->initialReceiveStreamLimit($frame->streamId);
        $frameEnd = $frame->offset + \strlen($frame->data);

        if ($frameEnd > $streamMax) {
            throw new QuicException('Stream receive flow control limit exceeded');
        }

        if (!isset($this->receiveStreams[$frame->streamId])) {
            $this->receiveStreams[$frame->streamId] = ['data' => '', 'pending' => [], 'fin' => false];
        }

        $state = &$this->receiveStreams[$frame->streamId];
        $newData = self::appendReassembled($state['data'], $state['pending'], $frame->offset, $frame->data);
        $newLength = \strlen($newData);

        if ($newLength > 0) {
            if ($this->localTotalReceived + $newLength > $this->localMaxData) {
                throw new QuicException('Connection receive flow control limit exceeded');
            }

            $this->localTotalReceived += $newLength;

            if ($this->localMaxData - $this->localTotalReceived <= 0) {
                $this->localMaxData += $newLength;
                $this->pendingMaxData = $this->localMaxData;
            }

            if ($this->localStreamReceiveMax[$frame->streamId] - \strlen($state['data']) <= 0) {
                $this->localStreamReceiveMax[$frame->streamId] += $newLength;
                $this->pendingMaxStreamData[$frame->streamId] = $this->localStreamReceiveMax[$frame->streamId];
            }
        }

        $alreadyFinished = $state['fin'];

        if ($frame->fin) {
            $state['fin'] = true;
        }

        if ($newData === '' && (!$frame->fin || $alreadyFinished)) {
            return;
        }

        foreach ($this->streamCallbacks as $callback) {
            $callback($frame->streamId, $newData, $frame->fin);
        }
    }

    private function buildAckPayload(int $level): ?string
    {
        if (\array_key_exists($level, $this->ackPayloadCache)) {
            return $this->ackPayloadCache[$level];
        }

        $largest = $this->largestReceived[$level];

        if ($largest < 0) {
            return $this->ackPayloadCache[$level] = null;
        }

        if (\count($this->receivedPacketNumbers[$level]) === $largest + 1) {
            return $this->ackPayloadCache[$level] = "\x02"
                . VarInt::encode($largest) . "\x00\x00" . VarInt::encode($largest);
        }

        $ack = $this->buildAckFrame($level);

        return $this->ackPayloadCache[$level] = $ack === null ? null : FrameCodec::encode($ack);
    }

    private function buildAckFrame(int $level): ?AckFrame
    {
        if ($this->largestReceived[$level] < 0) {
            return null;
        }

        $packetNumbers = \array_keys($this->receivedPacketNumbers[$level]);
        \rsort($packetNumbers, \SORT_NUMERIC);
        $count = \count($packetNumbers);
        $start = $packetNumbers[0];
        $end = $start;
        $firstLargest = $start;
        $firstRange = 0;
        $ranges = [];
        $hasFirstGroup = false;
        $previousSmallest = 0;

        for ($index = 1; $index < $count; $index++) {
            $packetNumber = $packetNumbers[$index];

            if ($packetNumber === $end - 1) {
                $end = $packetNumber;

                continue;
            }

            if (!$hasFirstGroup) {
                $firstLargest = $start;
                $firstRange = $start - $end;
                $previousSmallest = $end;
                $hasFirstGroup = true;
            } else {
                $ranges[] = [
                    'gap' => $previousSmallest - $start - 2,
                    'length' => $start - $end,
                ];
                $previousSmallest = $end;
            }

            $start = $packetNumber;
            $end = $packetNumber;
        }

        if (!$hasFirstGroup) {
            $firstLargest = $start;
            $firstRange = $start - $end;
        } else {
            $ranges[] = [
                'gap' => $previousSmallest - $start - 2,
                'length' => $start - $end,
            ];
        }

        return new AckFrame($firstLargest, 0, $firstRange, $ranges);
    }

    /**
     * @param array<int, string> $pending
     */
    private static function appendReassembled(string &$buffer, array &$pending, int $offset, string $data): string
    {
        if ($data === '') {
            return '';
        }

        $currentLength = \strlen($buffer);

        if ($offset < $currentLength) {
            $overlap = $currentLength - $offset;

            if ($overlap >= \strlen($data)) {
                return '';
            }

            $data = \substr($data, $overlap);
            $offset = $currentLength;
        }

        if ($offset > $currentLength) {
            $pending[$offset] = ($pending[$offset] ?? '') . $data;

            return '';
        }

        $buffer .= $data;
        $appended = $data;
        $bufferLength = \strlen($buffer);

        while (isset($pending[$bufferLength])) {
            $next = $pending[$bufferLength];
            unset($pending[$bufferLength]);
            $buffer .= $next;
            $appended .= $next;
            $bufferLength += \strlen($next);
        }

        return $appended;
    }

    /**
     * @return array{version: int, destination: ConnectionId, source: ConnectionId}
     */
    private static function parseLongHeaderIds(string $datagram): array
    {
        $length = \strlen($datagram);

        if ($length < 7) {
            throw new QuicException('Truncated QUIC long header');
        }

        /** @var array{1: int} $unpacked */
        $unpacked = \unpack('N', $datagram, 1) ?: [1 => 0];
        $version = $unpacked[1];
        $offset = 5;
        $destinationLength = \ord($datagram[$offset++]);

        if ($destinationLength > ConnectionId::MAX_LENGTH || $offset + $destinationLength >= $length) {
            throw new QuicException('Invalid QUIC destination connection ID');
        }

        $destination = new ConnectionId(\substr($datagram, $offset, $destinationLength));
        $offset += $destinationLength;
        $sourceLength = \ord($datagram[$offset++]);

        if ($sourceLength > ConnectionId::MAX_LENGTH || $offset + $sourceLength > $length) {
            throw new QuicException('Invalid QUIC source connection ID');
        }

        $source = new ConnectionId(\substr($datagram, $offset, $sourceLength));

        return ['version' => $version, 'destination' => $destination, 'source' => $source];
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
        $this->initialSecrets = InitialSecrets::derive($packet->sourceConnectionId);
        $this->initialClientKeys = null;
        $this->initialServerKeys = null;
        $this->nextPacketNumber[self::LEVEL_INITIAL] = 0;
        $this->receivedPacketNumbers[self::LEVEL_INITIAL] = [];
        $this->largestReceived[self::LEVEL_INITIAL] = -1;
        unset($this->ackPayloadCache[self::LEVEL_INITIAL]);
        $this->receiveCrypto[self::LEVEL_INITIAL] = ['buffer' => '', 'pending' => []];
        $this->sendCryptoOffsets[self::LEVEL_INITIAL] = 0;
        $clientHello = $this->clientHelloData;

        if ($clientHello === '') {
            throw new QuicException('ClientHello is not available for Retry');
        }

        $this->sendCryptoOffsets[self::LEVEL_INITIAL] = \strlen($clientHello);
        $this->queuePacket(self::LEVEL_INITIAL, [new CryptoFrame(0, $clientHello)]);

        return $this->flush();
    }

    /**
     * @param array{version: int, destination: ConnectionId, source: ConnectionId} $headerInfo
     */
    private function acceptServerInitialOrRetry(string $datagram, array $headerInfo): bool
    {
        if (!$this->requireRetry) {
            return true;
        }

        if ($this->retryValidated) {
            return true;
        }

        $token = self::readInitialToken($datagram);

        if ($this->issuedRetryToken === null && $token === '') {
            $originalDestination = $headerInfo['destination'];
            $token = $this->createRetryToken($originalDestination);
            $this->issuedRetryToken = $token;
            $this->retryOriginalDestinationId = $originalDestination;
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

        $parsed = $this->parseRetryToken($token);

        if ($parsed === null || !$this->isRetryTokenFresh($parsed['timestamp'])) {
            return false;
        }

        if ($this->retryOriginalDestinationId !== null
            && !$parsed['originalDestination']->equals($this->retryOriginalDestinationId)) {
            return false;
        }

        if (!$headerInfo['destination']->equals($this->localConnectionId())) {
            return false;
        }

        $this->retryValidated = true;
        $this->addressValidated = true;
        $this->originalDestinationId = $this->retryOriginalDestinationId ?? $parsed['originalDestination'];

        return true;
    }

    private function createRetryToken(ConnectionId $originalDestination): string
    {
        $payload = "\x01"
            . \pack('N', $this->currentTimestamp())
            . \pack('C', $originalDestination->length())
            . $originalDestination->bytes;
        $mac = \hash_hmac(
            'sha256',
            $payload . "\x00" . $this->retryPeerAddress,
            $this->retrySecret(),
            true,
        );

        return $payload . $mac;
    }

    /**
     * @return array{timestamp: int, originalDestination: ConnectionId}|null
     */
    private function parseRetryToken(string $token): ?array
    {
        if (\strlen($token) < 1 + 4 + 1 + 32 || $token[0] !== "\x01") {
            return null;
        }

        /** @var array{1: int}|false $unpacked */
        $unpacked = \unpack('N', \substr($token, 1, 4));

        if ($unpacked === false) {
            return null;
        }

        $timestamp = $unpacked[1];
        $destinationLength = \ord($token[5]);

        if ($destinationLength < 1 || $destinationLength > ConnectionId::MAX_LENGTH) {
            return null;
        }

        $payloadLength = 1 + 4 + 1 + $destinationLength;

        if (\strlen($token) !== $payloadLength + 32) {
            return null;
        }

        $payload = \substr($token, 0, $payloadLength);
        $mac = \substr($token, $payloadLength);
        $expectedMac = \hash_hmac(
            'sha256',
            $payload . "\x00" . $this->retryPeerAddress,
            $this->retrySecret(),
            true,
        );

        if (!\hash_equals($expectedMac, $mac)) {
            return null;
        }

        return [
            'timestamp' => $timestamp,
            'originalDestination' => new ConnectionId(\substr($token, 6, $destinationLength)),
        ];
    }

    private function isRetryTokenFresh(int $timestamp): bool
    {
        $age = $this->currentTimestamp() - $timestamp;

        return $age >= -5 && $age <= $this->retryTokenTtl;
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

        foreach ($this->closeCallbacks as $callback) {
            $callback($this);
        }

        return true;
    }

    private static function readInitialToken(string $datagram): string
    {
        $ids = self::parseLongHeaderIds($datagram);
        $length = \strlen($datagram);
        $offset = 5 + 1 + $ids['destination']->length() + 1 + $ids['source']->length();

        if ($offset > $length) {
            throw new QuicException('Truncated QUIC Initial header');
        }

        $tokenLength = VarInt::decode($datagram, $offset);

        if ($offset + $tokenLength > $length) {
            throw new QuicException('Truncated QUIC Initial token');
        }

        return \substr($datagram, $offset, $tokenLength);
    }

    private function validateServerTransportParameters(): void
    {
        if ($this->role !== self::ROLE_CLIENT || $this->serverTransportParametersValidated) {
            return;
        }

        $parameters = $this->tlsClient?->peerTransportParameters();

        if ($parameters === null) {
            return;
        }

        $this->serverTransportParametersValidated = true;
        $originalDestination = $this->originalDestinationId();

        if ($parameters->originalDestinationConnectionId === null
            || !$parameters->originalDestinationConnectionId->equals($originalDestination)) {
            throw new QuicException('Server original_destination_connection_id transport parameter mismatch');
        }

        $peerConnectionId = $this->peerConnectionId;

        if ($parameters->initialSourceConnectionId === null
            || $peerConnectionId === null
            || !$parameters->initialSourceConnectionId->equals($peerConnectionId)) {
            throw new QuicException('Server initial_source_connection_id transport parameter mismatch');
        }

        if ($this->retrySourceId !== null) {
            if ($parameters->retrySourceConnectionId === null
                || !$parameters->retrySourceConnectionId->equals($this->retrySourceId)) {
                throw new QuicException('Server retry_source_connection_id transport parameter mismatch');
            }
        } elseif ($parameters->retrySourceConnectionId !== null) {
            throw new QuicException('Unexpected retry_source_connection_id in server transport parameters');
        }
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
        if ($this->role === self::ROLE_CLIENT) {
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
        $this->queuePacket(self::LEVEL_APPLICATION, [new CryptoFrame($offset, $bytes)]);

        if ($this->role === self::ROLE_CLIENT) {
            $this->tlsClient?->rotateSendApplicationSecret();
        } else {
            $this->tlsServer?->rotateSendApplicationSecret();
        }

        $this->applicationKeyPhase = !$this->applicationKeyPhase;
    }

    private function processAck(int $level, AckFrame $ack, ?float $now = null): void
    {
        if (!isset($this->sentPackets[$level]) || $this->sentPackets[$level] === []) {
            return;
        }

        $largestAcknowledged = $ack->largestAcknowledged;
        $lowestAcknowledged = $largestAcknowledged - $ack->firstAckRange;
        $hasExtraRanges = $ack->ackRanges !== [];

        if (!$hasExtraRanges && \count($this->sentPackets[$level]) === 1) {
            $packetNumber = \array_key_first($this->sentPackets[$level]);

            if ($packetNumber >= $lowestAcknowledged && $packetNumber <= $largestAcknowledged) {
                $packet = $this->sentPackets[$level][$packetNumber];
                unset($this->sentPackets[$level][$packetNumber]);

                if ($level === self::LEVEL_APPLICATION) {
                    $this->congestion->onPacketsAcked($packet['size']);
                }

                $this->pacer->onAck($packet['size']);

                if ($packet['sentAt'] !== null) {
                    $this->ackSampleCounter++;

                    if (!$this->rttInitialized || $this->ackSampleCounter % 8 === 0) {
                        $sampleNow = $now ?? \microtime(true);
                        $this->updateRtt(\max(0.0, $sampleNow - $packet['sentAt']));
                    }
                }

                $this->ptoCount[$level] = 0;

                if ($this->pendingSendFrames !== []) {
                    $this->flushPendingPackets($now);
                }

                return;
            }
        }

        $ranges = [];

        if ($hasExtraRanges) {
            $ranges = [[$lowestAcknowledged, $largestAcknowledged]];
            $nextLargest = $lowestAcknowledged - 2;

            foreach ($ack->ackRanges as $range) {
                $rangeLargest = $nextLargest - $range['gap'];
                $rangeSmallest = $rangeLargest - $range['length'];

                if ($rangeSmallest < 0) {
                    break;
                }

                $ranges[] = [$rangeSmallest, $rangeLargest];
                $nextLargest = $rangeSmallest - 2;
            }
        }

        $acknowledgedBytes = 0;
        $largestSentAt = null;

        foreach ($this->sentPackets[$level] as $packetNumber => $packet) {
            $acked = $packetNumber >= $lowestAcknowledged && $packetNumber <= $largestAcknowledged;

            if (!$acked && $hasExtraRanges) {
                foreach ($ranges as $index => [$start, $end]) {
                    if ($index > 0 && $packetNumber >= $start && $packetNumber <= $end) {
                        $acked = true;
                        break;
                    }
                }
            }

            if (!$acked) {
                continue;
            }

            if ($level === self::LEVEL_APPLICATION) {
                $this->congestion->onPacketsAcked($packet['size']);
            }

            $acknowledgedBytes += $packet['size'];

            if ($packetNumber === $largestAcknowledged) {
                $largestSentAt = $packet['sentAt'];
            }

            unset($this->sentPackets[$level][$packetNumber]);
        }

        if ($acknowledgedBytes > 0) {
            $this->pacer->onAck($acknowledgedBytes);
        }

        if ($largestSentAt !== null) {
            $this->ackSampleCounter++;

            if (!$this->rttInitialized || $this->ackSampleCounter % 8 === 0) {
                $sampleNow = $now ?? \microtime(true);
                $this->updateRtt(\max(0.0, $sampleNow - $largestSentAt));
            }
        }

        if ($this->sentPackets[$level] !== []) {
            $lossDelay = \max(
                self::TIME_THRESHOLD * \max($this->smoothedRtt, $this->latestRtt),
                self::GRANULARITY,
            );
            $lossNow = $now;
            $lost = [];

            foreach ($this->sentPackets[$level] as $packetNumber => $packet) {
                $packetLost = $packetNumber <= $largestAcknowledged - self::PACKET_THRESHOLD;

                if (!$packetLost && $packet['sentAt'] !== null && $packetNumber <= $largestAcknowledged) {
                    if ($lossNow === null) {
                        $lossNow = \microtime(true);
                    }

                    $packetLost = $packet['sentAt'] <= $lossNow - $lossDelay;
                }

                if (!$packetLost) {
                    continue;
                }

                $this->packetsLost++;

                if ($level === self::LEVEL_APPLICATION) {
                    $this->congestion->onPacketsLost($packet['size']);
                }

                if ($packet['frames'] !== []) {
                    $retransmitLevel = $this->retransmissionLevel($packet['level']);

                    if ($retransmitLevel !== null) {
                        $lost[] = [$retransmitLevel, $packet['frames']];
                    }
                }

                unset($this->sentPackets[$level][$packetNumber]);
            }

            if ($lost !== []) {
                $this->congestion->onCongestionEvent();

                foreach ($lost as [$lostLevel, $frames]) {
                    $this->retransmissions++;
                    $this->queuePacket($lostLevel, $frames);
                }
            }
        }

        if ($this->sentPackets[$level] === []) {
            $this->ptoCount[$level] = 0;
        }

        if ($this->pendingSendFrames !== []) {
            $this->flushPendingPackets($now);
        }
    }

    private function updateRtt(float $sample): void
    {
        $this->latestRtt = $sample;

        if ($this->minRtt === 0.0 || $sample < $this->minRtt) {
            $this->minRtt = $sample;
        }

        if (!$this->rttInitialized) {
            $this->smoothedRtt = $sample;
            $this->rttVariance = $sample / 2.0;
            $this->rttInitialized = true;

            return;
        }

        $previous = $this->smoothedRtt;
        $this->rttVariance = 0.75 * $this->rttVariance + 0.25 * \abs($previous - $sample);
        $this->smoothedRtt = 0.875 * $previous + 0.125 * $sample;
    }

    private function ptoTimeout(int $level): float
    {
        if ($this->smoothedRtt > 0.0) {
            $maxAckDelay = 0.025;
            $peerParameters = $this->peerTransportParameters();

            if ($peerParameters !== null) {
                $maxAckDelay = \min(0.1, $peerParameters->maxAckDelay / 1000.0);
            }

            $base = $this->smoothedRtt
                + \max(4.0 * $this->rttVariance, self::GRANULARITY)
                + ($level === self::LEVEL_APPLICATION ? $maxAckDelay : 0.0);
        } else {
            $base = 0.2;
        }

        $exponent = \min($this->ptoCount[$level], 5);

        return \min($base * (2 ** $exponent), 60.0);
    }

    private function initializeSendLimits(): void
    {
        if ($this->sendLimitsInitialized) {
            return;
        }

        $parameters = $this->peerTransportParameters();

        if ($parameters === null) {
            throw new QuicException('Peer transport parameters are not available');
        }

        $this->peerMaxData = $parameters->initialMaxData;
        $this->peerMaxStreamsBidi = $parameters->initialMaxStreamsBidi;
        $this->peerMaxStreamsUni = $parameters->initialMaxStreamsUni;
        $this->sendLimitsInitialized = true;
    }

    private function initializeReceiveLimits(): void
    {
        if ($this->receiveLimitsInitialized) {
            return;
        }

        $parameters = $this->localTransportParameters();

        if ($parameters === null) {
            throw new QuicException('Local transport parameters are not available');
        }

        $this->localMaxData = $parameters->initialMaxData;
        $this->receiveLimitsInitialized = true;
    }

    private function streamSendLimit(int $streamId): int
    {
        if (isset($this->peerStreamMaxData[$streamId])) {
            return $this->peerStreamMaxData[$streamId];
        }

        $parameters = $this->peerTransportParameters();

        if ($parameters === null) {
            throw new QuicException('Peer transport parameters are not available');
        }

        $isUnidirectional = ($streamId & 0x02) !== 0;
        $localInitiated = ($streamId & 0x01) === ($this->role === self::ROLE_CLIENT ? 0 : 1);

        if ($isUnidirectional) {
            $limit = $parameters->initialMaxStreamDataUni;
        } elseif ($localInitiated) {
            $limit = $parameters->initialMaxStreamDataBidiRemote;
        } else {
            $limit = $parameters->initialMaxStreamDataBidiLocal;
        }

        $this->peerStreamMaxData[$streamId] = $limit;

        return $limit;
    }

    private function initialReceiveStreamLimit(int $streamId): int
    {
        $parameters = $this->localTransportParameters();

        if ($parameters === null) {
            throw new QuicException('Local transport parameters are not available');
        }

        $isUnidirectional = ($streamId & 0x02) !== 0;
        $localInitiated = ($streamId & 0x01) === ($this->role === self::ROLE_CLIENT ? 0 : 1);

        if ($isUnidirectional) {
            return $parameters->initialMaxStreamDataUni;
        }

        return $localInitiated
            ? $parameters->initialMaxStreamDataBidiLocal
            : $parameters->initialMaxStreamDataBidiRemote;
    }

    private function initialSecrets(): InitialSecrets
    {
        if ($this->initialSecrets === null) {
            throw new \LogicException('Initial secrets are not derived');
        }

        return $this->initialSecrets;
    }

    private function initialClientKeys(): PacketKeys
    {
        return $this->initialClientKeys ??= $this->initialSecrets()->clientKeys();
    }

    private function initialServerKeys(): PacketKeys
    {
        return $this->initialServerKeys ??= $this->initialSecrets()->serverKeys();
    }

    private function currentTimestamp(): int
    {
        return $this->clock !== null ? ($this->clock)() : \time();
    }

    private function retrySecret(): string
    {
        if (!$this->retrySecretInitialized) {
            $this->retrySecret = \random_bytes(32);
            $this->retrySecretInitialized = true;
        }

        return $this->retrySecret;
    }

    private function originalDestinationId(): ConnectionId
    {
        if ($this->originalDestinationId === null) {
            throw new \LogicException('Original destination connection ID is not set');
        }

        return $this->originalDestinationId;
    }

    private function requirePeerConnectionId(): ConnectionId
    {
        if ($this->peerConnectionId === null) {
            throw new QuicException('Peer connection ID is not known');
        }

        return $this->peerConnectionId;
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
        if ($this->role !== self::ROLE_CLIENT
            || $this->closed
            || !$this->started
            || $this->handshakeComplete
            || $this->earlyDataRejected) {
            return false;
        }

        return $this->tlsClient?->earlyKeys() !== null;
    }

    private function reserveEarlyDataBytes(int $bytes): void
    {
        $ticket = $this->resumptionTicket;
        $limit = $ticket === null ? 0 : $ticket->maxEarlyDataSize;

        if ($this->earlyDataBytesSent + $bytes > $limit) {
            throw new QuicException('0-RTT data exceeds max_early_data_size');
        }

        $this->earlyDataBytesSent += $bytes;
    }

    private function recordEarlyDataReceived(int $bytes): void
    {
        if ($this->role !== self::ROLE_SERVER) {
            return;
        }

        $limit = $this->tlsServer?->earlyDataLimit() ?? 0;

        if ($limit <= 0) {
            throw new QuicException('Server did not accept 0-RTT data');
        }

        $this->earlyDataBytesReceived += $bytes;

        if ($this->earlyDataBytesReceived > $limit) {
            throw new QuicException('0-RTT data exceeds max_early_data_size');
        }
    }

    private function maybeResolveEarlyData(): void
    {
        if ($this->role !== self::ROLE_CLIENT || $this->earlyDecisionHandled) {
            return;
        }

        $decision = $this->tlsClient?->earlyDataAccepted();

        if ($decision === null) {
            return;
        }

        $this->earlyDecisionHandled = true;

        if ($decision) {
            // Accepted 0-RTT payload has been delivered; keep sent packet
            // accounting so ACK/loss recovery can retransmit lost frames in 1-RTT.
            $this->earlyFrames = [];

            return;
        }

        $this->earlyDataRejected = true;
        $this->earlyFallbackFrames = $this->earlyFrames;
        $this->earlyFrames = [];
        $this->discardEarlySentPackets();

        if ($this->pendingSendFrames !== []) {
            $this->pendingSendFrames = \array_values(\array_filter(
                $this->pendingSendFrames,
                static fn (array $item): bool => $item['level'] !== self::LEVEL_EARLY,
            ));
            $this->pendingSendQueueDirty = true;
        }
    }

    private function discardEarlySentPackets(): void
    {
        if (!isset($this->sentPackets[self::LEVEL_APPLICATION])) {
            return;
        }

        $releasedBytes = 0;

        foreach ($this->sentPackets[self::LEVEL_APPLICATION] as $packetNumber => $packet) {
            if ($packet['level'] !== self::LEVEL_EARLY) {
                continue;
            }

            $releasedBytes += $packet['size'];
            unset($this->sentPackets[self::LEVEL_APPLICATION][$packetNumber]);
        }

        if ($releasedBytes > 0) {
            $this->congestion->onPacketsLost($releasedBytes);
        }

        if ($this->sentPackets[self::LEVEL_APPLICATION] === []) {
            $this->ptoCount[self::LEVEL_APPLICATION] = 0;
        }
    }

    private function retransmissionLevel(int $level): ?int
    {
        if ($level !== self::LEVEL_EARLY) {
            return $level;
        }

        if ($this->earlyDataRejected) {
            return null;
        }

        if ($this->applicationSecrets() !== null) {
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
        if ($this->earlyFallbackFrames === []) {
            return;
        }

        $frames = $this->earlyFallbackFrames;
        $this->earlyFallbackFrames = [];

        foreach ($frames as $frame) {
            $this->retransmissions++;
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
            pathValidated: $this->pathValidated,
            smoothedRttMs: $this->smoothedRtt * 1000.0,
            latestRttMs: $this->latestRtt * 1000.0,
            minRttMs: $this->minRtt * 1000.0,
            congestionWindow: $this->congestion->window(),
            bytesInFlight: $this->congestion->bytesInFlight(),
            slowStartThreshold: $this->congestion->slowStartThreshold(),
            packetsSent: $this->packetsSent,
            packetsReceived: $this->packetsReceived,
            packetsLost: $this->packetsLost,
            retransmissions: $this->retransmissions,
            bytesSent: $this->bytesSent,
            bytesReceived: $this->bytesReceived,
            pendingSendFrames: \count($this->pendingSendFrames),
        );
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
