<?php

declare(strict_types=1);

namespace Renesans\WebDav\Exceptions;

use Renesans\WebDav\DavException;

final class NotImplementedException extends DavException
{
    public function __construct(string $message = 'Not Implemented')
    {
        parent::__construct($message, 501);
    }
}
