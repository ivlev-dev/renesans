<?php

declare(strict_types=1);

namespace Renesans\Http\Exception;

class UnprocessableEntityException extends HttpException
{
    /**
     * @param array<string, string|list<string>> $headers
     */
    public function __construct(string $message = 'Unprocessable Content', array $headers = [], ?\Throwable $previous = null)
    {
        parent::__construct(422, $message, $headers, $previous);
    }
}
