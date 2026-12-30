<?php

declare(strict_types=1);

namespace Renesans\Http2\Connection;

use InvalidArgumentException;
use Renesans\Http2\ErrorCode;
use Renesans\Http2\Exception\CompressionException;
use Renesans\Http2\Exception\FrameSizeException;
use Renesans\Http2\Exception\Http2Exception;
use Renesans\Http2\Exception\ProtocolException;
use Renesans\Http2\Flags;
use Renesans\Http2\Frame;
use Renesans\Http2\FrameType;
use Renesans\Http2\Ping;
use Renesans\Http2\WindowUpdate;
use Throwable;

/**
 * Shared frame validation and error mapping helpers.
 */
final class FrameValidator
{
    public const int MAX_PRIORITY_WEIGHT = 256;
    public const int MIN_PRIORITY_WEIGHT = 1;

    public static function requireStreamZero(int $streamId, string $frameName): void
    {
        if ($streamId !== 0) {
            throw ConnectionError::connection(
                ErrorCode::PROTOCOL_ERROR,
                $frameName . ' frame must be on stream 0',
            );
        }
    }

    public static function requireNonZeroStreamId(int $streamId, string $frameName): void
    {
        if ($streamId === 0) {
            throw ConnectionError::connection(
                ErrorCode::PROTOCOL_ERROR,
                $frameName . ' frame must not be on stream 0',
            );
        }
    }

    public static function requirePayloadSize(string $payload, int $size, string $frameName): void
    {
        if (\strlen($payload) !== $size) {
            throw ConnectionError::connection(
                ErrorCode::FRAME_SIZE_ERROR,
                \sprintf('%s payload must be %d bytes', $frameName, $size),
            );
        }
    }

    /**
     * @return array{opaqueData: string, ack: bool}
     */
    public static function decodePing(Frame $frame): array
    {
        if (!$frame->is(FrameType::PING)) {
            throw ConnectionError::connection(ErrorCode::PROTOCOL_ERROR, 'Expected PING frame');
        }

        self::requireStreamZero($frame->streamId, 'PING');
        self::requirePayloadSize($frame->payload, Ping::PAYLOAD_SIZE, 'PING');

        return [
            'opaqueData' => $frame->payload,
            'ack' => $frame->hasFlag(Flags::ACK),
        ];
    }

    public static function decodeRstStream(Frame $frame): int
    {
        if (!$frame->is(FrameType::RST_STREAM)) {
            throw ConnectionError::connection(ErrorCode::PROTOCOL_ERROR, 'Expected RST_STREAM frame');
        }

        self::requireNonZeroStreamId($frame->streamId, 'RST_STREAM');
        self::requirePayloadSize($frame->payload, 4, 'RST_STREAM');
        $value = \unpack('Ncode', $frame->payload);

        if ($value === false) {
            throw ConnectionError::connection(
                ErrorCode::PROTOCOL_ERROR,
                'Unable to decode RST_STREAM error code',
            );
        }

        return (int) $value['code'];
    }

    /**
     * @return array{lastStreamId: int, errorCode: int, debugData: string}
     */
    public static function decodeGoAway(Frame $frame): array
    {
        if (!$frame->is(FrameType::GOAWAY)) {
            throw ConnectionError::connection(ErrorCode::PROTOCOL_ERROR, 'Expected GOAWAY frame');
        }

        self::requireStreamZero($frame->streamId, 'GOAWAY');

        if (\strlen($frame->payload) < 8) {
            throw ConnectionError::connection(
                ErrorCode::FRAME_SIZE_ERROR,
                'GOAWAY payload must be at least 8 bytes',
            );
        }

        $value = \unpack('NlastStreamId/NerrorCode', $frame->payload);

        if ($value === false) {
            throw ConnectionError::connection(ErrorCode::PROTOCOL_ERROR, 'Unable to decode GOAWAY payload');
        }

        return [
            'lastStreamId' => ((int) $value['lastStreamId']) & Frame::MAX_STREAM_ID,
            'errorCode' => (int) $value['errorCode'],
            'debugData' => \substr($frame->payload, 8),
        ];
    }

    public static function decodeWindowUpdateIncrement(int $streamId, string $payload): int
    {
        if (\strlen($payload) !== 4) {
            throw ConnectionError::connection(
                ErrorCode::FRAME_SIZE_ERROR,
                'WINDOW_UPDATE payload must be 4 bytes',
            );
        }

        $value = \unpack('Nincrement', $payload);

        if ($value === false) {
            throw ConnectionError::connection(
                ErrorCode::PROTOCOL_ERROR,
                'Unable to decode WINDOW_UPDATE increment',
            );
        }

        $increment = ((int) $value['increment']) & WindowUpdate::MAX_INCREMENT;

        if ($increment === 0) {
            if ($streamId === 0) {
                throw ConnectionError::connection(
                    ErrorCode::PROTOCOL_ERROR,
                    'Invalid WINDOW_UPDATE increment: must not be zero',
                );
            }

            throw ConnectionError::stream(
                $streamId,
                ErrorCode::PROTOCOL_ERROR,
                'Invalid WINDOW_UPDATE increment: must not be zero',
            );
        }

        return $increment;
    }

    public static function extractDataPayload(int $flags, string $payload): string
    {
        if (($flags & Flags::PADDED) === 0) {
            return $payload;
        }

        $length = \strlen($payload);

        if ($length < 1) {
            throw ConnectionError::connection(ErrorCode::PROTOCOL_ERROR, 'Missing DATA padding length');
        }

        $padding = \ord($payload[0]);
        $offset = 1;

        if ($padding > $length - $offset) {
            throw ConnectionError::connection(ErrorCode::PROTOCOL_ERROR, 'Invalid DATA padding');
        }

        if ($padding === 0) {
            return \substr($payload, $offset);
        }

        return \substr($payload, $offset, $length - $offset - $padding);
    }

    /**
     * @return array{dependency: int, weight: int, exclusive: bool}
     */
    public static function decodePriorityPayload(string $payload, int $streamId, bool $rejectSelfDependency = true): array
    {
        if (\strlen($payload) !== 5) {
            throw new ConnectionError(
                ErrorCode::FRAME_SIZE_ERROR,
                'PRIORITY payload must be 5 bytes',
                $streamId,
            );
        }

        $unpacked = \unpack('Ndependency/Cweight', $payload);

        if ($unpacked === false) {
            throw new ConnectionError(
                ErrorCode::PROTOCOL_ERROR,
                'Unable to decode PRIORITY payload',
                $streamId,
            );
        }

        $rawDependency = (int) $unpacked['dependency'];
        $dependency = $rawDependency & Frame::MAX_STREAM_ID;

        if ($rejectSelfDependency && $dependency === $streamId) {
            throw ConnectionError::stream($streamId, ErrorCode::PROTOCOL_ERROR, 'Stream cannot depend on itself');
        }

        return [
            'dependency' => $dependency,
            'weight' => ((int) $unpacked['weight']) + 1,
            'exclusive' => ($rawDependency & 0x80000000) !== 0,
        ];
    }

    /**
     * @return array{dependency: int, weight: int, exclusive: bool}|null
     */
    public static function decodeHeadersPriority(int $flags, string $payload, int $streamId): ?array
    {
        if (($flags & Flags::PADDED) !== 0) {
            if (\strlen($payload) < 1) {
                throw ConnectionError::connection(ErrorCode::PROTOCOL_ERROR, 'Missing HEADERS padding length');
            }

            $payload = \substr($payload, 1);
        }

        if (($flags & Flags::PRIORITY) === 0) {
            return null;
        }

        if (\strlen($payload) < 5) {
            throw ConnectionError::connection(ErrorCode::PROTOCOL_ERROR, 'Truncated HEADERS priority fields');
        }

        return self::decodePriorityPayload(\substr($payload, 0, 5), $streamId);
    }

    public static function encodePriorityPayload(
        int $streamId,
        int $streamDependency,
        int $weight,
        bool $exclusive = false,
    ): string {
        if ($streamId < 1 || $streamId > Frame::MAX_STREAM_ID) {
            throw new InvalidArgumentException('PRIORITY stream ID must be in range 1..2147483647');
        }

        if ($streamDependency < 0 || $streamDependency > Frame::MAX_STREAM_ID || $streamDependency === $streamId) {
            throw new InvalidArgumentException('Invalid PRIORITY stream dependency');
        }

        if ($weight < self::MIN_PRIORITY_WEIGHT || $weight > self::MAX_PRIORITY_WEIGHT) {
            throw new InvalidArgumentException('PRIORITY weight must be in range 1..256');
        }

        $dependency = $streamDependency | ($exclusive ? 0x80000000 : 0);

        return \pack('NC', $dependency, $weight - 1);
    }

    public static function mapException(Throwable $error, ErrorCode $fallback = ErrorCode::INTERNAL_ERROR): ErrorCode
    {
        if ($error instanceof ConnectionError) {
            return $error->errorCode;
        }

        if ($error instanceof FrameSizeException) {
            return ErrorCode::FRAME_SIZE_ERROR;
        }

        if ($error instanceof CompressionException) {
            return ErrorCode::COMPRESSION_ERROR;
        }

        if ($error instanceof ProtocolException || $error instanceof Http2Exception) {
            return ErrorCode::PROTOCOL_ERROR;
        }

        return $fallback;
    }
}
