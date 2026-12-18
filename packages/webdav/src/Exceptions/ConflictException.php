<?php

declare(strict_types=1);

namespace Renesans\WebDav\Exceptions;

use Renesans\WebDav\DavException;

final class ConflictException extends DavException
{
    public function __construct(string $message = 'Conflict')
    {
        parent::__construct($message, 409);
    }
}
