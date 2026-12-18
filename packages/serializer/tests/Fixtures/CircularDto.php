<?php

declare(strict_types=1);

namespace Renesans\Serializer\Tests\Fixtures;

final class CircularDto
{
    public ?CircularDto $next = null;
}
