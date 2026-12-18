<?php

declare(strict_types=1);

namespace Renesans\Mailer\Dkim;

enum DkimCanonicalization: string
{
    case Simple = 'simple';
    case Relaxed = 'relaxed';
}
