<?php

declare(strict_types=1);

namespace Renesans\Http2;

final class ConnectionPreface
{
    public const string BYTES = "PRI * HTTP/2.0\r\n\r\nSM\r\n\r\n";
}
