<?php

declare(strict_types=1);

namespace Renesans\WebDav\Exceptions;

use Renesans\WebDav\DavException;

final class PreconditionFailedException extends DavException
{
    public function __construct(string $message = 'Precondition Failed')
    {
        parent::__construct($message, 412);
    }
}
