<?php

declare(strict_types=1);

namespace Renesans\Http\Multipart;

use Renesans\Http\Exception\BadRequestException;

final class MalformedMultipartException extends BadRequestException
{
    public function __construct(string $message = 'Malformed multipart/form-data payload', ?\Throwable $previous = null)
    {
        parent::__construct($message, [], $previous);
    }
}
