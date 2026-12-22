<?php

declare(strict_types=1);

namespace Renesans\Quic\Transport;

use InvalidArgumentException;
use Renesans\Quic\ConnectionId;
use Renesans\Quic\QuicException;
use Renesans\Quic\VarInt;

/**
 * QUIC transport parameters (RFC 9000 Section 18, RFC 9221 DATAGRAM extension).
 */
final class TransportParameters
{
    public const int ORIGINAL_DESTINATION_CONNECTION_ID = 0x00;
    public const int MAX_IDLE_TIMEOUT = 0x01;
    public const int STATELESS_RESET_TOKEN = 0x02;
    public const int MAX_UDP_PAYLOAD_SIZE = 0x03;
    public const int INITIAL_MAX_DATA = 0x04;
    public const int INITIAL_MAX_STREAM_DATA_BIDI_LOCAL = 0x05;
    public const int INITIAL_MAX_STREAM_DATA_BIDI_REMOTE = 0x06;
    public const int INITIAL_MAX_STREAM_DATA_UNI = 0x07;
    public const int INITIAL_MAX_STREAMS_BIDI = 0x08;
    public const int INITIAL_MAX_STREAMS_UNI = 0x09;
    public const int ACK_DELAY_EXPONENT = 0x0A;
    public const int MAX_ACK_DELAY = 0x0B;
    public const int DISABLE_ACTIVE_MIGRATION = 0x0C;
    public const int PREFERRED_ADDRESS = 0x0D;
    public const int ACTIVE_CONNECTION_ID_LIMIT = 0x0E;
    public const int INITIAL_SOURCE_CONNECTION_ID = 0x0F;
    public const int RETRY_SOURCE_CONNECTION_ID = 0x10;
    public const int RESET_STREAM_AT = 0x1D;
    public const int MAX_DATAGRAM_FRAME_SIZE = 0x20;

    public function __construct(
        public ?ConnectionId $originalDestinationConnectionId = null,
        public int $maxIdleTimeout = 0,
        public ?string $statelessResetToken = null,
        public int $maxUdpPayloadSize = 65527,
        public int $initialMaxData = 0,
        public int $initialMaxStreamDataBidiLocal = 0,
        public int $initialMaxStreamDataBidiRemote = 0,
        public int $initialMaxStreamDataUni = 0,
        public int $initialMaxStreamsBidi = 0,
        public int $initialMaxStreamsUni = 0,
        public int $ackDelayExponent = 3,
        public int $maxAckDelay = 25,
        public bool $disableActiveMigration = false,
        public int $activeConnectionIdLimit = 2,
        public ?ConnectionId $initialSourceConnectionId = null,
        public ?ConnectionId $retrySourceConnectionId = null,
        public ?int $maxDatagramFrameSize = null,
        public bool $resetStreamAt = false,
    ) {
        $this->validate();
    }

    public function encode(): string
    {
        $parameters = [];
        $add = static function (int $id, string $value) use (&$parameters): void {
            $parameters[] = [$id, $value];
        };

        if ($this->originalDestinationConnectionId !== null) {
            $add(self::ORIGINAL_DESTINATION_CONNECTION_ID, $this->originalDestinationConnectionId->bytes);
        }

        if ($this->maxIdleTimeout > 0) {
            $add(self::MAX_IDLE_TIMEOUT, VarInt::encode($this->maxIdleTimeout));
        }

        if ($this->statelessResetToken !== null) {
            $add(self::STATELESS_RESET_TOKEN, $this->statelessResetToken);
        }

        if ($this->maxUdpPayloadSize !== 65527) {
            $add(self::MAX_UDP_PAYLOAD_SIZE, VarInt::encode($this->maxUdpPayloadSize));
        }

        if ($this->initialMaxData > 0) {
            $add(self::INITIAL_MAX_DATA, VarInt::encode($this->initialMaxData));
        }

        if ($this->initialMaxStreamDataBidiLocal > 0) {
            $add(self::INITIAL_MAX_STREAM_DATA_BIDI_LOCAL, VarInt::encode($this->initialMaxStreamDataBidiLocal));
        }

        if ($this->initialMaxStreamDataBidiRemote > 0) {
            $add(self::INITIAL_MAX_STREAM_DATA_BIDI_REMOTE, VarInt::encode($this->initialMaxStreamDataBidiRemote));
        }

        if ($this->initialMaxStreamDataUni > 0) {
            $add(self::INITIAL_MAX_STREAM_DATA_UNI, VarInt::encode($this->initialMaxStreamDataUni));
        }

        if ($this->initialMaxStreamsBidi > 0) {
            $add(self::INITIAL_MAX_STREAMS_BIDI, VarInt::encode($this->initialMaxStreamsBidi));
        }

        if ($this->initialMaxStreamsUni > 0) {
            $add(self::INITIAL_MAX_STREAMS_UNI, VarInt::encode($this->initialMaxStreamsUni));
        }

        if ($this->ackDelayExponent !== 3) {
            $add(self::ACK_DELAY_EXPONENT, VarInt::encode($this->ackDelayExponent));
        }

        if ($this->maxAckDelay !== 25) {
            $add(self::MAX_ACK_DELAY, VarInt::encode($this->maxAckDelay));
        }

        if ($this->disableActiveMigration) {
            $add(self::DISABLE_ACTIVE_MIGRATION, '');
        }

        if ($this->activeConnectionIdLimit !== 2) {
            $add(self::ACTIVE_CONNECTION_ID_LIMIT, VarInt::encode($this->activeConnectionIdLimit));
        }

        if ($this->initialSourceConnectionId !== null) {
            $add(self::INITIAL_SOURCE_CONNECTION_ID, $this->initialSourceConnectionId->bytes);
        }

        if ($this->retrySourceConnectionId !== null) {
            $add(self::RETRY_SOURCE_CONNECTION_ID, $this->retrySourceConnectionId->bytes);
        }

        if ($this->resetStreamAt) {
            $add(self::RESET_STREAM_AT, '');
        }

        if ($this->maxDatagramFrameSize !== null) {
            $add(self::MAX_DATAGRAM_FRAME_SIZE, VarInt::encode($this->maxDatagramFrameSize));
        }

        \usort($parameters, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $bytes = '';

        foreach ($parameters as [$id, $value]) {
            $bytes .= VarInt::encode($id) . VarInt::encode(\strlen($value)) . $value;
        }

        return $bytes;
    }

    public static function decode(string $data): self
    {
        $parameters = new self();
        $offset = 0;
        $length = \strlen($data);
        $seen = [];

        while ($offset < $length) {
            $id = VarInt::decode($data, $offset);
            $valueLength = VarInt::decode($data, $offset);

            if ($offset + $valueLength > $length) {
                throw new QuicException('Truncated QUIC transport parameter');
            }

            if (isset($seen[$id])) {
                throw new QuicException('Duplicate QUIC transport parameter: ' . $id);
            }

            $seen[$id] = true;
            $value = \substr($data, $offset, $valueLength);
            $offset += $valueLength;

            switch ($id) {
                case self::ORIGINAL_DESTINATION_CONNECTION_ID:
                    $parameters->originalDestinationConnectionId = new ConnectionId($value);
                    break;
                case self::MAX_IDLE_TIMEOUT:
                    $parameters->maxIdleTimeout = self::decodeVarIntParameter($value, $id);
                    break;
                case self::STATELESS_RESET_TOKEN:
                    if (\strlen($value) !== 16) {
                        throw new QuicException('Stateless reset token must be 16 bytes');
                    }
                    $parameters->statelessResetToken = $value;
                    break;
                case self::MAX_UDP_PAYLOAD_SIZE:
                    $parameters->maxUdpPayloadSize = self::decodeVarIntParameter($value, $id);
                    break;
                case self::INITIAL_MAX_DATA:
                    $parameters->initialMaxData = self::decodeVarIntParameter($value, $id);
                    break;
                case self::INITIAL_MAX_STREAM_DATA_BIDI_LOCAL:
                    $parameters->initialMaxStreamDataBidiLocal = self::decodeVarIntParameter($value, $id);
                    break;
                case self::INITIAL_MAX_STREAM_DATA_BIDI_REMOTE:
                    $parameters->initialMaxStreamDataBidiRemote = self::decodeVarIntParameter($value, $id);
                    break;
                case self::INITIAL_MAX_STREAM_DATA_UNI:
                    $parameters->initialMaxStreamDataUni = self::decodeVarIntParameter($value, $id);
                    break;
                case self::INITIAL_MAX_STREAMS_BIDI:
                    $parameters->initialMaxStreamsBidi = self::decodeVarIntParameter($value, $id);
                    break;
                case self::INITIAL_MAX_STREAMS_UNI:
                    $parameters->initialMaxStreamsUni = self::decodeVarIntParameter($value, $id);
                    break;
                case self::ACK_DELAY_EXPONENT:
                    $parameters->ackDelayExponent = self::decodeVarIntParameter($value, $id);
                    break;
                case self::MAX_ACK_DELAY:
                    $parameters->maxAckDelay = self::decodeVarIntParameter($value, $id);
                    break;
                case self::DISABLE_ACTIVE_MIGRATION:
                    if ($value !== '') {
                        throw new QuicException('disable_active_migration must be empty');
                    }
                    $parameters->disableActiveMigration = true;
                    break;
                case self::ACTIVE_CONNECTION_ID_LIMIT:
                    $parameters->activeConnectionIdLimit = self::decodeVarIntParameter($value, $id);
                    break;
                case self::INITIAL_SOURCE_CONNECTION_ID:
                    $parameters->initialSourceConnectionId = new ConnectionId($value);
                    break;
                case self::RETRY_SOURCE_CONNECTION_ID:
                    $parameters->retrySourceConnectionId = new ConnectionId($value);
                    break;
                case self::MAX_DATAGRAM_FRAME_SIZE:
                    $parameters->maxDatagramFrameSize = self::decodeVarIntParameter($value, $id);
                    break;
                case self::RESET_STREAM_AT:
                    if ($value !== '') {
                        throw new QuicException('reset_stream_at must be empty');
                    }
                    $parameters->resetStreamAt = true;
                    break;
                default:
                    break;
            }
        }

        return $parameters;
    }

    public static function defaults(?ConnectionId $initialSourceConnectionId = null): self
    {
        return new self(
            initialMaxData: 1_048_576,
            initialMaxStreamDataBidiLocal: 1_048_576,
            initialMaxStreamDataBidiRemote: 1_048_576,
            initialMaxStreamDataUni: 1_048_576,
            initialMaxStreamsBidi: 100,
            initialMaxStreamsUni: 100,
            initialSourceConnectionId: $initialSourceConnectionId,
            maxDatagramFrameSize: 65_527,
            resetStreamAt: true,
        );
    }

    private static function decodeVarIntParameter(string $value, int $id): int
    {
        $offset = 0;
        $decoded = VarInt::decode($value, $offset);

        if ($offset !== \strlen($value)) {
            throw new QuicException('Invalid varint transport parameter: ' . $id);
        }

        return $decoded;
    }

    private function validate(): void
    {
        if ($this->statelessResetToken !== null && \strlen($this->statelessResetToken) !== 16) {
            throw new InvalidArgumentException('Stateless reset token must be 16 bytes');
        }

        foreach ([
            $this->maxIdleTimeout,
            $this->maxUdpPayloadSize,
            $this->initialMaxData,
            $this->initialMaxStreamDataBidiLocal,
            $this->initialMaxStreamDataBidiRemote,
            $this->initialMaxStreamDataUni,
            $this->initialMaxStreamsBidi,
            $this->initialMaxStreamsUni,
            $this->ackDelayExponent,
            $this->maxAckDelay,
            $this->activeConnectionIdLimit,
        ] as $value) {
            if ($value < 0 || $value > VarInt::MAX) {
                throw new InvalidArgumentException('QUIC transport parameter value is out of range');
            }
        }

        if ($this->ackDelayExponent > 20) {
            throw new InvalidArgumentException('ack_delay_exponent must not exceed 20');
        }

        if ($this->maxAckDelay > 0x3FFF) {
            throw new InvalidArgumentException('max_ack_delay must be less than 2^14 ms');
        }

        if ($this->maxDatagramFrameSize !== null && ($this->maxDatagramFrameSize < 0 || $this->maxDatagramFrameSize > VarInt::MAX)) {
            throw new InvalidArgumentException('max_datagram_frame_size is out of range');
        }
    }
}
