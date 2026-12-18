<?php

declare(strict_types=1);

namespace Renesans\Http2;

use InvalidArgumentException;
use Renesans\Http2\Exception\ProtocolException;

final class GoAway
{
    private const int MAX_ERROR_CODE = 0xFFFFFFFF;
    private const int MIN_PAYLOAD_SIZE = 8;

    public static function encode(int $lastStreamId, ErrorCode|int $errorCode, string $debugData = ''): Frame
    {
        if ($lastStreamId < 0 || $lastStreamId > Frame::MAX_STREAM_ID) {
            throw new InvalidArgumentException('GOAWAY last stream ID must be in range 0..2147483647');
        }
        $code = $errorCode instanceof ErrorCode ? $errorCode->value : $errorCode;
        if ($code < 0 || $code > self::MAX_ERROR_CODE) {
            throw new InvalidArgumentException('Error code must be in range 0..4294967295');
        }
        if (strlen($debugData) > Frame::MAX_PAYLOAD_LENGTH - self::MIN_PAYLOAD_SIZE) {
            throw new InvalidArgumentException('GOAWAY debug data is too long');
        }

        return Frame::goAway(pack('NN', $lastStreamId, $code) . $debugData);
    }

    /**
     * @return array{lastStreamId: int, errorCode: int, debugData: string}
     */
    public static function decode(Frame $frame): array
    {
        if (!$frame->is(FrameType::GOAWAY)) {
            throw new ProtocolException('Expected GOAWAY frame');
        }
        if ($frame->streamId !== 0) {
            throw new ProtocolException('GOAWAY frame must be on stream 0');
        }
        if (strlen($frame->payload) < self::MIN_PAYLOAD_SIZE) {
            throw new ProtocolException('GOAWAY payload must be at least 8 bytes');
        }
        $value = unpack('NlastStreamId/NerrorCode', $frame->payload);
        if ($value === false) {
            throw new ProtocolException('Unable to decode GOAWAY payload');
        }

        return [
            'lastStreamId' => $value['lastStreamId'] & Frame::MAX_STREAM_ID,
            'errorCode' => $value['errorCode'],
            'debugData' => substr($frame->payload, self::MIN_PAYLOAD_SIZE),
        ];
    }
}
