<?php

declare(strict_types=1);

namespace Renesans\Dns;

enum RecordClass: int
{
    case IN = 1;
    case CH = 3;
    case HS = 4;
    case ANY = 255;
}
