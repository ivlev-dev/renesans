<?php

declare(strict_types=1);

namespace Renesans\Http2;

final class Flags
{
    public const int END_STREAM = 0x1;
    public const int ACK = 0x1;
    public const int END_HEADERS = 0x4;
    public const int PADDED = 0x8;
    public const int PRIORITY = 0x20;
}
