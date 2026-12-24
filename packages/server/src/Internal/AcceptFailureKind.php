<?php

declare(strict_types=1);

namespace Renesans\Server\Internal;

enum AcceptFailureKind
{
    case WouldBlock;

    case ResourceExhausted;

    case Other;
}
