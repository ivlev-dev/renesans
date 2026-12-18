<?php

declare(strict_types=1);

namespace Renesans\WebDav\Exceptions;

use Renesans\WebDav\DavException;

final class InsufficientStorageException extends DavException
{
    public function __construct(string $message = 'Insufficient Storage')
    {
        parent::__construct($message, 507);
    }
}
