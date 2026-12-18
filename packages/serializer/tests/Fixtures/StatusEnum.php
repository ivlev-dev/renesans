<?php

declare(strict_types=1);

namespace Renesans\Serializer\Tests\Fixtures;

enum StatusEnum: string
{
    case Active = 'active';
    case Archived = 'archived';
}
