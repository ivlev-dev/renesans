<?php

declare(strict_types=1);

namespace Renesans\WebDav;

enum LockScope: string
{
    case Exclusive = 'exclusive';
    case Shared = 'shared';
}
