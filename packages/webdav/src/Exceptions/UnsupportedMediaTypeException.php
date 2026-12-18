<?php

declare(strict_types=1);

namespace Renesans\WebDav\Exceptions;

use Renesans\WebDav\DavException;

final class UnsupportedMediaTypeException extends DavException
{
    public function __construct(string $message = 'Unsupported Media Type')
    {
        parent::__construct($message, 415);
    }
}
