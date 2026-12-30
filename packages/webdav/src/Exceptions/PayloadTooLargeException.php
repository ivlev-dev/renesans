<?php

declare(strict_types=1);

namespace Renesans\WebDav\Exceptions;

use Renesans\WebDav\DavException;

final class PayloadTooLargeException extends DavException
{
    public function __construct(string $message = 'Payload Too Large')
    {
        parent::__construct($message, 413);
    }
}
