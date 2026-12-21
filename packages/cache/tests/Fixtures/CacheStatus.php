<?php

declare(strict_types=1);

namespace Renesans\Cache\Tests\Fixtures;

enum CacheStatus: string
{
    case Active = 'active';
    case Inactive = 'inactive';
}
