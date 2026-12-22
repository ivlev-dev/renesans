<?php

declare(strict_types=1);

namespace Renesans\Quic;

use OpenSSLAsymmetricKey;
use Renesans\Quic\Crypto\InitialSecrets;
use Renesans\Quic\Crypto\PacketCipher;
use Renesans\Quic\Crypto\PacketKeys;
use Renesans\Quic\Frame\AckFrame;
use Renesans\Quic\Frame\ConnectionCloseFrame;
use Renesans\Quic\Frame\CryptoFrame;
use Renesans\Quic\Frame\DatagramFrame;
use Renesans\Quic\Frame\Frame;
use Renesans\Quic\Frame\HandshakeDoneFrame;
use Renesans\Quic\Frame\StreamFrame;
use Renesans\Quic\Packet\HandshakePacket;
use Renesans\Quic\Packet\InitialPacket;
use Renesans\Quic\Packet\LongPacketType;
use Renesans\Quic\Packet\ShortPacket;
use Renesans\Quic\Packet\VersionNegotiationPacket;
use Renesans\Quic\Tls\CertificateMessage;
use Renesans\Quic\Tls\CertificateVerify;
use Renesans\Quic\Tls\EncryptionLevel;
use Renesans\Quic\Tls\HandshakeOutput;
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

    private ?ConnectionId $localConnectionId = null;

    private ?ConnectionId $peerConnectionId = null;

    private ?ConnectionId $originalDestinationId = null;

    private ?InitialSecrets $initialSecrets = null;

    private ?Tls13Client $tlsClient = null;

    private ?Tls13Server $tlsServer = null;

    private OpenSSLAsymmetricKey|string|null $serverPrivateKey = null;

    private ?string $serverCertificate = null;

    private int $serverSignatureScheme = CertificateVerify::ECDSA_SECP256R1_SHA256;

    private string $alpn = 'h3';

    private ?TransportParameters $configuredTransportParameters = null;

    private ?TransportParameters $localTransportParameters = null;

    private bool $started = false;

    private bool $handshakeComplete = false;

    private bool $handshakeConfirmed = false;

    private bool $closed = false;

    /** @var list<string> */
    private array $outgoingDatagrams = [];

    /** @var array<int, int> */
    private array $nextPacketNumber = [
        self::LEVEL_INITIAL => 0,
        self::LEVEL_HANDSHAKE => 0,
        self::LEVEL_APPLICATION => 0,
    ];

    /** @var array<int, array<int, true>> */
    private array $receivedPacketNumbers = [
        self::LEVEL_INITIAL => [],
        self::LEVEL_HANDSHAKE => [],
        self::LEVEL_APPLICATION => [],
    ];

    /** @var array<int, int> */
    private array $largestReceived = [
        self::LEVEL_INITIAL => -1,
        self::LEVEL_HANDSHAKE => -1,
        self::LEVEL_APPLICATION => -1,
    ];

    /** @var array<int, int> */
    private array $sendCryptoOffsets = [
        self::LEVEL_INITIAL => 0,
        self::LEVEL_HANDSHAKE => 0,
        self::LEVEL_APPLICATION => 0,
    ];

    /** @var array<int, array{buffer: string, pending: array<int, string>}> */
    private array $receiveCrypto = [];

    /** @var array<int, array{data: string, pending: array<int, string>, fin: bool}> */
    private array $receiveStreams = [];

    /** @var array<int, int> */
    private array $sendStreamOffsets = [];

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
    }

    public static function client(?TransportParameters $parameters = null, string $alpn = 'h3'): self
    {
        if ($alpn === '') {
            throw new \InvalidArgumentException('ALPN must not be empty');
        }

        $connection = new self(self::ROLE_CLIENT);
        $connection->alpn = $alpn;
        $connection->localConnectionId = new ConnectionId(\random_bytes(8));
        $connection->originalDestinationId = new ConnectionId(\random_bytes(8));
        $connection->initialSecrets = InitialSecrets::derive($connection->originalDestinationId);
        $parameters ??= TransportParameters::defaults($connection->localConnectionId);

        if ($parameters->initialSourceConnectionId === null) {
            $parameters->initialSourceConnectionId = $connection->localConnectionId;
        }

        $connection->localTransportParameters = $parameters;
        $connection->tlsClient = new Tls13Client($alpn, $parameters->encode());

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
    ): self {
        if ($alpn === '') {
            throw new \InvalidArgumentException('ALPN must not be empty');
        }

        if ($certificate === '') {
            throw new \InvalidArgumentException('Server certificate must not be empty');
        }

        $connection = new self(self::ROLE_SERVER);
        $connection->alpn = $alpn;
        $connection->localConnectionId = new ConnectionId(\random_bytes(8));
        $connection->serverPrivateKey = $privateKey;
        $connection->serverCertificate = $certificate;
        $connection->serverSignatureScheme = $signatureScheme;
        $connection->configuredTransportParameters = $parameters;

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
    public function flush(): array
    {
        $datagrams = $this->outgoingDatagrams;
        $this->outgoingDatagrams = [];

        return $datagrams;
    }

    /**
     * @return list<string>
     */
    public function receiveDatagram(string $datagram): array
    {
        if ($this->closed || $datagram === '') {
            return [];
        }

        $first = \ord($datagram[0]);
        $isLong = ($first & 0x80) !== 0;

        if ($isLong) {
            $headerInfo = self::parseLongHeaderIds($datagram);
            $version = $headerInfo['version'];

            if ($version === 0) {
                throw new QuicException('QUIC Version Negotiation received');
            }

            if ($version !== PacketCodec::VERSION_1) {
                if ($this->role === self::ROLE_SERVER && $this->tlsServer === null) {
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
                throw new QuicException('QUIC Retry is not supported by connection state');
            }

            if ($type === LongPacketType::Initial) {
                if ($this->role === self::ROLE_SERVER) {
                    $this->initializeServerFromClientInitial($datagram);
                    $keys = $this->initialSecrets()->clientKeys();
                } else {
                    $keys = $this->initialSecrets()->serverKeys();
                }
            } elseif ($type === LongPacketType::Handshake) {
                $keys = $this->peerHandshakeKeys();
            } else {
                throw new QuicException('Unsupported QUIC long packet type');
            }

            $packet = PacketCipher::open($datagram, $keys);
            $level = $type === LongPacketType::Initial ? self::LEVEL_INITIAL : self::LEVEL_HANDSHAKE;

            if ($packet instanceof InitialPacket || $packet instanceof HandshakePacket) {
                $this->peerConnectionId ??= $packet->sourceConnectionId;
            }
        } else {
            $keys = $this->role === self::ROLE_CLIENT
                ? $this->applicationSecrets()?->serverKeys
                : $this->applicationSecrets()?->clientKeys;

            if ($keys === null) {
                throw new QuicException('QUIC 1-RTT keys are not available');
            }

            $packet = PacketCipher::open($datagram, $keys, $this->localConnectionId()->length());
            $level = self::LEVEL_APPLICATION;
        }

        if ($packet instanceof ShortPacket || $packet instanceof InitialPacket || $packet instanceof HandshakePacket) {
            $this->receivedPacketNumbers[$level][$packet->packetNumber] = true;

            if ($packet->packetNumber > $this->largestReceived[$level]) {
                $this->largestReceived[$level] = $packet->packetNumber;
            }

            $payload = $packet->payload;
        } else {
            throw new QuicException('Unexpected QUIC packet type');
        }

        foreach (FrameCodec::decodeAll($payload) as $frame) {
            $this->handleFrame($level, $frame);
        }

        return $this->flush();
    }

    /**
     * @param callable(QuicConnection): void $callback
     */
    public function onConnected(callable $callback): self
    {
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
        $this->assertConnected();
        $peerParameters = $this->peerTransportParameters();

        if ($peerParameters === null || $peerParameters->maxDatagramFrameSize === null) {
            throw new QuicException('Peer does not support QUIC DATAGRAM frames');
        }

        if (\strlen($data) > $peerParameters->maxDatagramFrameSize) {
            throw new QuicException('Datagram exceeds peer max_datagram_frame_size');
        }

        $this->queuePacket(self::LEVEL_APPLICATION, [new DatagramFrame($data, true)]);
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
        return $this->role === self::ROLE_CLIENT
            ? $this->tlsClient?->peerTransportParameters()
            : $this->tlsServer?->peerTransportParameters();
    }

    public function localTransportParameters(): ?TransportParameters
    {
        return $this->localTransportParameters;
    }

    public function serverCertificate(): ?CertificateMessage
    {
        return $this->tlsClient?->serverCertificate();
    }

    public function openBidirectionalStream(): int
    {
        $this->assertConnected();
        $base = $this->role === self::ROLE_CLIENT ? 0 : 1;

        return $base + 4 * $this->nextBidirectionalStreamIndex++;
    }

    public function openUnidirectionalStream(): int
    {
        $this->assertConnected();
        $base = $this->role === self::ROLE_CLIENT ? 2 : 3;

        return $base + 4 * $this->nextUnidirectionalStreamIndex++;
    }

    public function writeStream(int $streamId, string $data, bool $fin = false): void
    {
        $this->assertConnected();

        if (($streamId & 0x03) === 0x02 && $this->role !== self::ROLE_CLIENT) {
            throw new QuicException('Server cannot send data on a client-initiated unidirectional stream');
        }

        if (($streamId & 0x03) === 0x03 && $this->role !== self::ROLE_SERVER) {
            throw new QuicException('Client cannot send data on a server-initiated unidirectional stream');
        }

        $offset = $this->sendStreamOffsets[$streamId] ?? 0;

        if ($data === '') {
            if ($fin) {
                $this->queuePacket(self::LEVEL_APPLICATION, [new StreamFrame($streamId, $offset, '', true, true)]);
            }

            return;
        }

        $length = \strlen($data);
        $position = 0;

        while ($position < $length) {
            $chunk = \substr($data, $position, 1000);
            $position += \strlen($chunk);
            $isLast = $position >= $length;
            $this->queuePacket(
                self::LEVEL_APPLICATION,
                [new StreamFrame($streamId, $offset, $chunk, $isLast && $fin, true)],
            );
            $offset += \strlen($chunk);
        }

        $this->sendStreamOffsets[$streamId] = $offset;
    }

    public function receivedStreamData(int $streamId): string
    {
        return $this->receiveStreams[$streamId]['data'] ?? '';
    }

    public function isStreamFinished(int $streamId): bool
    {
        return $this->receiveStreams[$streamId]['fin'] ?? false;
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

    private function handleFrame(int $level, Frame $frame): void
    {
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
            $this->handleStreamFrame($frame);

            return;
        }

        if ($frame instanceof HandshakeDoneFrame) {
            $this->handshakeConfirmed = true;

            return;
        }

        if ($frame instanceof DatagramFrame) {
            foreach ($this->datagramCallbacks as $callback) {
                $callback($frame->data);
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

        $this->maybeCompleteHandshake();
    }

    private function handleTlsOutput(HandshakeOutput $output): void
    {
        $level = $output->level->value;
        $bytes = $output->encode();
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
            $this->queuePacket(self::LEVEL_APPLICATION, [new HandshakeDoneFrame()]);
            $this->handshakeConfirmed = true;
        }

        foreach ($this->connectedCallbacks as $callback) {
            $callback($this);
        }
    }

    /**
     * @param list<Frame> $frames
     */
    private function queuePacket(int $level, array $frames): void
    {
        $payload = $this->buildAckPayload($level) ?? '';

        foreach ($frames as $frame) {
            $payload .= FrameCodec::encode($frame);
        }

        $packetNumber = $this->nextPacketNumber[$level]++;
        $keys = $this->localKeys($level);
        $protected = $this->protectPacket($level, $packetNumber, $payload, $keys);

        if ($this->role === self::ROLE_CLIENT && $level === self::LEVEL_INITIAL) {
            $attempts = 0;

            while (\strlen($protected) < 1200 && $attempts < 8) {
                $payload .= \str_repeat("\0", 1200 - \strlen($protected));
                $protected = $this->protectPacket($level, $packetNumber, $payload, $keys);
                $attempts++;
            }
        }

        $this->outgoingDatagrams[] = $protected;
    }

    private function protectPacket(int $level, int $packetNumber, string $payload, PacketKeys $keys): string
    {
        $local = $this->localConnectionId();

        if ($level === self::LEVEL_INITIAL) {
            $destination = $this->role === self::ROLE_CLIENT
                ? $this->originalDestinationId()
                : $this->requirePeerConnectionId();

            return PacketCipher::protect(
                new InitialPacket(
                    PacketCodec::VERSION_1,
                    $destination,
                    $local,
                    '',
                    $packetNumber,
                    $payload,
                    4,
                ),
                $keys,
            );
        }

        if ($level === self::LEVEL_HANDSHAKE) {
            return PacketCipher::protect(
                new HandshakePacket(
                    PacketCodec::VERSION_1,
                    $this->requirePeerConnectionId(),
                    $local,
                    $packetNumber,
                    $payload,
                    4,
                ),
                $keys,
            );
        }

        return PacketCipher::protect(
            new ShortPacket($this->requirePeerConnectionId(), $packetNumber, $payload, 4),
            $keys,
        );
    }

    private function localKeys(int $level): PacketKeys
    {
        if ($level === self::LEVEL_INITIAL) {
            return $this->role === self::ROLE_CLIENT
                ? $this->initialSecrets()->clientKeys()
                : $this->initialSecrets()->serverKeys();
        }

        if ($level === self::LEVEL_HANDSHAKE) {
            $secrets = $this->handshakeSecrets();

            if ($secrets === null) {
                throw new QuicException('Handshake keys are not available');
            }

            return $this->role === self::ROLE_CLIENT ? $secrets->clientKeys : $secrets->serverKeys;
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

    private function initializeServerFromClientInitial(string $datagram): void
    {
        if ($this->tlsServer !== null) {
            return;
        }

        $ids = self::parseLongHeaderIds($datagram);
        $originalDestination = $ids['destination'];
        $clientSource = $ids['source'];
        $this->originalDestinationId = $originalDestination;
        $this->peerConnectionId = $clientSource;
        $this->initialSecrets = InitialSecrets::derive($originalDestination);
        $parameters = $this->configuredTransportParameters
            ?? TransportParameters::defaults($this->localConnectionId());
        $parameters->initialSourceConnectionId = $this->localConnectionId();
        $parameters->originalDestinationConnectionId = $originalDestination;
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
        );
    }

    private function handleStreamFrame(StreamFrame $frame): void
    {
        if (!isset($this->receiveStreams[$frame->streamId])) {
            $this->receiveStreams[$frame->streamId] = ['data' => '', 'pending' => [], 'fin' => false];
        }

        $state = &$this->receiveStreams[$frame->streamId];
        $newData = self::appendReassembled($state['data'], $state['pending'], $frame->offset, $frame->data);

        if ($frame->fin) {
            $state['fin'] = true;
        }

        if ($newData === '' && !$frame->fin) {
            return;
        }

        foreach ($this->streamCallbacks as $callback) {
            $callback($frame->streamId, $newData, $frame->fin);
        }
    }

    private function buildAckPayload(int $level): ?string
    {
        $largest = $this->largestReceived[$level];

        if ($largest < 0) {
            return null;
        }

        if (\count($this->receivedPacketNumbers[$level]) === $largest + 1) {
            return "\x02" . VarInt::encode($largest) . "\x00\x00" . VarInt::encode($largest);
        }

        $ack = $this->buildAckFrame($level);

        return $ack === null ? null : FrameCodec::encode($ack);
    }

    private function buildAckFrame(int $level): ?AckFrame
    {
        $largest = $this->largestReceived[$level];

        if ($largest < 0) {
            return null;
        }

        $packetNumbers = \array_keys($this->receivedPacketNumbers[$level]);
        \rsort($packetNumbers, \SORT_NUMERIC);
        $groups = [];
        $start = $packetNumbers[0];
        $end = $start;

        foreach (\array_slice($packetNumbers, 1) as $packetNumber) {
            if ($packetNumber === $end - 1) {
                $end = $packetNumber;

                continue;
            }

            $groups[] = [$start, $end];
            $start = $packetNumber;
            $end = $packetNumber;
        }

        $groups[] = [$start, $end];
        $largest = $groups[0][0];
        $firstRange = $groups[0][0] - $groups[0][1];
        $ranges = [];

        for ($index = 1; $index < \count($groups); $index++) {
            $previousSmallest = $groups[$index - 1][1];
            $groupLargest = $groups[$index][0];
            $groupSmallest = $groups[$index][1];
            $ranges[] = [
                'gap' => $previousSmallest - $groupLargest - 2,
                'length' => $groupLargest - $groupSmallest,
            ];
        }

        return new AckFrame($largest, 0, $firstRange, $ranges);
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

        while (isset($pending[\strlen($buffer)])) {
            $next = $pending[\strlen($buffer)];
            unset($pending[\strlen($buffer)]);
            $buffer .= $next;
            $appended .= $next;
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
        $unpacked = \unpack('N', \substr($datagram, 1, 4)) ?: [1 => 0];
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

    private function initialSecrets(): InitialSecrets
    {
        if ($this->initialSecrets === null) {
            throw new \LogicException('Initial secrets are not derived');
        }

        return $this->initialSecrets;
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
