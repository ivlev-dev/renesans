<?php

declare(strict_types=1);

namespace Renesans\WebDav\Exceptions;

use Renesans\WebDav\DavException;

final class MethodNotAllowedException extends DavException
{
    public function __construct(string $message = 'Method Not Allowed')
    {
        parent::__construct($message, 405);
    }
}
