<?php

declare(strict_types=1);

namespace Renesans\Quic\Http3;

final class Http3Setting
{
    public const int QPACK_MAX_TABLE_CAPACITY = 0x01;
    public const int MAX_FIELD_SECTION_SIZE = 0x06;
    public const int QPACK_BLOCKED_STREAMS = 0x07;
    public const int ENABLE_CONNECT_PROTOCOL = 0x08;
    public const int H3_DATAGRAM = 0x33;
    public const int WT_ENABLED = 0x20B8933B;
    public const int WT_INITIAL_MAX_STREAMS_UNI = 0x2B64;
    public const int WT_INITIAL_MAX_STREAMS_BIDI = 0x2B65;
    public const int WT_INITIAL_MAX_DATA = 0x2B61;
}
