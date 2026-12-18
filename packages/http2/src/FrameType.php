<?php

declare(strict_types=1);

namespace Renesans\Http2;

enum FrameType: int
{
    case DATA = 0;
    case HEADERS = 1;
    case PRIORITY = 2;
    case RST_STREAM = 3;
    case SETTINGS = 4;
    case PUSH_PROMISE = 5;
    case PING = 6;
    case GOAWAY = 7;
    case WINDOW_UPDATE = 8;
    case CONTINUATION = 9;
}
