<?php

declare(strict_types=1);

namespace Renesans\Http\Exception;

use Renesans\Http\Message\HttpExceptionInterface;
use RuntimeException;

/**
 * Base HTTP exception carrying a status code and optional response headers.
 */
class HttpException extends RuntimeException implements HttpExceptionInterface
{
    /**
     * @param array<string, string|list<string>> $headers
     */
    public function __construct(
        private readonly int $statusCode,
        string $message = '',
        private readonly array $headers = [],
        ?\Throwable $previous = null,
    ) {
        if ($statusCode < 400 || $statusCode > 599) {
            throw new \InvalidArgumentException('HTTP exception status code must be between 400 and 599');
        }

        parent::__construct($message, $statusCode, $previous);
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    /**
     * @return array<string, string|list<string>>
     */
    public function getHeaders(): array
    {
        return $this->headers;
    }
}
