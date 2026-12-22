<?php

declare(strict_types=1);

namespace Renesans\Http\Routing\Exception;

use Renesans\Http\Exception\NotFoundException;

final class RouteNotFoundException extends NotFoundException
{
    public static function forName(string $name): self
    {
        return new self(\sprintf('Route "%s" is not defined.', $name));
    }
}
