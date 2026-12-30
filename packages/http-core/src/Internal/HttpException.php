<?php

declare(strict_types=1);

namespace Renesans\Http\Internal;

use Renesans\Http\Message\HttpExceptionInterface;
use RuntimeException;

final class HttpException extends RuntimeException implements HttpExceptionInterface
{
    /**
     * @param array<string, string|list<string>> $headers
     */
    public function __construct(
        private readonly int $statusCode,
        string $message = '',
        private readonly array $headers = [],
        private readonly bool $closeConnection = true,
    ) {
        parent::__construct($message !== '' ? $message : self::defaultMessage($statusCode));
    }

    public function shouldCloseConnection(): bool
    {
        return $this->closeConnection;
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

    private static function defaultMessage(int $statusCode): string
    {
        return match ($statusCode) {
            400 => 'Bad Request',
            408 => 'Request Timeout',
            413 => 'Content Too Large',
            414 => 'URI Too Long',
            431 => 'Request Header Fields Too Large',
            501 => 'Not Implemented',
            505 => 'HTTP Version Not Supported',
            default => 'HTTP Error',
        };
    }
}
