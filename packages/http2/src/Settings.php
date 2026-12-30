<?php

declare(strict_types=1);

namespace Renesans\Http2;

use InvalidArgumentException;
use Renesans\Http2\Exception\FrameSizeException;
use Renesans\Http2\Exception\ProtocolException;

final class Settings
{
    public const int HEADER_TABLE_SIZE = 1;
    public const int ENABLE_PUSH = 2;
    public const int MAX_CONCURRENT_STREAMS = 3;
    public const int INITIAL_WINDOW_SIZE = 4;
    public const int MAX_FRAME_SIZE = 5;
    public const int MAX_HEADER_LIST_SIZE = 6;
    public const int UNLIMITED = 0xFFFFFFFF;

    private const int MIN_MAX_FRAME_SIZE = 16384;
    private const int MAX_UINT32 = 0xFFFFFFFF;
    private const int MAX_WINDOW_SIZE = 0x7FFFFFFF;

    public function __construct(
        public readonly int $headerTableSize = 4096,
        public readonly bool $enablePush = true,
        public readonly int $maxConcurrentStreams = self::UNLIMITED,
        public readonly int $initialWindowSize = 65535,
        public readonly int $maxFrameSize = self::MIN_MAX_FRAME_SIZE,
        public readonly int $maxHeaderListSize = 0,
    ) {
        if ($headerTableSize < 0 || $headerTableSize > self::MAX_UINT32) {
            throw new InvalidArgumentException('HEADER_TABLE_SIZE must be in range 0..4294967295');
        }
        if ($maxConcurrentStreams < 0 || $maxConcurrentStreams > self::MAX_UINT32) {
            throw new InvalidArgumentException('MAX_CONCURRENT_STREAMS must be in range 0..4294967295');
        }
        if ($initialWindowSize < 0 || $initialWindowSize > self::MAX_WINDOW_SIZE) {
            throw new InvalidArgumentException('INITIAL_WINDOW_SIZE must be in range 0..2147483647');
        }
        if ($maxFrameSize < self::MIN_MAX_FRAME_SIZE || $maxFrameSize > FrameCodec::MAX_FRAME_SIZE) {
            throw new InvalidArgumentException('MAX_FRAME_SIZE must be in range 16384..16777215');
        }
        if ($maxHeaderListSize < 0 || $maxHeaderListSize > self::MAX_UINT32) {
            throw new InvalidArgumentException('MAX_HEADER_LIST_SIZE must be in range 0..4294967295');
        }
    }

    public static function isAck(Frame $frame): bool
    {
        if (!$frame->is(FrameType::SETTINGS)) {
            throw new ProtocolException('Expected SETTINGS frame');
        }

        return $frame->hasFlag(Flags::ACK);
    }

    public static function fromFrame(Frame $frame): self
    {
        if (!$frame->is(FrameType::SETTINGS)) {
            throw new ProtocolException('Expected SETTINGS frame');
        }
        if ($frame->streamId !== 0) {
            throw new ProtocolException('SETTINGS frame must be on stream 0');
        }
        if ($frame->hasFlag(Flags::ACK)) {
            if ($frame->payload !== '') {
                throw new FrameSizeException('SETTINGS ACK frame must have empty payload');
            }

            throw new ProtocolException('SETTINGS ACK frame does not contain settings');
        }
        $length = strlen($frame->payload);
        if ($length % 6 !== 0) {
            throw new FrameSizeException('SETTINGS payload length must be a multiple of 6');
        }

        $headerTableSize = 4096;
        $enablePush = true;
        $maxConcurrentStreams = self::UNLIMITED;
        $initialWindowSize = 65535;
        $maxFrameSize = self::MIN_MAX_FRAME_SIZE;
        $maxHeaderListSize = 0;

        for ($offset = 0; $offset < $length; $offset += 6) {
            $entry = unpack('nid/Nvalue', $frame->payload, $offset);
            if ($entry === false) {
                throw new ProtocolException('Unable to decode SETTINGS entry');
            }
            $id = $entry['id'];
            $value = $entry['value'];
            switch ($id) {
                case self::HEADER_TABLE_SIZE:
                    $headerTableSize = $value;
                    break;
                case self::ENABLE_PUSH:
                    if ($value !== 0 && $value !== 1) {
                        throw new ProtocolException('ENABLE_PUSH must be 0 or 1');
                    }
                    $enablePush = $value === 1;
                    break;
                case self::MAX_CONCURRENT_STREAMS:
                    $maxConcurrentStreams = $value;
                    break;
                case self::INITIAL_WINDOW_SIZE:
                    if ($value > self::MAX_WINDOW_SIZE) {
                        throw new ProtocolException('INITIAL_WINDOW_SIZE exceeds 2147483647');
                    }
                    $initialWindowSize = $value;
                    break;
                case self::MAX_FRAME_SIZE:
                    if ($value < self::MIN_MAX_FRAME_SIZE || $value > FrameCodec::MAX_FRAME_SIZE) {
                        throw new ProtocolException('MAX_FRAME_SIZE must be in range 16384..16777215');
                    }
                    $maxFrameSize = $value;
                    break;
                case self::MAX_HEADER_LIST_SIZE:
                    $maxHeaderListSize = $value;
                    break;
                default:
                    break;
            }
        }

        return new self(
            $headerTableSize,
            $enablePush,
            $maxConcurrentStreams,
            $initialWindowSize,
            $maxFrameSize,
            $maxHeaderListSize,
        );
    }

    public function toFrame(bool $ack = false): Frame
    {
        if ($ack) {
            return Frame::settings('', true);
        }
        $payload = pack(
            'nNnNnNnNnNnN',
            self::HEADER_TABLE_SIZE,
            $this->headerTableSize,
            self::ENABLE_PUSH,
            $this->enablePush ? 1 : 0,
            self::MAX_CONCURRENT_STREAMS,
            $this->maxConcurrentStreams,
            self::INITIAL_WINDOW_SIZE,
            $this->initialWindowSize,
            self::MAX_FRAME_SIZE,
            $this->maxFrameSize,
            self::MAX_HEADER_LIST_SIZE,
            $this->maxHeaderListSize,
        );

        return Frame::settings($payload);
    }
}
