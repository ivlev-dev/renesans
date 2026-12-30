<?php

declare(strict_types=1);

namespace Renesans\Quic\WebTransport;

use Renesans\Quic\Http3\Http3Exception;

final class WebTransportCapsule
{
    public const int DATAGRAM = 0x00;

    public const int PADDING = 0x190B4D38;
    public const int RESET_STREAM = 0x190B4D39;
    public const int STOP_SENDING = 0x190B4D3A;
    public const int STREAM_FIN = 0x190B4D3B;
    public const int STREAM = 0x190B4D3C;
    public const int MAX_DATA = 0x190B4D3D;
    public const int MAX_STREAM_DATA = 0x190B4D3E;
    public const int MAX_STREAMS_BIDI = 0x190B4D3F;
    public const int MAX_STREAMS_UNI = 0x190B4D40;
    public const int DATA_BLOCKED = 0x190B4D41;
    public const int STREAM_DATA_BLOCKED = 0x190B4D42;
    public const int STREAMS_BLOCKED_BIDI = 0x190B4D43;
    public const int STREAMS_BLOCKED_UNI = 0x190B4D44;
    public const int CLOSE_SESSION = 0x2843;
    public const int DRAIN_SESSION = 0x78AE;

    public const int WT_BUFFERED_STREAM_REJECTED = 0x3994bd84;
    public const int WT_SESSION_GONE = 0x170d7b68;
    public const int WT_FLOW_CONTROL_ERROR = 0x045d4487;
    public const int WT_ALPN_ERROR = 0x0817b3dd;
    public const int WT_REQUIREMENTS_NOT_MET = 0x212c0d48;

    public const int WT_APPLICATION_ERROR_FIRST = 0x52e4a40fa8db;
    public const int WT_APPLICATION_ERROR_LAST = 0x52e5ac983162;
    public const int MAX_STREAM_COUNT = 1 << 60;
    public const int MAX_APPLICATION_ERROR = 0xFFFF_FFFF;

    public static function applicationToHttpCode(int $errorCode): int
    {
        if ($errorCode < 0 || $errorCode > self::MAX_APPLICATION_ERROR) {
            throw new Http3Exception('WebTransport application error code must be an unsigned 32-bit integer');
        }

        return self::WT_APPLICATION_ERROR_FIRST + $errorCode + \intdiv($errorCode, 0x1e);
    }

    public static function httpToApplicationCode(int $httpCode): ?int
    {
        if ($httpCode < self::WT_APPLICATION_ERROR_FIRST || $httpCode > self::WT_APPLICATION_ERROR_LAST) {
            return null;
        }

        if (($httpCode - 0x21) % 0x1f === 0) {
            return null;
        }

        $shifted = $httpCode - self::WT_APPLICATION_ERROR_FIRST;

        return $shifted - \intdiv($shifted, 0x1f);
    }
}
