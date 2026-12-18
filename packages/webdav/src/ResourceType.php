<?php

declare(strict_types=1);

namespace Renesans\WebDav;

enum ResourceType: string
{
    case File = 'file';
    case Collection = 'collection';
}
