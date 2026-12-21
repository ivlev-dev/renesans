<?php

declare(strict_types=1);

namespace Renesans\Http\Routing\Exception;

use RuntimeException;

final class ControllerResolutionException extends RuntimeException
{
    public static function forHandler(mixed $handler, string $reason): self
    {
        return new self(\sprintf(
            'Unable to resolve controller %s: %s',
            \is_scalar($handler) ? (string) $handler : \get_debug_type($handler),
            $reason,
        ));
    }
}
