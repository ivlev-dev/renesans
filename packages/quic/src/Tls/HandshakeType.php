<?php

declare(strict_types=1);

namespace Renesans\Quic\Tls;

enum HandshakeType: int
{
    case CLIENT_HELLO = 1;
    case SERVER_HELLO = 2;
    case NEW_SESSION_TICKET = 4;
    case ENCRYPTED_EXTENSIONS = 8;
    case CERTIFICATE = 11;
    case CERTIFICATE_REQUEST = 13;
    case CERTIFICATE_VERIFY = 15;
    case FINISHED = 20;
    case KEY_UPDATE = 24;
    case MESSAGE_HASH = 254;
}
