<?php

declare(strict_types=1);

namespace Renesans\Quic\Http3;

final class Http3ErrorCode
{
    public const int H3_NO_ERROR = 0x0100;
    public const int H3_GENERAL_PROTOCOL_ERROR = 0x0101;
    public const int H3_INTERNAL_ERROR = 0x0102;
    public const int H3_STREAM_CREATION_ERROR = 0x0103;
    public const int H3_CLOSED_CRITICAL_STREAM = 0x0104;
    public const int H3_FRAME_UNEXPECTED = 0x0105;
    public const int H3_FRAME_ERROR = 0x0106;
    public const int H3_EXCESSIVE_LOAD = 0x0107;
    public const int H3_ID_ERROR = 0x0108;
    public const int H3_SETTINGS_ERROR = 0x0109;
    public const int H3_MISSING_SETTINGS = 0x010a;
    public const int H3_REQUEST_REJECTED = 0x010b;
    public const int H3_REQUEST_CANCELLED = 0x010c;
    public const int H3_REQUEST_INCOMPLETE = 0x010d;
    public const int H3_MESSAGE_ERROR = 0x010e;
    public const int H3_CONNECT_ERROR = 0x010f;
    public const int H3_VERSION_FALLBACK = 0x0110;
    public const int QPACK_DECOMPRESSION_FAILED = 0x0200;
    public const int QPACK_ENCODER_STREAM_ERROR = 0x0201;
    public const int QPACK_DECODER_STREAM_ERROR = 0x0202;
}
