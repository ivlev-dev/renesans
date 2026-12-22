<?php

declare(strict_types=1);

namespace Renesans\Http\Exception;

class UnsupportedMediaTypeException extends HttpException
{
    /**
     * @param array<string, string|list<string>> $headers
     */
    public function __construct(string $message = 'Unsupported Media Type', array $headers = [], ?\Throwable $previous = null)
    {
        parent::__construct(415, $message, $headers, $previous);
    }
}
