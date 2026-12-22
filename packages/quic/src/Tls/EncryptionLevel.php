<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

enum EncryptionLevel: int
{
    case INITIAL = 0;
    case HANDSHAKE = 1;
    case APPLICATION = 2;
}
