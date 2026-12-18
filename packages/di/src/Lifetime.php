<?php

declare(strict_types=1);

namespace Renesans\DI;

enum Lifetime: string
{
    case Singleton = 'singleton';
    case Scoped = 'scoped';
    case Transient = 'transient';
}
