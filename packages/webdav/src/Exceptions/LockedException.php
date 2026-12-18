<?php

declare(strict_types=1);

namespace Renesans\WebDav\Exceptions;

use Renesans\WebDav\DavException;

final class LockedException extends DavException
{
    public function __construct(string $message = 'Locked', ?string $condition = null)
    {
        parent::__construct($message, 423, $condition);
    }
}
