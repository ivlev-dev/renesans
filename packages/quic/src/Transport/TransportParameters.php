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

    private static ?self $defaultsTemplate = null;

    private static ?self $blankTemplate = null;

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
        $bytes = '';

        if ($this->originalDestinationConnectionId !== null) {
            $value = $this->originalDestinationConnectionId->bytes;
            $bytes .= \pack('C', self::ORIGINAL_DESTINATION_CONNECTION_ID) . \pack('C', \strlen($value)) . $value;
        }

        if ($this->maxIdleTimeout > 0) {
            $value = VarInt::encode($this->maxIdleTimeout);
            $bytes .= \pack('C', self::MAX_IDLE_TIMEOUT) . \pack('C', \strlen($value)) . $value;
        }

        if ($this->statelessResetToken !== null) {
            $value = $this->statelessResetToken;
            $bytes .= \pack('C', self::STATELESS_RESET_TOKEN) . \pack('C', \strlen($value)) . $value;
        }

        if ($this->maxUdpPayloadSize !== 65527) {
            $value = VarInt::encode($this->maxUdpPayloadSize);
            $bytes .= \pack('C', self::MAX_UDP_PAYLOAD_SIZE) . \pack('C', \strlen($value)) . $value;
        }

        if ($this->initialMaxData > 0) {
            $value = VarInt::encode($this->initialMaxData);
            $bytes .= \pack('C', self::INITIAL_MAX_DATA) . \pack('C', \strlen($value)) . $value;
        }

        if ($this->initialMaxStreamDataBidiLocal > 0) {
            $value = VarInt::encode($this->initialMaxStreamDataBidiLocal);
            $bytes .= \pack('C', self::INITIAL_MAX_STREAM_DATA_BIDI_LOCAL) . \pack('C', \strlen($value)) . $value;
        }

        if ($this->initialMaxStreamDataBidiRemote > 0) {
            $value = VarInt::encode($this->initialMaxStreamDataBidiRemote);
            $bytes .= \pack('C', self::INITIAL_MAX_STREAM_DATA_BIDI_REMOTE) . \pack('C', \strlen($value)) . $value;
        }

        if ($this->initialMaxStreamDataUni > 0) {
            $value = VarInt::encode($this->initialMaxStreamDataUni);
            $bytes .= \pack('C', self::INITIAL_MAX_STREAM_DATA_UNI) . \pack('C', \strlen($value)) . $value;
        }

        if ($this->initialMaxStreamsBidi > 0) {
            $value = VarInt::encode($this->initialMaxStreamsBidi);
            $bytes .= \pack('C', self::INITIAL_MAX_STREAMS_BIDI) . \pack('C', \strlen($value)) . $value;
        }

        if ($this->initialMaxStreamsUni > 0) {
            $value = VarInt::encode($this->initialMaxStreamsUni);
            $bytes .= \pack('C', self::INITIAL_MAX_STREAMS_UNI) . \pack('C', \strlen($value)) . $value;
        }

        if ($this->ackDelayExponent !== 3) {
            $value = VarInt::encode($this->ackDelayExponent);
            $bytes .= \pack('C', self::ACK_DELAY_EXPONENT) . \pack('C', \strlen($value)) . $value;
        }

        if ($this->maxAckDelay !== 25) {
            $value = VarInt::encode($this->maxAckDelay);
            $bytes .= \pack('C', self::MAX_ACK_DELAY) . \pack('C', \strlen($value)) . $value;
        }

        if ($this->disableActiveMigration) {
            $bytes .= \pack('C', self::DISABLE_ACTIVE_MIGRATION) . "\x00";
        }

        if ($this->activeConnectionIdLimit !== 2) {
            $value = VarInt::encode($this->activeConnectionIdLimit);
            $bytes .= \pack('C', self::ACTIVE_CONNECTION_ID_LIMIT) . \pack('C', \strlen($value)) . $value;
        }

        if ($this->initialSourceConnectionId !== null) {
            $value = $this->initialSourceConnectionId->bytes;
            $bytes .= \pack('C', self::INITIAL_SOURCE_CONNECTION_ID) . \pack('C', \strlen($value)) . $value;
        }

        if ($this->retrySourceConnectionId !== null) {
            $value = $this->retrySourceConnectionId->bytes;
            $bytes .= \pack('C', self::RETRY_SOURCE_CONNECTION_ID) . \pack('C', \strlen($value)) . $value;
        }

        if ($this->resetStreamAt) {
            $bytes .= \pack('C', self::RESET_STREAM_AT) . "\x00";
        }

        if ($this->maxDatagramFrameSize !== null) {
            $value = VarInt::encode($this->maxDatagramFrameSize);
            $bytes .= \pack('C', self::MAX_DATAGRAM_FRAME_SIZE) . \pack('C', \strlen($value)) . $value;
        }

        return $bytes;
    }

    public static function decode(string $data, ?string $role = null): self
    {
        if ($role !== null && $role !== 'client' && $role !== 'server') {
            throw new InvalidArgumentException('Transport parameters role must be client or server');
        }

        try {
            $parameters = self::decodeParameters($data);

            if ($role === 'client' && (
                $parameters->originalDestinationConnectionId !== null
                || $parameters->retrySourceConnectionId !== null
                || $parameters->statelessResetToken !== null
            )) {
                throw new QuicException('Client transport parameters contain server-only parameters', 0x08);
            }

            $parameters->validate();

            return $parameters;
        } catch (InvalidArgumentException $exception) {
            throw new QuicException($exception->getMessage(), 0x08);
        }
    }

    private static function decodeParameters(string $data): self
    {
        $parameters = clone (self::$blankTemplate ??= new self());
        $offset = 0;
        $length = \strlen($data);
        $seenMask = 0;
        $seenHigh = [];

        while ($offset < $length) {
            $first = \ord($data[$offset]);

            if ($first < 0x40) {
                $id = $first;
                $offset++;
            } else {
                $id = VarInt::decode($data, $offset);
            }

            if ($offset >= $length) {
                throw new QuicException('Truncated QUIC varint');
            }

            $first = \ord($data[$offset]);

            if ($first < 0x40) {
                $valueLength = $first;
                $offset++;
            } else {
                $valueLength = VarInt::decode($data, $offset);
            }

            if ($offset + $valueLength > $length) {
                throw new QuicException('Truncated QUIC transport parameter');
            }

            if ($id < 64) {
                $bit = 1 << $id;

                if (($seenMask & $bit) !== 0) {
                    throw new QuicException('Duplicate QUIC transport parameter: ' . $id);
                }

                $seenMask |= $bit;
            } else {
                if (isset($seenHigh[$id])) {
                    throw new QuicException('Duplicate QUIC transport parameter: ' . $id);
                }

                $seenHigh[$id] = true;
            }

            $valueEnd = $offset + $valueLength;

            switch ($id) {
                case self::ORIGINAL_DESTINATION_CONNECTION_ID:
                    if ($valueLength > ConnectionId::MAX_LENGTH) {
                        throw new QuicException('QUIC connection ID exceeds 20 bytes', 0x08);
                    }
                    $parameters->originalDestinationConnectionId = new ConnectionId(\substr($data, $offset, $valueLength));
                    break;
                case self::MAX_IDLE_TIMEOUT:
                    $parameters->maxIdleTimeout = self::decodeVarIntParameterAt($data, $offset, $valueEnd, $id);
                    break;
                case self::STATELESS_RESET_TOKEN:
                    if ($valueLength !== 16) {
                        throw new QuicException('Stateless reset token must be 16 bytes');
                    }
                    $parameters->statelessResetToken = \substr($data, $offset, 16);
                    break;
                case self::MAX_UDP_PAYLOAD_SIZE:
                    $parameters->maxUdpPayloadSize = self::decodeVarIntParameterAt($data, $offset, $valueEnd, $id);
                    break;
                case self::INITIAL_MAX_DATA:
                    $parameters->initialMaxData = self::decodeVarIntParameterAt($data, $offset, $valueEnd, $id);
                    break;
                case self::INITIAL_MAX_STREAM_DATA_BIDI_LOCAL:
                    $parameters->initialMaxStreamDataBidiLocal = self::decodeVarIntParameterAt($data, $offset, $valueEnd, $id);
                    break;
                case self::INITIAL_MAX_STREAM_DATA_BIDI_REMOTE:
                    $parameters->initialMaxStreamDataBidiRemote = self::decodeVarIntParameterAt($data, $offset, $valueEnd, $id);
                    break;
                case self::INITIAL_MAX_STREAM_DATA_UNI:
                    $parameters->initialMaxStreamDataUni = self::decodeVarIntParameterAt($data, $offset, $valueEnd, $id);
                    break;
                case self::INITIAL_MAX_STREAMS_BIDI:
                    $parameters->initialMaxStreamsBidi = self::decodeVarIntParameterAt($data, $offset, $valueEnd, $id);
                    break;
                case self::INITIAL_MAX_STREAMS_UNI:
                    $parameters->initialMaxStreamsUni = self::decodeVarIntParameterAt($data, $offset, $valueEnd, $id);
                    break;
                case self::ACK_DELAY_EXPONENT:
                    $parameters->ackDelayExponent = self::decodeVarIntParameterAt($data, $offset, $valueEnd, $id);
                    break;
                case self::MAX_ACK_DELAY:
                    $parameters->maxAckDelay = self::decodeVarIntParameterAt($data, $offset, $valueEnd, $id);
                    break;
                case self::DISABLE_ACTIVE_MIGRATION:
                    if ($valueLength !== 0) {
                        throw new QuicException('disable_active_migration must be empty');
                    }
                    $parameters->disableActiveMigration = true;
                    break;
                case self::ACTIVE_CONNECTION_ID_LIMIT:
                    $parameters->activeConnectionIdLimit = self::decodeVarIntParameterAt($data, $offset, $valueEnd, $id);
                    break;
                case self::INITIAL_SOURCE_CONNECTION_ID:
                    if ($valueLength > ConnectionId::MAX_LENGTH) {
                        throw new QuicException('QUIC connection ID exceeds 20 bytes', 0x08);
                    }
                    $parameters->initialSourceConnectionId = new ConnectionId(\substr($data, $offset, $valueLength));
                    break;
                case self::RETRY_SOURCE_CONNECTION_ID:
                    if ($valueLength > ConnectionId::MAX_LENGTH) {
                        throw new QuicException('QUIC connection ID exceeds 20 bytes', 0x08);
                    }
                    $parameters->retrySourceConnectionId = new ConnectionId(\substr($data, $offset, $valueLength));
                    break;
                case self::MAX_DATAGRAM_FRAME_SIZE:
                    $parameters->maxDatagramFrameSize = self::decodeVarIntParameterAt($data, $offset, $valueEnd, $id);
                    break;
                case self::RESET_STREAM_AT:
                    if ($valueLength !== 0) {
                        throw new QuicException('reset_stream_at must be empty');
                    }
                    $parameters->resetStreamAt = true;
                    break;
                default:
                    break;
            }

            $offset = $valueEnd;
        }

        return $parameters;
    }

    public static function defaults(?ConnectionId $initialSourceConnectionId = null): self
    {
        $template = self::$defaultsTemplate ??= new self(
            initialMaxData: 1_048_576,
            initialMaxStreamDataBidiLocal: 1_048_576,
            initialMaxStreamDataBidiRemote: 1_048_576,
            initialMaxStreamDataUni: 1_048_576,
            initialMaxStreamsBidi: 100,
            initialMaxStreamsUni: 100,
            maxDatagramFrameSize: 65_527,
            resetStreamAt: true,
        );

        $parameters = clone $template;
        $parameters->initialSourceConnectionId = $initialSourceConnectionId;

        return $parameters;
    }

    private static function decodeVarIntParameterAt(string $data, int $offset, int $end, int $id): int
    {
        $first = \ord($data[$offset]);
        $prefix = $first >> 6;
        $valueLength = $end - $offset;

        if ($prefix === 0) {
            if ($valueLength !== 1) {
                throw new QuicException('Invalid varint transport parameter: ' . $id);
            }

            return $first;
        }

        if ($prefix === 1) {
            if ($valueLength !== 2) {
                throw new QuicException($valueLength < 2 ? 'Truncated QUIC varint' : 'Invalid varint transport parameter: ' . $id);
            }

            return (($first & 0x3F) << 8) | \ord($data[$offset + 1]);
        }

        if ($prefix === 2) {
            if ($valueLength !== 4) {
                throw new QuicException($valueLength < 4 ? 'Truncated QUIC varint' : 'Invalid varint transport parameter: ' . $id);
            }

            /** @var array{1: int} $unpacked */
            $unpacked = \unpack('N', $data, $offset);

            return $unpacked[1] & 0x3FFF_FFFF;
        }

        if ($valueLength !== 8) {
            throw new QuicException($valueLength < 8 ? 'Truncated QUIC varint' : 'Invalid varint transport parameter: ' . $id);
        }

        /** @var array{1: int} $unpacked */
        $unpacked = \unpack('J', $data, $offset);

        return $unpacked[1] & 0x3FFF_FFFF_FFFF_FFFF;
    }

    private function validate(): void
    {
        if ($this->statelessResetToken !== null && \strlen($this->statelessResetToken) !== 16) {
            throw new InvalidArgumentException('Stateless reset token must be 16 bytes');
        }

        if ($this->maxUdpPayloadSize < 1200) {
            throw new InvalidArgumentException('max_udp_payload_size must be at least 1200');
        }

        if ($this->activeConnectionIdLimit < 2) {
            throw new InvalidArgumentException('active_connection_id_limit must be at least 2');
        }

        if ($this->initialMaxStreamsBidi > 1_152_921_504_606_846_976
            || $this->initialMaxStreamsUni > 1_152_921_504_606_846_976) {
            throw new InvalidArgumentException('initial_max_streams must not exceed 2^60');
        }

        if ($this->maxIdleTimeout < 0 || $this->maxIdleTimeout > VarInt::MAX
            || $this->maxUdpPayloadSize > VarInt::MAX
            || $this->initialMaxData < 0 || $this->initialMaxData > VarInt::MAX
            || $this->initialMaxStreamDataBidiLocal < 0 || $this->initialMaxStreamDataBidiLocal > VarInt::MAX
            || $this->initialMaxStreamDataBidiRemote < 0 || $this->initialMaxStreamDataBidiRemote > VarInt::MAX
            || $this->initialMaxStreamDataUni < 0 || $this->initialMaxStreamDataUni > VarInt::MAX
            || $this->initialMaxStreamsBidi < 0
            || $this->initialMaxStreamsUni < 0
            || $this->ackDelayExponent < 0 || $this->ackDelayExponent > VarInt::MAX
            || $this->maxAckDelay < 0 || $this->maxAckDelay > VarInt::MAX
            || $this->activeConnectionIdLimit > VarInt::MAX
        ) {
            throw new InvalidArgumentException('QUIC transport parameter value is out of range');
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
