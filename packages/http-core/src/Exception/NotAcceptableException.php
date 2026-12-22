<?php

declare(strict_types=1);

namespace Renesans\Http\Exception;

class NotAcceptableException extends HttpException
{
    /**
     * @param array<string, string|list<string>> $headers
     */
    public function __construct(string $message = 'Not Acceptable', array $headers = [], ?\Throwable $previous = null)
    {
        parent::__construct(406, $message, $headers, $previous);
    }
}
