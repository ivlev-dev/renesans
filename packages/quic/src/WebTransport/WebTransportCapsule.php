<?php

declare(strict_types=1);

namespace Renesans\Quic\WebTransport;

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
}
