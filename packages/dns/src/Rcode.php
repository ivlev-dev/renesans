<?php

declare(strict_types=1);

namespace Renesans\Dns;

enum Rcode: int
{
    case NOERROR = 0;
    case FORMERR = 1;
    case SERVFAIL = 2;
    case NXDOMAIN = 3;
    case NOTIMP = 4;
    case REFUSED = 5;
    case YXDOMAIN = 6;
    case YXRRSET = 7;
    case NXRRSET = 8;
    case NOTAUTH = 9;
    case NOTZONE = 10;
    case BADVERS = 16;
}
