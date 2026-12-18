<?php

declare(strict_types=1);

namespace Renesans\WebDav\Exceptions;

use Renesans\WebDav\DavException;

final class AccessDeniedException extends DavException
{
    public function __construct(string $message = 'Forbidden', ?string $condition = null)
    {
        parent::__construct($message, 403, $condition);
    }
}
