<?php

declare(strict_types=1);

namespace Renesans\WebDav\Exceptions;

use Renesans\WebDav\DavException;

final class BadRequestException extends DavException
{
    public function __construct(string $message = 'Bad Request', ?string $condition = null)
    {
        parent::__construct($message, 400, $condition);
    }
}
