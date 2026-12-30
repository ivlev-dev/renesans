<?php

declare(strict_types=1);

namespace Renesans\Quic\Http3;

final class Http3FrameType
{
    public const int DATA = 0x00;
    public const int HEADERS = 0x01;
    public const int CANCEL_PUSH = 0x03;
    public const int SETTINGS = 0x04;
    public const int PUSH_PROMISE = 0x05;
    public const int GOAWAY = 0x07;
    public const int MAX_PUSH_ID = 0x0D;
    public const int WT_STREAM = 0x41;
    public const int PRIORITY_UPDATE_REQUEST = 0xF0700;
    public const int PRIORITY_UPDATE_PUSH = 0xF0701;
}
