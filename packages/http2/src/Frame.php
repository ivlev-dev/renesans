<?php

declare(strict_types=1);

namespace Renesans\Http2;

use InvalidArgumentException;

final class Frame
{
    public const int MAX_TYPE = 0xFF;
    public const int MAX_FLAGS = 0xFF;
    public const int MAX_STREAM_ID = 0x7FFFFFFF;
    public const int MAX_PAYLOAD_LENGTH = 0xFFFFFF;

    public function __construct(
        public readonly int $type,
        public readonly int $flags,
        public readonly int $streamId,
        public readonly string $payload,
    ) {
        if ($type < 0 || $type > self::MAX_TYPE) {
            throw new InvalidArgumentException('Frame type must be in range 0..255');
        }
        if ($flags < 0 || $flags > self::MAX_FLAGS) {
            throw new InvalidArgumentException('Frame flags must be in range 0..255');
        }
        if ($streamId < 0 || $streamId > self::MAX_STREAM_ID) {
            throw new InvalidArgumentException('Stream ID must be in range 0..2147483647');
        }
        if (strlen($payload) > self::MAX_PAYLOAD_LENGTH) {
            throw new InvalidArgumentException('Frame payload exceeds 24-bit length limit');
        }
    }

    public function is(FrameType $type): bool
    {
        return $this->type === $type->value;
    }

    public function hasFlag(int $flag): bool
    {
        return ($this->flags & $flag) !== 0;
    }

    public function getFrameType(): ?FrameType
    {
        return FrameType::tryFrom($this->type);
    }

    public static function data(int $streamId, string $payload, bool $endStream = false): self
    {
        return new self(FrameType::DATA->value, $endStream ? Flags::END_STREAM : 0, $streamId, $payload);
    }

    public static function headers(
        int $streamId,
        string $payload,
        int $flags = 0,
    ): self {
        return new self(FrameType::HEADERS->value, $flags, $streamId, $payload);
    }

    public static function pushPromise(
        int $streamId,
        int $promisedStreamId,
        string $payload = '',
        int $flags = 0,
    ): self {
        if ($promisedStreamId < 2 || $promisedStreamId > self::MAX_STREAM_ID || ($promisedStreamId % 2) !== 0) {
            throw new InvalidArgumentException('Promised stream ID must be a positive even stream ID');
        }

        return new self(
            FrameType::PUSH_PROMISE->value,
            $flags,
            $streamId,
            pack('N', $promisedStreamId) . $payload,
        );
    }

    public static function settings(string $payload = '', bool $ack = false): self
    {
        return new self(FrameType::SETTINGS->value, $ack ? Flags::ACK : 0, 0, $payload);
    }

    public static function ping(string $opaqueData, bool $ack = false): self
    {
        return new self(FrameType::PING->value, $ack ? Flags::ACK : 0, 0, $opaqueData);
    }

    public static function goAway(string $payload = ''): self
    {
        return new self(FrameType::GOAWAY->value, 0, 0, $payload);
    }

    public static function rstStream(int $streamId, string $payload): self
    {
        return new self(FrameType::RST_STREAM->value, 0, $streamId, $payload);
    }

    public static function windowUpdate(int $streamId, string $payload): self
    {
        return new self(FrameType::WINDOW_UPDATE->value, 0, $streamId, $payload);
    }
}
