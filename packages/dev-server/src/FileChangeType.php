<?php

declare(strict_types=1);

namespace Renesans\DevServer;

enum FileChangeType: string
{
    case Added = 'added';

    case Modified = 'modified';

    case Deleted = 'deleted';
}
