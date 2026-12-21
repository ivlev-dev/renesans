<?php

declare(strict_types=1);

namespace Renesans\Http\Routing\Exception;

use Renesans\Http\Exception\BadRequestException;

final class ArgumentResolutionException extends BadRequestException
{
    public static function forParameter(string $name, string $reason, ?\Throwable $previous = null): self
    {
        return new self(\sprintf('Unable to resolve argument $%s: %s', $name, $reason), [], $previous);
    }
}
